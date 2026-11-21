<?php

namespace App\Import;

final class ImportEvaluation
{
    /**
     * @param  array<int, ImportRecord>  $records
     */
    public function __construct(
        public readonly ImportPreview $preview,
        public readonly array $records,
        public readonly string $importId = '',
    ) {}

    public function canExecute(): bool
    {
        $summary = $this->preview->summary();

        return $summary['total_rows'] > 0
            && $summary['eligible_rows'] === $summary['total_rows']
            && count($this->records) === $summary['total_rows'];
    }
}
