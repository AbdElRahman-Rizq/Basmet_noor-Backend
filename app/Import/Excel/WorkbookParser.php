<?php

namespace App\Import\Excel;

use finfo;

/**
 * Header-driven workbook parser.
 *
 * No worksheet coordinate is assumed: the parser scans a bounded number of
 * rows for known labels. All diagnostics carry only sheet names, row numbers,
 * column letters, and domain field keys. A cell value is never echoed.
 */
final class WorkbookParser
{
    public function parse(string $path, string $originalName): ParsedWorkbook
    {
        $config = config('import');
        $this->validateFile($path, $originalName, $config);

        $reader = new XlsxReader(
            $path,
            (int) ($config['max_rows'] ?? 20000),
            (int) ($config['max_columns'] ?? 200),
            (int) ($config['max_cells'] ?? 500000),
        );

        $descriptors = $reader->sheetDescriptors();
        $found = [];
        $missing = [];

        foreach (($config['sheets'] ?? []) as $key => $sheetConfig) {
            $match = $this->matchSheet($descriptors, (string) $sheetConfig['name']);

            if ($match === null) {
                $missing[] = (string) $sheetConfig['name'];
            } else {
                $found[$key] = $match;
            }
        }

        if ($missing !== []) {
            throw new WorkbookParseException(
                'UNSUPPORTED_STRUCTURE',
                'The workbook does not contain the expected worksheets.',
                ['missing_sheets' => $missing],
            );
        }

        $sheets = [];

        foreach ($config['sheets'] as $key => $sheetConfig) {
            $descriptor = $found[$key];
            $shape = (string) $sheetConfig['shape'];

            if ($shape === 'receipt') {
                $sheets[$key] = new ParsedSheet(
                    key: $key,
                    name: $descriptor['name'],
                    shape: $shape,
                    rows: [],
                );

                continue;
            }

            $gridData = $reader->readGrid($descriptor['entry'], $descriptor['name']);
            $sheets[$key] = $this->parseSheet(
                $key,
                $descriptor['name'],
                $sheetConfig,
                $gridData,
            );
        }

        return new ParsedWorkbook(
            containsMacros: $reader->containsMacros(),
            sheets: $sheets,
        );
    }

    /**
     * @param  array<string, mixed>  $config
     */
    private function validateFile(string $path, string $originalName, array $config): void
    {
        $extension = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
        $allowedExtensions = $config['allowed_extensions'] ?? ['xlsx', 'xlsm'];

        if (! in_array($extension, $allowedExtensions, true)) {
            throw new WorkbookParseException(
                'UNSUPPORTED_FILE_TYPE',
                'Only .xlsx and .xlsm workbooks are supported.',
                ['allowed_extensions' => array_values($allowedExtensions)],
            );
        }

        if (! is_file($path) || ! is_readable($path)) {
            throw new WorkbookParseException(
                'INVALID_WORKBOOK',
                'The uploaded file could not be read.',
            );
        }

        $maxSize = (int) ($config['max_file_size'] ?? 10 * 1024 * 1024);

        if (filesize($path) > $maxSize) {
            throw new WorkbookParseException(
                'FILE_TOO_LARGE',
                'The uploaded workbook exceeds the allowed size.',
                ['max_bytes' => $maxSize],
            );
        }

        $mime = (new finfo(FILEINFO_MIME_TYPE))->file($path) ?: '';

        if (! in_array($mime, $config['allowed_mime_types'] ?? [], true)) {
            throw new WorkbookParseException(
                'UNSUPPORTED_FILE_TYPE',
                'The uploaded file is not a supported Excel workbook.',
            );
        }
    }

    /**
     * @param  array<int, array{name: string, entry: string}>  $descriptors
     * @return array{name: string, entry: string}|null
     */
    private function matchSheet(array $descriptors, string $expectedName): ?array
    {
        $expected = self::normalizeLabel($expectedName);
        $exact = [];
        $partial = [];

        foreach ($descriptors as $descriptor) {
            $actual = self::normalizeLabel($descriptor['name']);

            if ($actual === $expected) {
                $exact[] = $descriptor;
            } elseif ($actual !== '' && (str_contains($actual, $expected) || str_contains($expected, $actual))) {
                $partial[] = $descriptor;
            }
        }

        if ($exact !== []) {
            return $exact[0];
        }

        return count($partial) === 1 ? $partial[0] : null;
    }

    /**
     * @param  array<string, mixed>  $sheetConfig
     * @param  array{grid: array<int, array<int, mixed>>, formulaCellCount: int, formulaCellsWithoutCache: array<int, string>}  $gridData
     */
    private function parseSheet(
        string $key,
        string $name,
        array $sheetConfig,
        array $gridData,
    ): ParsedSheet {
        $grid = $gridData['grid'];
        ksort($grid);

        $fieldMap = $this->normalizedFieldMap($sheetConfig['field_map'] ?? []);
        $header = null;

        if (($sheetConfig['shape'] ?? 'table') === 'single') {
            $vertical = $this->detectVerticalForm($grid, $fieldMap);
            if ($vertical !== null && $vertical['labelRowCount'] > 1) {
                $header = $vertical;
            }
        }

        if ($header === null) {
            $header = $this->detectHeader($grid, $fieldMap, $sheetConfig);
        }

        if ($header === null && ($sheetConfig['shape'] ?? 'table') === 'single') {
            $header = $this->detectVerticalForm($grid, $fieldMap);
        }

        if ($header === null) {
            throw new WorkbookParseException(
                'HEADER_NOT_FOUND',
                'The worksheet header row could not be identified.',
                ['sheet' => $name],
            );
        }

        $rows = [];
        $totalDataRows = 0;

        if (isset($header['values'])) {
            $rows[] = new ParsedRow(
                rowNumber: (int) $header['rowNumber'],
                values: $header['values'],
            );
            $totalDataRows = 1;
        } elseif (($sheetConfig['shape'] ?? 'table') === 'single') {
            $record = $this->singleRecord($grid, $header);

            if ($record !== null) {
                $rows[] = $record;
                $totalDataRows = 1;
            }
        } else {
            foreach ($grid as $rowNumber => $row) {
                if ($rowNumber <= $header['row'] || $this->isBlankRow($row)) {
                    continue;
                }

                $totalDataRows++;
                $values = [];

                foreach ($header['columns'] as $column => $field) {
                    $value = $row[$column] ?? null;
                    $values[$field] = ($value === '' ? null : $value);
                }

                $rows[] = new ParsedRow(
                    rowNumber: (int) $rowNumber,
                    values: $values,
                );
            }
        }

        return new ParsedSheet(
            key: $key,
            name: $name,
            shape: (string) ($sheetConfig['shape'] ?? 'table'),
            rows: $rows,
            headers: $header['labels'],
            unmappedColumns: $header['unmapped'],
            headerRow: $header['row'],
            totalDataRows: $totalDataRows,
            formulaCellCount: $gridData['formulaCellCount'],
            formulaCellsWithoutCache: $gridData['formulaCellsWithoutCache'],
        );
    }

    /**
     * @param  array<int, array<int, mixed>>  $grid
     * @param  array<string, string>  $fieldMap
     * @param  array<string, mixed>  $sheetConfig
     * @return array{row: int, columns: array<int, string>, labels: array<string, string>, unmapped: array<int, string>}|null
     */
    private function detectHeader(array $grid, array $fieldMap, array $sheetConfig): ?array
    {
        $configuredRow = $sheetConfig['header_row'] ?? null;
        $scanLimit = $configuredRow !== null
            ? (int) $configuredRow
            : (int) config('import.header_scan_rows', 30);
        $minimumMatches = (int) ($sheetConfig['min_header_matches'] ?? 2);

        $best = null;
        $bestCount = 0;

        for ($rowNumber = 1; $rowNumber <= $scanLimit; $rowNumber++) {
            $row = $grid[$rowNumber] ?? null;

            if ($row === null || $this->isBlankRow($row)) {
                continue;
            }

            $columns = [];
            $labels = [];
            $unmapped = [];
            $usedFields = [];

            foreach ($row as $column => $value) {
                $isLabel = is_string($value) && trim($value) !== '';

                if (! $isLabel) {
                    if ($value !== null) {
                        $unmapped[] = $this->columnLetter((int) $column);
                    }

                    continue;
                }

                $label = self::normalizeLabel($value);
                $field = $fieldMap[$label] ?? null;

                if ($field === null || isset($usedFields[$field])) {
                    $unmapped[] = $this->columnLetter((int) $column);

                    continue;
                }

                $columns[(int) $column] = $field;
                $labels[$label] = $field;
                $usedFields[$field] = true;
            }

            if (count($columns) < $minimumMatches || count($columns) <= $bestCount) {
                continue;
            }

            $best = [
                'row' => $rowNumber,
                'columns' => $columns,
                'labels' => $labels,
                'unmapped' => array_values(array_unique($unmapped)),
            ];
            $bestCount = count($columns);
        }

        return $best;
    }

    /**
     * Parse a label/value form where labels and inputs sit in adjacent cells.
     *
     * @param  array<int, array<int, mixed>>  $grid
     * @param  array<string, string>  $fieldMap
     * @return array{row: int, rowNumber: int, values: array<string, mixed>, columns: array<int, string>, labels: array<string, string>, unmapped: array<int, string>, labelRowCount: int}|null
     */
    private function detectVerticalForm(array $grid, array $fieldMap): ?array
    {
        $values = [];
        $labels = [];
        $labelRows = [];
        $firstRow = null;

        foreach ($grid as $rowNumber => $row) {
            foreach ($row as $column => $value) {
                if (! is_string($value) || trim($value) === '') {
                    continue;
                }

                $label = self::normalizeLabel($value);
                $field = $fieldMap[$label] ?? null;

                if ($field === null || array_key_exists($field, $values)) {
                    continue;
                }

                $resolved = $this->adjacentValue($grid, (int) $rowNumber, (int) $column, $fieldMap);

                $values[$field] = $resolved !== null ? $resolved[1] : null;
                $labels[$label] = $field;
                $labelRows[(int) $rowNumber] = true;
                $firstRow ??= (int) $rowNumber;
            }
        }

        if ($labels === []) {
            return null;
        }

        return [
            'row' => 0,
            'rowNumber' => $firstRow ?? 1,
            'values' => $values,
            'columns' => [],
            'labels' => $labels,
            'unmapped' => [],
            'labelRowCount' => count($labelRows),
        ];
    }

    /**
     * @param  array<int, array<int, mixed>>  $grid
     * @param  array<string, string>  $fieldMap
     * @return array{0: int, 1: mixed}|null
     */
    private function adjacentValue(array $grid, int $rowNumber, int $column, array $fieldMap): ?array
    {
        $row = $grid[$rowNumber] ?? [];

        foreach ($row as $candidateColumn => $candidate) {
            if ($candidateColumn <= $column) {
                continue;
            }

            if ($candidateColumn - $column > 3) {
                break;
            }

            if ($candidate === null || (is_string($candidate) && trim($candidate) === '')) {
                continue;
            }

            if (is_string($candidate) && isset($fieldMap[self::normalizeLabel($candidate)])) {
                return null;
            }

            return [(int) $candidateColumn, $candidate];
        }

        if (isset($grid[$rowNumber + 1][$column])) {
            $below = $grid[$rowNumber + 1][$column];
            if ($below !== null && (! is_string($below) || trim($below) !== '')) {
                if (! is_string($below) || ! isset($fieldMap[self::normalizeLabel($below)])) {
                    return [$column, $below];
                }
            }
        }

        return null;
    }

    /**
     * @param  array<int, array<int, mixed>>  $grid
     * @param  array{row: int, columns: array<int, string>, labels: array<string, string>, unmapped: array<int, string>}  $header
     */
    private function singleRecord(array $grid, array $header): ?ParsedRow
    {
        foreach ($grid as $rowNumber => $row) {
            if ($rowNumber <= $header['row'] || $this->isBlankRow($row)) {
                continue;
            }

            $values = [];

            foreach ($header['columns'] as $column => $field) {
                $value = $row[$column] ?? null;
                $values[$field] = ($value === '' ? null : $value);
            }

            return new ParsedRow(
                rowNumber: (int) $rowNumber,
                values: $values,
            );
        }

        return null;
    }

    /**
     * @param  array<string, string>  $fieldMap
     * @return array<string, string>
     */
    private function normalizedFieldMap(array $fieldMap): array
    {
        $normalized = [];

        foreach ($fieldMap as $label => $field) {
            $normalized[self::normalizeLabel((string) $label)] = (string) $field;
        }

        return $normalized;
    }

    /**
     * @param  array<int, mixed>  $row
     */
    private function isBlankRow(array $row): bool
    {
        foreach ($row as $value) {
            if ($value === null) {
                continue;
            }

            if (is_string($value) && trim($value) === '') {
                continue;
            }

            return false;
        }

        return true;
    }

    private function columnLetter(int $index): string
    {
        $letters = '';
        $index++;

        while ($index > 0) {
            $remainder = ($index - 1) % 26;
            $letters = chr(65 + $remainder).$letters;
            $index = intdiv($index - 1, 26);
        }

        return $letters;
    }

    public static function normalizeLabel(string $label): string
    {
        $label = strtr($label, [
            '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
            '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
        ]);

        $label = preg_replace('/[\x{0640}\x{200B}\x{200C}\x{200D}\x{FEFF}]/u', '', $label) ?? $label;
        $label = preg_replace('/[^\p{L}\p{N}]+/u', ' ', $label) ?? $label;
        $label = preg_replace('/\s+/u', ' ', $label) ?? $label;

        return mb_strtolower(trim($label));
    }
}
