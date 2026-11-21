<?php

namespace Tests\Support;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use PharData;

/**
 * Builds tiny, valid OOXML workbooks for parser tests without ext-zip.
 *
 * Cell spec:
 *   'A1' => 'text'                         inline string
 *   'A1' => 7                              number
 *   'A1' => ['value' => 'x', 'type' => 'shared'|'inline'|'string'|'bool'|'date'|'error']
 *   'A1' => ['formula' => 'SUM(A1:A2)', 'cached' => 7]
 *   'A1' => ['value' => null, 'style' => 3] formatted empty cell
 */
final class XlsxFixture
{
    /**
     * @param  array<int, array{name: string, rows: array<int, array<string, mixed>>, merges?: array<int, string>}>  $sheets
     * @param  array{extension?: string, macros?: bool, shared_strings?: bool, date1904?: bool}  $options
     */
    public static function create(array $sheets, array $options = []): string
    {
        $directory = storage_path('framework/testing/xlsx/'.Str::uuid());
        File::ensureDirectoryExists($directory);

        $extension = $options['extension'] ?? 'xlsx';
        $zipPath = $directory.'/fixture.zip';
        $archive = new PharData($zipPath);

        foreach (self::files($sheets, $options) as $name => $content) {
            $archive->addFromString($name, $content);
        }

        unset($archive);

        $target = $directory.'/fixture.'.$extension;
        rename($zipPath, $target);

        return $target;
    }

    /**
     * @param  array<int, array{name: string, rows: array<int, array<string, mixed>>, merges?: array<int, string>}>  $sheets
     * @param  array<string, mixed>  $options
     * @return array<string, string>
     */
    private static function files(array $sheets, array $options): array
    {
        $shared = [];
        $useShared = (bool) ($options['shared_strings'] ?? false);

        if ($useShared) {
            foreach ($sheets as $sheet) {
                foreach ($sheet['rows'] as $row) {
                    foreach ($row as $cell) {
                        $value = is_array($cell) ? ($cell['value'] ?? null) : $cell;

                        if (is_string($value)) {
                            $shared[$value] ??= count($shared);
                        }
                    }
                }
            }
        }

        $files = [
            '[Content_Types].xml' => self::contentTypes($sheets, $useShared, (bool) ($options['macros'] ?? false)),
            '_rels/.rels' => self::rootRelationships(),
            'xl/workbook.xml' => self::workbook($sheets, (bool) ($options['date1904'] ?? false)),
            'xl/_rels/workbook.xml.rels' => self::workbookRelationships($sheets),
            'xl/styles.xml' => self::styles(),
        ];

        if ($useShared) {
            $files['xl/sharedStrings.xml'] = self::sharedStrings($shared);
        }

        foreach ($sheets as $index => $sheet) {
            $files['xl/worksheets/sheet'.($index + 1).'.xml'] = self::worksheet($sheet, $shared, $useShared);
        }

        if ($options['macros'] ?? false) {
            $files['xl/vbaProject.bin'] = "not-an-executable-macro\x00fixture";
        }

        return $files;
    }

    /**
     * @param  array<int, array{name: string}>  $sheets
     */
    private static function contentTypes(array $sheets, bool $sharedStrings, bool $macros): string
    {
        $overrides = [
            '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>',
            '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>',
        ];

        foreach (array_keys($sheets) as $index) {
            $overrides[] = '<Override PartName="/xl/worksheets/sheet'.($index + 1).'.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>';
        }

        if ($sharedStrings) {
            $overrides[] = '<Override PartName="/xl/sharedStrings.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sharedStrings+xml"/>';
        }

        if ($macros) {
            $overrides[] = '<Override PartName="/xl/vbaProject.bin" ContentType="application/vnd.ms-office.vbaProject"/>';
        }

        return self::xml('Types', 'http://schemas.openxmlformats.org/package/2006/content-types', implode('', $overrides));
    }

    private static function rootRelationships(): string
    {
        return self::xml(
            'Relationships',
            'http://schemas.openxmlformats.org/package/2006/relationships',
            '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>',
        );
    }

    /**
     * @param  array<int, array{name: string}>  $sheets
     */
    private static function workbook(array $sheets, bool $date1904): string
    {
        $sheetXml = '';

        foreach ($sheets as $index => $sheet) {
            $id = $index + 1;
            $sheetXml .= '<sheet name="'.self::escape($sheet['name']).'" sheetId="'.$id.'" r:id="rId'.$id.'"/>';
        }

        $body = '<workbookPr date1904="'.($date1904 ? '1' : '0').'"/><sheets>'.$sheetXml.'</sheets>';

        return self::xml(
            'workbook',
            'http://schemas.openxmlformats.org/spreadsheetml/2006/main',
            $body,
            ' xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"',
        );
    }

    /**
     * @param  array<int, array{name: string}>  $sheets
     */
    private static function workbookRelationships(array $sheets): string
    {
        $relationships = '';

        foreach (array_keys($sheets) as $index) {
            $id = $index + 1;
            $relationships .= '<Relationship Id="rId'.$id.'" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet'.$id.'.xml"/>';
        }

        return self::xml(
            'Relationships',
            'http://schemas.openxmlformats.org/package/2006/relationships',
            $relationships,
        );
    }

    private static function styles(): string
    {
        $body = <<<'XML'
<numFmts count="1"><numFmt numFmtId="164" formatCode="yyyy-mm-dd"/></numFmts>
<fonts count="1"><font><sz val="11"/><name val="Calibri"/></font></fonts>
<fills count="1"><fill><patternFill patternType="none"/></fill></fills>
<borders count="1"><border/></borders>
<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>
<cellXfs count="4">
<xf numFmtId="0" fontId="0" fillId="0" borderId="0"/>
<xf numFmtId="14" fontId="0" fillId="0" borderId="0" applyNumberFormat="1"/>
<xf numFmtId="164" fontId="0" fillId="0" borderId="0" applyNumberFormat="1"/>
<xf numFmtId="0" fontId="0" fillId="0" borderId="0"/>
</cellXfs>
<cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles>
XML;

        return self::xml(
            'styleSheet',
            'http://schemas.openxmlformats.org/spreadsheetml/2006/main',
            $body,
        );
    }

    /**
     * @param  array<string, int>  $shared
     */
    private static function sharedStrings(array $shared): string
    {
        $items = '';

        foreach ($shared as $value => $index) {
            $items .= '<si><t xml:space="preserve">'.self::escape((string) $value).'</t></si>';
        }

        return self::xml(
            'sst',
            'http://schemas.openxmlformats.org/spreadsheetml/2006/main',
            $items,
            ' count="'.count($shared).'" uniqueCount="'.count($shared).'"',
        );
    }

    /**
     * @param  array{name: string, rows: array<int, array<string, mixed>>, merges?: array<int, string>}  $sheet
     * @param  array<string, int>  $shared
     */
    private static function worksheet(array $sheet, array $shared, bool $useShared): string
    {
        $rows = '';

        foreach ($sheet['rows'] as $rowNumber => $cells) {
            $rowXml = '';

            foreach ($cells as $reference => $cell) {
                $rowXml .= self::cell((string) $reference, $cell, $shared, $useShared);
            }

            $rows .= '<row r="'.$rowNumber.'">'.$rowXml.'</row>';
        }

        $mergeXml = '';

        if (($sheet['merges'] ?? []) !== []) {
            $mergeXml = '<mergeCells count="'.count($sheet['merges']).'">';

            foreach ($sheet['merges'] as $range) {
                $mergeXml .= '<mergeCell ref="'.self::escape($range).'"/>';
            }

            $mergeXml .= '</mergeCells>';
        }

        return self::xml(
            'worksheet',
            'http://schemas.openxmlformats.org/spreadsheetml/2006/main',
            '<sheetData>'.$rows.'</sheetData>'.$mergeXml,
        );
    }

    /**
     * @param  array<string, int>  $shared
     */
    private static function cell(string $reference, mixed $cell, array $shared, bool $useShared): string
    {
        $style = 0;
        $formula = null;
        $cached = null;

        if (is_array($cell)) {
            $style = (int) ($cell['style'] ?? 0);
            $formula = $cell['formula'] ?? null;
            $cached = array_key_exists('cached', $cell) ? $cell['cached'] : null;
            $type = $cell['type'] ?? null;
            $value = array_key_exists('value', $cell) ? $cell['value'] : null;
        } else {
            $type = null;
            $value = $cell;
        }

        $attributes = ' r="'.$reference.'"';

        if ($style > 0) {
            $attributes .= ' s="'.$style.'"';
        }

        if ($formula !== null) {
            $inner = '<f>'.self::escape((string) $formula).'</f>';

            if ($cached !== null) {
                $inner .= '<v>'.self::escape((string) $cached).'</v>';
            }

            return '<c'.$attributes.'>'.$inner.'</c>';
        }

        if ($value === null) {
            return '<c'.$attributes.'/>';
        }

        if ($type === 'date') {
            return '<c'.$attributes.'><v>'.self::escape((string) $value).'</v></c>';
        }

        if ($type === 'bool' || is_bool($value)) {
            return '<c'.$attributes.' t="b"><v>'.($value ? '1' : '0').'</v></c>';
        }

        if ($type === 'error') {
            return '<c'.$attributes.' t="e"><v>'.self::escape((string) $value).'</v></c>';
        }

        if ($type === 'string') {
            return '<c'.$attributes.' t="str"><v>'.self::escape((string) $value).'</v></c>';
        }

        if (is_string($value) && ($type === 'shared' || $useShared)) {
            $index = $shared[$value] ?? 0;

            return '<c'.$attributes.' t="s"><v>'.$index.'</v></c>';
        }

        if (is_string($value)) {
            return '<c'.$attributes.' t="inlineStr"><is><t xml:space="preserve">'.self::escape($value).'</t></is></c>';
        }

        return '<c'.$attributes.'><v>'.self::escape((string) $value).'</v></c>';
    }

    private static function xml(string $root, string $namespace, string $body, string $extraAttributes = ''): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<'.$root.' xmlns="'.$namespace.'"'.$extraAttributes.'>'
            .$body
            .'</'.$root.'>';
    }

    private static function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }
}
