<?php

namespace App\Import;

final class ImportResult
{
    /**
     * @param  array<int, array{sheet: string, row: int, kind: string, status: string}>  $rows
     */
    public function __construct(
        public readonly int $childrenCreated,
        public readonly int $appointmentsCreated,
        public readonly int $consentsRecorded,
        public readonly array $rows,
        public readonly string $importId = '',
    ) {}

    /**
     * @return array{children_created: int, appointments_created: int, consent_records: int, rows_imported: int}
     */
    public function summary(): array
    {
        return [
            'children_created' => $this->childrenCreated,
            'appointments_created' => $this->appointmentsCreated,
            'consent_records' => $this->consentsRecorded,
            'rows_imported' => count($this->rows),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'import_id' => $this->importId,
            'summary' => $this->summary(),
            'rows' => $this->rows,
        ];
    }
}
