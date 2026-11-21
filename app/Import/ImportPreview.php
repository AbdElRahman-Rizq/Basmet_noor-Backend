<?php

namespace App\Import;

final class ImportPreview
{
    /**
     * @param  array<string, string>  $sheetNames  Key => actual worksheet name.
     * @param  array<int, ImportPreviewRow>  $rows
     * @param  array<string, array<int, string>>  $unsupportedFields  Sheet name => field keys.
     * @param  array<string, array<int, string>>  $unmappedColumns  Sheet name => column letters.
     * @param  array<int, string>  $notices
     */
    public function __construct(
        public readonly string $token,
        public readonly string $expiresAt,
        public readonly bool $containsMacros,
        public readonly array $sheetNames,
        public readonly array $rows,
        public readonly array $unsupportedFields,
        public readonly array $unmappedColumns,
        public readonly array $notices,
    ) {}

    /**
     * @return array{total_rows: int, eligible_rows: int, ineligible_rows: int}
     */
    public function summary(): array
    {
        $eligible = 0;

        foreach ($this->rows as $row) {
            if ($row->eligible) {
                $eligible++;
            }
        }

        return [
            'total_rows' => count($this->rows),
            'eligible_rows' => $eligible,
            'ineligible_rows' => count($this->rows) - $eligible,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'token' => $this->token,
            'expires_at' => $this->expiresAt,
            'workbook' => [
                'contains_macros' => $this->containsMacros,
                'sheets' => $this->sheetNames,
            ],
            'summary' => $this->summary(),
            'rows' => array_map(fn (ImportPreviewRow $row): array => $row->toArray(), $this->rows),
            'unsupported_fields' => $this->unsupportedFields,
            'unmapped_columns' => $this->unmappedColumns,
            'notices' => $this->notices,
        ];
    }
}
