<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;

uses(RefreshDatabase::class);

/**
 * T-3.9: real concurrency for child-code allocation.
 *
 * Mechanism: fifty independent PHP processes are started before any is
 * awaited, so they overlap. Each process bootstraps the application on its
 * own PostgreSQL connection, calls ChildCodeGenerator::generate(), and inserts
 * the resulting children row. This exercises the real contention point —
 * `nextval('child_code_sequence')` plus the two unique constraints — instead
 * of a sequential loop.
 *
 * Limitation: the request is not sent over HTTP because the container runs
 * PHP's built-in server, which is single-threaded. Process-level concurrency
 * across independent database connections is used instead. The sequential
 * fifty-code coverage in ChildCodeGeneratorTest is kept.
 *
 * Cleanup runs in a separate process: deletes made inside the RefreshDatabase
 * transaction would be rolled back, leaving committed probe rows behind.
 */
function d39Environment(): array
{
    return [
        'APP_ENV' => 'testing',
        'DB_CONNECTION' => 'pgsql',
        'DB_DATABASE' => 'basma_noor_test',
        'DB_URL' => '',
        'CACHE_STORE' => 'array',
        'SESSION_DRIVER' => 'array',
        'QUEUE_CONNECTION' => 'sync',
    ];
}

function d39CleanupProbeRows(): void
{
    Process::path(base_path())
        ->env(d39Environment())
        ->run([PHP_BINARY, 'tests/Support/cleanup_concurrent_child_code.php'])
        ->throw();
}

it('allocates fifty distinct child codes across fifty concurrent processes', function () {
    $concurrency = 50;
    $processes = [];
    $results = [];

    // Remove anything left by an interrupted earlier run before asserting.
    d39CleanupProbeRows();

    try {
        for ($i = 0; $i < $concurrency; $i++) {
            $processes[] = Process::path(base_path())
                ->env(d39Environment())
                ->timeout(120)
                ->start([PHP_BINARY, 'tests/Support/concurrent_child_code.php']);
        }

        foreach ($processes as $process) {
            $result = $process->wait();

            if (! $result->successful()) {
                $this->fail('Concurrent child-code process failed: '.$result->errorOutput());
            }

            $lines = array_values(array_filter(preg_split('/\R/', trim($result->output())) ?: []));
            $results[] = json_decode((string) end($lines), true, flags: JSON_THROW_ON_ERROR);
        }

        $codes = array_column($results, 'child_code');
        $sequences = array_column($results, 'sequence_number');
        $ids = array_column($results, 'id');

        $malformed = array_filter(
            $codes,
            fn (string $code) => preg_match('/^QAZA[0-9]+$/', $code) !== 1,
        );

        expect($results)->toHaveCount($concurrency)
            ->and(array_unique($codes))->toHaveCount($concurrency)
            ->and(array_unique($sequences))->toHaveCount($concurrency)
            ->and($malformed)->toBe([]);

        $rows = DB::table('children')->whereIn('id', $ids)->get()->keyBy('id');

        expect($rows)->toHaveCount($concurrency);

        foreach ($results as $result) {
            $row = $rows->get($result['id']);

            expect($row)->not->toBeNull()
                ->and($row->child_code)->toBe($result['child_code'])
                ->and((int) $row->sequence_number)->toBe($result['sequence_number']);
        }
    } finally {
        d39CleanupProbeRows();
    }
});
