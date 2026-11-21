<?php

namespace App\Import\Excel;

/**
 * One parsed data row.
 *
 * `values` only contains mapped domain keys. Unmapped workbook values are
 * deliberately discarded; only the unmapped header labels are retained for
 * reporting, because a cell value may contain personal data.
 */
final class ParsedRow
{
    /**
     * @param  array<string, mixed>  $values
     * @param  array<int, string>  $formulaFields
     */
    public function __construct(
        public readonly int $rowNumber,
        public readonly array $values,
        public readonly array $formulaFields = [],
    ) {}
}
