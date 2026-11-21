<?php

namespace App\Import;

use Carbon\CarbonImmutable;

/**
 * Non-personal metadata for a temporarily stored workbook import.
 *
 * The manifest contains only a random token, the owning user, the extension,
 * timestamps, and a status. It never contains the original filename, sheet
 * contents, cell values, child names, or any parsed row.
 */
final class ImportSession
{
    /**
     * @param  array<string, mixed>  $summary
     */
    public function __construct(
        public readonly string $token,
        public readonly string $userId,
        public readonly string $extension,
        public readonly CarbonImmutable $createdAt,
        public readonly CarbonImmutable $expiresAt,
        public readonly string $status = 'previewing',
        public readonly array $summary = [],
        public readonly string $importId = '',
    ) {}

    public function isExpired(): bool
    {
        return $this->expiresAt->isPast();
    }
}
