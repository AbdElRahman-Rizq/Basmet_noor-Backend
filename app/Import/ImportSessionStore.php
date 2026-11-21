<?php

namespace App\Import;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/**
 * Private, file-based store for pending workbook imports.
 *
 * No database staging table is used. Each upload gets a random token directory
 * on a private disk that cannot be served publicly. The workbook is kept only
 * long enough to re-parse it on explicit confirmation; it is deleted on
 * success, cancellation, failure, or expiry.
 */
final class ImportSessionStore
{
    private const MANIFEST = 'manifest.json';

    private const TOKEN_PATTERN = '/^[A-Za-z0-9]{64}$/';

    /** @var array<string, resource> */
    private array $lockHandles = [];

    public function __destruct()
    {
        foreach (array_keys($this->lockHandles) as $token) {
            $this->releaseHandle((string) $token);
        }
    }

    public function create(UploadedFile $file, User $actor): ImportSession
    {
        $extension = strtolower($file->getClientOriginalExtension());
        $allowed = config('import.allowed_extensions', ['xlsx', 'xlsm']);

        if (! in_array($extension, $allowed, true)) {
            throw new ImportException(
                'UNSUPPORTED_FILE_TYPE',
                'Only .xlsx and .xlsm workbooks are supported.',
                ['allowed_extensions' => array_values($allowed)],
            );
        }

        $token = Str::random(64);
        $disk = $this->disk();
        $filename = 'workbook.'.$extension;

        if (! Storage::disk($disk)->putFileAs($token, $file, $filename)) {
            throw new ImportException(
                'IMPORT_STORAGE_FAILED',
                'The workbook could not be stored for preview.',
                status: 500,
            );
        }

        $now = CarbonImmutable::now();
        $session = new ImportSession(
            token: $token,
            userId: $actor->id,
            extension: $extension,
            createdAt: $now,
            expiresAt: $now->addMinutes($this->ttlMinutes()),
            importId: (string) Str::uuid(),
        );

        $this->writeManifest($session);

        return $session;
    }

    public function load(string $token, User $actor): ImportSession
    {
        $session = $this->readManifest($token);

        if ($session === null || $session->userId !== $actor->id) {
            throw new ImportException(
                'IMPORT_SESSION_NOT_FOUND',
                'The import session was not found.',
                status: 404,
            );
        }

        if ($session->isExpired()) {
            $this->delete($session);

            throw new ImportException(
                'IMPORT_SESSION_EXPIRED',
                'The import session has expired. Please upload the workbook again.',
                status: 410,
            );
        }

        if (! in_array($session->status, ['previewing', 'previewed'], true)) {
            throw new ImportException(
                'IMPORT_SESSION_CONFLICT',
                'The import session is no longer available for this action.',
                ['status' => $session->status],
                status: 409,
            );
        }

        return $session;
    }

    /**
     * @param  array<string, mixed>  $summary
     */
    public function markPreviewed(ImportSession $session, array $summary): ImportSession
    {
        $updated = new ImportSession(
            token: $session->token,
            userId: $session->userId,
            extension: $session->extension,
            createdAt: $session->createdAt,
            expiresAt: $session->expiresAt,
            status: 'previewed',
            summary: $summary,
            importId: $session->importId,
        );

        $this->writeManifest($updated);

        return $updated;
    }

    /**
     * Atomically claim a previewed session for the current request.
     *
     * A non-blocking exclusive lock prevents two confirmations from executing
     * the same workbook. The lock handle is retained until the execution ends.
     */
    public function beginExecution(string $token, User $actor): ImportSession
    {
        if (! $this->isValidToken($token)) {
            $this->notFound();
        }

        $relative = $token.'/'.self::MANIFEST;

        if (! Storage::disk($this->disk())->exists($relative)) {
            $this->notFound();
        }

        $path = Storage::disk($this->disk())->path($relative);
        $handle = fopen($path, 'c+');

        if ($handle === false) {
            throw new ImportException(
                'IMPORT_STORAGE_FAILED',
                'The import session could not be opened.',
                status: 500,
            );
        }

        if (! flock($handle, LOCK_EX | LOCK_NB)) {
            fclose($handle);

            throw new ImportException(
                'IMPORT_SESSION_BUSY',
                'The import session is already being processed.',
                status: 409,
            );
        }

        $data = $this->readLockedManifest($handle);

        if ((string) ($data['user_id'] ?? '') !== $actor->id) {
            $this->closeHandle($handle);
            $this->notFound();
        }

        $expiresAt = CarbonImmutable::parse((string) ($data['expires_at'] ?? 'now'));

        if ($expiresAt->isPast()) {
            $this->closeHandle($handle);
            $this->delete($token);

            throw new ImportException(
                'IMPORT_SESSION_EXPIRED',
                'The import session has expired. Please upload the workbook again.',
                status: 410,
            );
        }

        if ((string) ($data['status'] ?? '') !== 'previewed') {
            $this->closeHandle($handle);

            throw new ImportException(
                'IMPORT_SESSION_CONFLICT',
                'The import session is no longer available for this action.',
                ['status' => (string) ($data['status'] ?? 'unknown')],
                status: 409,
            );
        }

        $data['status'] = 'executing';
        $data['started_at'] = CarbonImmutable::now()->toIso8601String();
        $this->rewriteHandle($handle, $data);
        $this->lockHandles[$token] = $handle;

        return new ImportSession(
            token: $token,
            userId: (string) ($data['user_id'] ?? ''),
            extension: (string) ($data['extension'] ?? ''),
            createdAt: CarbonImmutable::parse((string) ($data['created_at'] ?? 'now')),
            expiresAt: $expiresAt,
            status: 'executing',
            summary: is_array($data['summary'] ?? null) ? $data['summary'] : [],
            importId: (string) ($data['import_id'] ?? ''),
        );
    }

    /**
     * @param  array<string, mixed>  $summary
     */
    public function completeExecution(ImportSession $session, array $summary): void
    {
        $handle = $this->lockHandles[$session->token] ?? null;

        if ($handle !== null) {
            $data = $this->readLockedManifest($handle);
            $data['status'] = 'executed';
            $data['executed_at'] = CarbonImmutable::now()->toIso8601String();
            $data['summary'] = $summary;
            $this->rewriteHandle($handle, $data);
            $this->releaseHandle($session->token);
        }

        // Success deletes the workbook, manifest, and any lock artifact.
        $this->delete($session->token);
    }

    public function failExecution(ImportSession $session): void
    {
        $handle = $this->lockHandles[$session->token] ?? null;

        if ($handle !== null) {
            $data = $this->readLockedManifest($handle);
            $data['status'] = 'failed';
            $data['failed_at'] = CarbonImmutable::now()->toIso8601String();
            $this->rewriteHandle($handle, $data);
            $this->releaseHandle($session->token);
        }

        // Failure deletes every temporary artifact.
        $this->delete($session->token);
    }

    public function delete(ImportSession|string $session): void
    {
        $token = $session instanceof ImportSession ? $session->token : $session;

        if (! $this->isValidToken($token)) {
            return;
        }

        $this->releaseHandle($token);
        Storage::disk($this->disk())->deleteDirectory($token);
    }

    public function pruneExpired(): int
    {
        $deleted = 0;

        foreach (Storage::disk($this->disk())->directories() as $directory) {
            $token = basename($directory);
            $session = $this->readManifest($token);

            if ($session === null || $session->isExpired()) {
                $this->delete($token);
                $deleted++;
            }
        }

        return $deleted;
    }

    public function workbookPath(ImportSession $session): string
    {
        return Storage::disk($this->disk())->path(
            $session->token.'/workbook.'.$session->extension,
        );
    }

    /**
     * @return array<string, mixed>|null
     */
    public function rawManifest(ImportSession $session): ?array
    {
        $contents = Storage::disk($this->disk())->get($session->token.'/'.self::MANIFEST);

        if ($contents === null) {
            return null;
        }

        $decoded = json_decode($contents, true);

        return is_array($decoded) ? $decoded : null;
    }

    private function readManifest(string $token): ?ImportSession
    {
        if (! $this->isValidToken($token)) {
            return null;
        }

        $disk = Storage::disk($this->disk());

        if (! $disk->exists($token.'/'.self::MANIFEST)) {
            return null;
        }

        $contents = $disk->get($token.'/'.self::MANIFEST);

        if ($contents === null) {
            return null;
        }

        $data = json_decode($contents, true);

        if (! is_array($data)) {
            $this->delete($token);

            return null;
        }

        try {
            return new ImportSession(
                token: $token,
                userId: (string) ($data['user_id'] ?? ''),
                extension: (string) ($data['extension'] ?? ''),
                createdAt: CarbonImmutable::parse((string) ($data['created_at'] ?? 'now')),
                expiresAt: CarbonImmutable::parse((string) ($data['expires_at'] ?? 'now')),
                status: (string) ($data['status'] ?? 'previewing'),
                summary: is_array($data['summary'] ?? null) ? $data['summary'] : [],
                importId: (string) ($data['import_id'] ?? ''),
            );
        } catch (Throwable) {
            $this->delete($token);

            return null;
        }
    }

    private function writeManifest(ImportSession $session): void
    {
        $contents = json_encode([
            'import_id' => $session->importId,
            'user_id' => $session->userId,
            'extension' => $session->extension,
            'created_at' => $session->createdAt->toIso8601String(),
            'expires_at' => $session->expiresAt->toIso8601String(),
            'status' => $session->status,
            'summary' => $session->summary,
        ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

        if (! Storage::disk($this->disk())->put($session->token.'/'.self::MANIFEST, $contents)) {
            $this->delete($session);

            throw new ImportException(
                'IMPORT_STORAGE_FAILED',
                'The import session could not be recorded.',
                status: 500,
            );
        }
    }

    private function disk(): string
    {
        return (string) config('import.storage_disk', 'imports');
    }

    private function ttlMinutes(): int
    {
        return max(1, (int) config('import.preview_ttl_minutes', 60));
    }

    private function isValidToken(string $token): bool
    {
        return preg_match(self::TOKEN_PATTERN, $token) === 1;
    }

    /**
     * @param  resource  $handle
     * @return array<string, mixed>
     */
    private function readLockedManifest($handle): array
    {
        rewind($handle);
        $contents = stream_get_contents($handle);
        $data = json_decode((string) $contents, true);

        if (! is_array($data)) {
            $this->closeHandle($handle);
            $this->notFound();
        }

        return $data;
    }

    /**
     * @param  resource  $handle
     * @param  array<string, mixed>  $data
     */
    private function rewriteHandle($handle, array $data): void
    {
        $contents = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

        rewind($handle);
        ftruncate($handle, 0);

        if (fwrite($handle, $contents) === false) {
            throw new ImportException(
                'IMPORT_STORAGE_FAILED',
                'The import session could not be updated.',
                status: 500,
            );
        }

        fflush($handle);
    }

    /**
     * @param  resource  $handle
     */
    private function closeHandle($handle): void
    {
        flock($handle, LOCK_UN);
        fclose($handle);
    }

    private function releaseHandle(string $token): void
    {
        $handle = $this->lockHandles[$token] ?? null;

        if ($handle === null) {
            return;
        }

        $this->closeHandle($handle);
        unset($this->lockHandles[$token]);
    }

    private function notFound(): never
    {
        throw new ImportException(
            'IMPORT_SESSION_NOT_FOUND',
            'The import session was not found.',
            status: 404,
        );
    }
}
