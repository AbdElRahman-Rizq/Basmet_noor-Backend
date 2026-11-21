<?php

namespace App\Import\Excel;

use PharData;
use SimpleXMLElement;
use Throwable;

/**
 * Minimal, read-only OOXML spreadsheet reader.
 *
 * Why not PhpSpreadsheet: this runtime has no ext-zip and the project has not
 * approved a dependency/base-image change. PharData can read the ZIP container
 * of .xlsx/.xlsm files, and the OOXML parts are plain XML. Nothing is ever
 * executed: macros, external links, and formulas are only read as text/cached
 * values.
 */
final class XlsxReader
{
    private const MAIN_NS = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';

    private const REL_NS = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';

    private const BUILT_IN_DATE_FORMATS = [
        14, 15, 16, 17, 18, 19, 20, 21, 22,
        27, 28, 29, 30, 31, 32, 33, 34, 35, 36,
        45, 46, 47,
        50, 51, 52, 53, 54, 55, 56, 57, 58,
    ];

    private PharData $archive;

    /** @var array<int, string> */
    private array $sharedStrings = [];

    /** @var array<int, bool> */
    private array $dateStyles = [];

    private bool $sharedStringsLoaded = false;

    private bool $stylesLoaded = false;

    private bool $date1904 = false;

    private int $maxRows;

    private int $maxColumns;

    private int $maxCells;

    public function __construct(
        private readonly string $path,
        ?int $maxRows = null,
        ?int $maxColumns = null,
        ?int $maxCells = null,
    ) {
        $this->maxRows = $maxRows ?? 20000;
        $this->maxColumns = $maxColumns ?? 200;
        $this->maxCells = $maxCells ?? 500000;

        try {
            $this->archive = new PharData($this->path);
        } catch (Throwable) {
            throw new WorkbookParseException(
                'INVALID_WORKBOOK',
                'The uploaded file is not a valid Excel workbook.',
            );
        }

        if (! $this->hasEntry('[Content_Types].xml') || ! $this->hasEntry('xl/workbook.xml')) {
            throw new WorkbookParseException(
                'INVALID_WORKBOOK',
                'The uploaded file is not a valid Excel workbook.',
            );
        }
    }

    public function containsMacros(): bool
    {
        return $this->hasEntry('xl/vbaProject.bin');
    }

    /**
     * @return array<int, array{name: string, entry: string}>
     */
    public function sheetDescriptors(): array
    {
        $workbook = $this->xml('xl/workbook.xml');
        $main = $workbook->children(self::MAIN_NS);
        $relationships = $this->workbookRelationships();

        $workbookProperties = $main->workbookPr;
        $this->date1904 = $workbookProperties !== null
            && (string) ($workbookProperties->attributes()['date1904'] ?? '0') === '1';

        $sheets = [];

        foreach ($main->sheets?->sheet ?? [] as $sheet) {
            $attributes = $sheet->attributes();
            $name = (string) $attributes['name'];
            $relationshipId = (string) $sheet->attributes(self::REL_NS)->id;

            if ($name === '' || $relationshipId === '' || ! isset($relationships[$relationshipId])) {
                continue;
            }

            $sheets[] = [
                'name' => $name,
                'entry' => $relationships[$relationshipId],
            ];
        }

        if ($sheets === []) {
            throw new WorkbookParseException(
                'INVALID_WORKBOOK',
                'The workbook does not contain any readable worksheets.',
            );
        }

        return $sheets;
    }

    /**
     * @return array{
     *     grid: array<int, array<int, mixed>>,
     *     formulaCellCount: int,
     *     formulaCellsWithoutCache: array<int, string>
     * }
     */
    public function readGrid(string $entry, string $sheetName): array
    {
        $xml = $this->xml($entry);
        $sheet = $xml->children(self::MAIN_NS);

        $grid = [];
        $formulaCellCount = 0;
        $formulaCellsWithoutCache = [];
        $cellCount = 0;
        $autoRow = 0;
        $sharedStrings = $this->sharedStrings();
        $this->loadStyles();

        foreach ($sheet->sheetData?->row ?? [] as $row) {
            $rowAttributes = $row->attributes();
            $rowNumber = (int) ($rowAttributes['r'] ?? ++$autoRow);

            if ($rowNumber > $this->maxRows) {
                throw new WorkbookParseException(
                    'WORKBOOK_TOO_LARGE',
                    'The workbook exceeds the supported row limit.',
                    ['sheet' => $sheetName, 'limit' => $this->maxRows],
                );
            }

            $autoColumn = 0;

            foreach ($row->c ?? [] as $cell) {
                $cellAttributes = $cell->attributes();
                $reference = (string) ($cellAttributes['r'] ?? '');

                if ($reference !== '') {
                    [$columnIndex] = $this->parseReference($reference);
                } else {
                    $columnIndex = $autoColumn;
                }

                $autoColumn = $columnIndex + 1;

                if ($columnIndex >= $this->maxColumns) {
                    throw new WorkbookParseException(
                        'WORKBOOK_TOO_LARGE',
                        'The workbook exceeds the supported column limit.',
                        ['sheet' => $sheetName, 'limit' => $this->maxColumns],
                    );
                }

                $cellCount++;

                if ($cellCount > $this->maxCells) {
                    throw new WorkbookParseException(
                        'WORKBOOK_TOO_LARGE',
                        'The workbook exceeds the supported cell limit.',
                        ['sheet' => $sheetName, 'limit' => $this->maxCells],
                    );
                }

                $cellMain = $cell->children(self::MAIN_NS);
                $type = (string) ($cellAttributes['t'] ?? '');
                $style = isset($cellAttributes['s']) ? (int) $cellAttributes['s'] : 0;
                $hasFormula = isset($cellMain->f);
                $valueNode = isset($cellMain->v) ? (string) $cellMain->v : null;

                if ($hasFormula) {
                    $formulaCellCount++;

                    if ($valueNode === null || $valueNode === '') {
                        $formulaCellsWithoutCache[] = $reference !== ''
                            ? $reference
                            : $this->columnLetter($columnIndex).$rowNumber;
                        $grid[$rowNumber][$columnIndex] = null;

                        continue;
                    }
                }

                $grid[$rowNumber][$columnIndex] = $this->cellValue(
                    $type,
                    $style,
                    $valueNode,
                    $cellMain,
                    $sharedStrings,
                );

                // A formula is never evaluated. Its cached value above is the
                // only value that may be used.
            }
        }

        foreach ($sheet->mergeCells?->mergeCell ?? [] as $mergeCell) {
            $this->expandMergedRange($grid, (string) ($mergeCell->attributes()['ref'] ?? ''));
        }

        return [
            'grid' => $grid,
            'formulaCellCount' => $formulaCellCount,
            'formulaCellsWithoutCache' => $formulaCellsWithoutCache,
        ];
    }

    /**
     * @param  array<int, string>  $sharedStrings
     */
    private function cellValue(
        string $type,
        int $style,
        ?string $raw,
        SimpleXMLElement $cell,
        array $sharedStrings,
    ): mixed {
        if ($type === 'inlineStr') {
            $is = $cell->is;

            return $is === null ? null : $this->normalizeString($this->textOf($is));
        }

        if ($raw === null) {
            return null;
        }

        return match ($type) {
            's' => isset($sharedStrings[(int) $raw])
                ? $sharedStrings[(int) $raw]
                : null,
            'str' => $this->normalizeString($raw),
            'b' => $raw === '1',
            'e' => null,
            'd' => $this->normalizeString($raw),
            default => $this->numericOrDate($style, $raw),
        };
    }

    private function numericOrDate(int $style, string $raw): mixed
    {
        if (! is_numeric($raw)) {
            return $this->normalizeString($raw);
        }

        if ($this->isDateStyle($style)) {
            return $this->excelDate((float) $raw);
        }

        return $raw + 0;
    }

    private function isDateStyle(int $style): bool
    {
        return $this->dateStyles[$style] ?? false;
    }

    private function excelDate(float $serial): string
    {
        $days = $serial;

        if ($this->date1904) {
            $days += 1462;
        }

        $hasTime = abs($days - floor($days)) > 1e-9;
        $timestamp = (int) round(($days - 25569) * 86400);

        return gmdate($hasTime ? 'Y-m-d H:i:s' : 'Y-m-d', $timestamp);
    }

    /**
     * @param  array<int, array<int, mixed>>  $grid
     */
    private function expandMergedRange(array &$grid, string $range): void
    {
        if (! str_contains($range, ':')) {
            return;
        }

        [$start, $end] = explode(':', $range, 2);
        [$startColumn, $startRow] = $this->parseReference($start);
        [$endColumn, $endRow] = $this->parseReference($end);

        if ($endRow < $startRow || $endColumn < $startColumn) {
            return;
        }

        $value = $grid[$startRow][$startColumn] ?? null;

        for ($row = $startRow; $row <= $endRow; $row++) {
            for ($column = $startColumn; $column <= $endColumn; $column++) {
                $current = $grid[$row][$column] ?? null;

                if ($current === null || $current === '') {
                    $grid[$row][$column] = $value;
                }
            }
        }
    }

    /**
     * @return array{0: int, 1: int} [zero-based column, one-based row]
     */
    private function parseReference(string $reference): array
    {
        $reference = str_replace('$', '', strtoupper(trim($reference)));

        if (! preg_match('/^([A-Z]+)([0-9]+)$/', $reference, $matches)) {
            return [0, 1];
        }

        return [$this->columnIndex($matches[1]), (int) $matches[2]];
    }

    private function columnIndex(string $letters): int
    {
        $index = 0;

        foreach (str_split($letters) as $letter) {
            $index = $index * 26 + (ord($letter) - 64);
        }

        return max(0, $index - 1);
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

    /**
     * @return array<int, string>
     */
    private function sharedStrings(): array
    {
        if ($this->sharedStringsLoaded) {
            return $this->sharedStrings;
        }

        $this->sharedStringsLoaded = true;

        if (! $this->hasEntry('xl/sharedStrings.xml')) {
            return $this->sharedStrings;
        }

        $xml = $this->xml('xl/sharedStrings.xml');
        $main = $xml->children(self::MAIN_NS);

        foreach ($main->si ?? [] as $item) {
            $this->sharedStrings[] = $this->normalizeString($this->textOf($item));
        }

        return $this->sharedStrings;
    }

    private function loadStyles(): void
    {
        if ($this->stylesLoaded) {
            return;
        }

        $this->stylesLoaded = true;

        if (! $this->hasEntry('xl/styles.xml')) {
            return;
        }

        $xml = $this->xml('xl/styles.xml');
        $styles = $xml->children(self::MAIN_NS);
        $customFormats = [];

        foreach ($styles->numFmts?->numFmt ?? [] as $format) {
            $attributes = $format->attributes();
            $customFormats[(int) ($attributes['numFmtId'] ?? 0)] = (string) ($attributes['formatCode'] ?? '');
        }

        $index = 0;

        foreach ($styles->cellXfs?->xf ?? [] as $xf) {
            $attributes = $xf->attributes();
            $formatId = isset($attributes['numFmtId']) ? (int) $attributes['numFmtId'] : 0;
            $this->dateStyles[$index] = $this->isDateFormat($formatId, $customFormats[$formatId] ?? null);
            $index++;
        }
    }

    private function isDateFormat(int $formatId, ?string $customFormat): bool
    {
        if (in_array($formatId, self::BUILT_IN_DATE_FORMATS, true)) {
            return true;
        }

        if ($customFormat === null || $customFormat === '') {
            return false;
        }

        // Remove quoted literals, escaped characters, and bracketed sections
        // so that labels like 0.00" m" are not mistaken for dates.
        $format = preg_replace('/"[^"]*"/', '', $customFormat) ?? '';
        $format = preg_replace('/\\\\./', '', $format) ?? '';
        $format = preg_replace('/\[[^\]]*\]/', '', $format) ?? '';

        return $format !== '' && preg_match('/[ymdhs]/i', $format) === 1;
    }

    private function textOf(SimpleXMLElement $node): string
    {
        $text = '';

        foreach ($node->xpath('.//*[local-name()="t"]') ?: [] as $part) {
            $text .= (string) $part;
        }

        if ($text === '' && isset($node->t)) {
            $text = (string) $node->t;
        }

        return $text;
    }

    private function normalizeString(string $value): string
    {
        $value = strtr($value, [
            '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
            '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
            '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4',
            '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
            '٫' => '.',
        ]);

        $value = preg_replace('/[\x{200B}\x{200C}\x{200D}\x{FEFF}]/u', '', $value) ?? $value;
        $value = preg_replace('/\s+/u', ' ', $value) ?? $value;

        return trim($value);
    }

    private function hasEntry(string $entry): bool
    {
        $entry = $this->normalizeEntry($entry);

        return file_exists('phar://'.$this->path.'/'.$entry);
    }

    private function readEntry(string $entry): string
    {
        $entry = $this->normalizeEntry($entry);

        if (! file_exists('phar://'.$this->path.'/'.$entry)) {
            throw new WorkbookParseException(
                'INVALID_WORKBOOK',
                'The workbook is missing a required internal part.',
            );
        }

        $contents = file_get_contents('phar://'.$this->path.'/'.$entry);

        if ($contents === false) {
            throw new WorkbookParseException(
                'INVALID_WORKBOOK',
                'The workbook contains an unreadable internal part.',
            );
        }

        return $contents;
    }

    private function xml(string $entry): SimpleXMLElement
    {
        $previous = libxml_use_internal_errors(true);
        $element = simplexml_load_string(
            $this->readEntry($entry),
            SimpleXMLElement::class,
            LIBXML_NONET | LIBXML_NOCDATA,
        );
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        if ($element === false) {
            throw new WorkbookParseException(
                'INVALID_WORKBOOK',
                'The workbook XML could not be parsed.',
            );
        }

        return $element;
    }

    /**
     * @return array<string, string>
     */
    private function workbookRelationships(): array
    {
        $relationships = [];

        if (! $this->hasEntry('xl/_rels/workbook.xml.rels')) {
            return $relationships;
        }

        $xml = $this->xml('xl/_rels/workbook.xml.rels');
        $relationshipsNode = $xml->children('http://schemas.openxmlformats.org/package/2006/relationships');

        foreach ($relationshipsNode->Relationship as $relationship) {
            $attributes = $relationship->attributes();
            $targetMode = (string) ($attributes['TargetMode'] ?? '');

            if (strcasecmp($targetMode, 'External') === 0) {
                continue;
            }

            $id = (string) ($attributes['Id'] ?? '');
            $target = (string) ($attributes['Target'] ?? '');

            if ($id === '' || $target === '') {
                continue;
            }

            $target = str_replace('\\', '/', $target);
            $entry = str_starts_with($target, '/') ? ltrim($target, '/') : 'xl/'.$target;

            try {
                $relationships[$id] = $this->normalizeEntry($entry);
            } catch (WorkbookParseException) {
                // Never follow a relationship outside the package.
                continue;
            }
        }

        return $relationships;
    }

    private function normalizeEntry(string $entry): string
    {
        $entry = str_replace('\\', '/', $entry);
        $parts = [];

        foreach (explode('/', $entry) as $part) {
            if ($part === '' || $part === '.') {
                continue;
            }

            if ($part === '..') {
                throw new WorkbookParseException(
                    'INVALID_WORKBOOK',
                    'The workbook contains an unsafe internal path.',
                );
            }

            $parts[] = $part;
        }

        return implode('/', $parts);
    }
}
