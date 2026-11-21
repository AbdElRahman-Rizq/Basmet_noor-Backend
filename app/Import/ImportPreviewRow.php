<?php

namespace App\Import;

final class ImportPreviewRow
{
    /**
     * @param  array<int, string>  $fields
     * @param  array<int, array{field: string, code: string, message: string}>  $errors
     */
    public function __construct(
        public readonly string $sheetKey,
        public readonly string $sheetName,
        public readonly int $rowNumber,
        public readonly string $kind,
        public readonly bool $eligible,
        public readonly array $fields,
        public readonly array $errors,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'sheet_key' => $this->sheetKey,
            'sheet' => $this->sheetName,
            'row' => $this->rowNumber,
            'kind' => $this->kind,
            'eligible' => $this->eligible,
            'fields' => $this->fields,
            'errors' => $this->errors,
        ];
    }
}
