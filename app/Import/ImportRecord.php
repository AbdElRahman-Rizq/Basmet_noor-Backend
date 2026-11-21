<?php

namespace App\Import;

/**
 * One resolved, eligible row ready for execution.
 *
 * The payload may contain the transient child/parent names because it is held
 * in memory only. It is never serialized, logged, audited, or stored.
 */
final class ImportRecord
{
    /**
     * @param  array<string, mixed>  $payload
     */
    public function __construct(
        public readonly string $kind,
        public readonly string $sheet,
        public readonly int $rowNumber,
        public readonly array $payload,
    ) {}
}
