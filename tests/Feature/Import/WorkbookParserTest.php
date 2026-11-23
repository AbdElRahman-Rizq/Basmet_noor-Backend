<?php

use App\Import\Excel\ParsedWorkbook;
use App\Import\Excel\WorkbookParseException;
use App\Import\Excel\WorkbookParser;
use Illuminate\Support\Facades\File;
use Tests\Support\XlsxFixture;

afterEach(function () {
    File::deleteDirectory(storage_path('framework/testing/xlsx'));
});

/**
 * @return array<int, array{name: string, rows: array<int, array<string, mixed>>, merges?: array<int, string>}>
 */
function d213Sheets(): array
{
    return [
        [
            'name' => 'التسجيل_المبدأي',
            'rows' => [
                1 => [
                    'A1' => 'اسم الطفل',
                    'B1' => 'العمر',
                    'C1' => 'الجنسية',
                    'D1' => 'الحي',
                    'E1' => 'المشكلة المبدئية',
                    'F1' => 'مصدر المعرفة',
                ],
                2 => [
                    'A2' => 'Muhammad Ali',
                    'B2' => ' ٧ ',
                    'C2' => '  السعودية  ',
                    'D2' => 'Al Olaya',
                    'E2' => 'Speech delay',
                    'F2' => 'Referral',
                ],
            ],
        ],
        [
            'name' => 'حجز_ومتابعة_المواعيد',
            'rows' => [
                1 => ['A1' => 'تقرير المواعيد'],
                3 => [
                    'A3' => 'اسم الطفل',
                    'B3' => 'تاريخ الموعد',
                    'C3' => 'وقت الموعد',
                    'D3' => 'الفرع',
                    'E3' => 'الملاحظات',
                ],
                4 => [
                    'A4' => 'Child One',
                    'B4' => ['value' => 45000, 'style' => 1],
                    'C4' => '10:30',
                    'D4' => 'Main',
                    'E4' => 'note one',
                ],
                5 => [
                    'A5' => 'Child Two',
                    'B5' => ['value' => 45001, 'style' => 1],
                    'C5' => '11:00',
                    'D5' => 'Second',
                ],
                6 => [
                    'A6' => ['value' => null, 'style' => 3],
                    'B6' => ['value' => null, 'style' => 3],
                ],
            ],
        ],
        [
            'name' => 'إيصال_الموعد',
            'rows' => [
                1 => ['A1' => 'إيصال الموعد'],
                2 => ['A2' => 'Child One'],
            ],
        ],
    ];
}

/**
 * @param  array<int, array{name: string, rows: array<int, array<string, mixed>>, merges?: array<int, string>}>  $sheets
 * @param  array<string, mixed>  $options
 */
function d213Parse(array $sheets, array $options = []): ParsedWorkbook
{
    $extension = $options['extension'] ?? 'xlsx';
    $path = XlsxFixture::create($sheets, $options);

    return (new WorkbookParser)->parse($path, 'workbook.'.$extension);
}

/**
 * @return array<string, mixed>
 */
function d213Throw(callable $callback): array
{
    try {
        $callback();
    } catch (WorkbookParseException $exception) {
        return [
            'code' => $exception->errorCode,
            'message' => $exception->getMessage(),
            'details' => $exception->details,
        ];
    }

    throw new RuntimeException('Expected a WorkbookParseException.');
}

it('detects the three expected worksheets and distinguishes their shapes', function () {
    $workbook = d213Parse(d213Sheets());

    expect($workbook->hasAllExpectedSheets())->toBeTrue()
        ->and($workbook->containsMacros)->toBeFalse()
        ->and($workbook->sheet('registration')?->shape)->toBe('single')
        ->and($workbook->sheet('appointments')?->shape)->toBe('table')
        ->and($workbook->sheet('receipt')?->shape)->toBe('receipt')
        ->and($workbook->sheet('receipt')?->rows)->toBe([])
        ->and($workbook->sheet('registration')?->name)->toBe('التسجيل_المبدأي')
        ->and($workbook->sheet('appointments')?->name)->toBe('حجز_ومتابعة_المواعيد')
        ->and($workbook->sheet('receipt')?->name)->toBe('إيصال_الموعد');
});

it('parses the single registration record with normalized values', function () {
    $registration = d213Parse(d213Sheets())->sheet('registration');

    expect($registration->totalDataRows)->toBe(1)
        ->and($registration->headerRow)->toBe(1)
        ->and($registration->rows[0]->rowNumber)->toBe(2)
        ->and($registration->rows[0]->values)->toMatchArray([
            'child_name' => 'Muhammad Ali',
            'age' => '7',
            'nationality' => 'السعودية',
            'neighborhood' => 'Al Olaya',
            'initial_problem' => 'Speech delay',
            'knowledge_source' => 'Referral',
        ])
        ->and($registration->mappedFields())->toContain('child_name')->toContain('age');
});

it('parses appointment rows and preserves source row numbers', function () {
    $appointments = d213Parse(d213Sheets())->sheet('appointments');

    expect($appointments->headerRow)->toBe(3)
        ->and($appointments->totalDataRows)->toBe(2)
        ->and($appointments->rows)->toHaveCount(2)
        ->and($appointments->rows[0]->rowNumber)->toBe(4)
        ->and($appointments->rows[1]->rowNumber)->toBe(5)
        ->and($appointments->rows[0]->values['appointment_date'])->toBe('2023-03-15')
        ->and($appointments->rows[0]->values['appointment_time'])->toBe('10:30')
        ->and($appointments->rows[0]->values['branch'])->toBe('Main')
        ->and($appointments->rows[0]->values['notes'])->toBe('note one');
});

it('handles merged cells without treating the title row as headers', function () {
    $sheets = d213Sheets();
    $sheets[0]['rows'] = [
        1 => ['A1' => 'نموذج التسجيل المبدئي'],
        2 => [
            'A2' => 'اسم الطفل',
            'B2' => 'العمر',
            'C2' => 'الجنسية',
            'D2' => 'الحي',
            'E2' => 'المشكلة المبدئية',
        ],
        3 => [
            'A3' => 'Muhammad Ali',
            'B3' => 7,
            'C3' => 'Saudi',
            'D3' => 'Al Olaya',
            'E3' => 'Speech delay',
        ],
    ];
    $sheets[0]['merges'] = ['A1:E1'];

    $registration = d213Parse($sheets)->sheet('registration');

    expect($registration->headerRow)->toBe(2)
        ->and($registration->rows[0]->rowNumber)->toBe(3)
        ->and($registration->rows[0]->values['child_name'])->toBe('Muhammad Ali')
        ->and($registration->rows[0]->values['age'])->toBe(7);
});

it('uses cached formula values and never evaluates the formula', function () {
    $sheets = d213Sheets();
    $sheets[1]['rows'][4]['E4'] = ['formula' => '1+1', 'cached' => 'cached note'];
    $sheets[1]['rows'][5]['E5'] = ['formula' => '1+1'];

    $appointments = d213Parse($sheets)->sheet('appointments');

    expect($appointments->rows[0]->values['notes'])->toBe('cached note')
        ->and($appointments->rows[1]->values['notes'])->toBeNull()
        ->and($appointments->formulaCellCount)->toBe(2)
        ->and($appointments->formulaCellsWithoutCache)->toContain('E5');
});

it('skips blank and formatted-empty rows', function () {
    $appointments = d213Parse(d213Sheets())->sheet('appointments');

    expect($appointments->totalDataRows)->toBe(2)
        ->and($appointments->rows)->toHaveCount(2);
});

it('supports shared strings and inline strings', function () {
    $workbook = d213Parse(d213Sheets(), ['shared_strings' => true]);
    $registration = $workbook->sheet('registration');

    expect($registration->rows[0]->values['child_name'])->toBe('Muhammad Ali')
        ->and($registration->rows[0]->values['age'])->toBe('7')
        ->and($registration->rows[0]->values['nationality'])->toBe('السعودية');
});

it('supports a vertical label/value registration form without a header row', function () {
    $sheets = d213Sheets();
    $sheets[0]['rows'] = [
        1 => ['A1' => 'اسم الطفل', 'B1' => 'Muhammad Ali'],
        2 => ['A2' => 'العمر', 'B2' => 7],
        3 => ['A3' => 'الجنسية', 'B3' => 'Saudi'],
        4 => ['A4' => 'الحي', 'B4' => 'Al Olaya'],
        5 => ['A5' => 'المشكلة المبدئية', 'B5' => 'Speech delay'],
    ];
    unset($sheets[0]['merges']);

    $registration = d213Parse($sheets)->sheet('registration');

    expect($registration->rows)->toHaveCount(1)
        ->and($registration->rows[0]->values)->toMatchArray([
            'child_name' => 'Muhammad Ali',
            'age' => 7,
            'nationality' => 'Saudi',
            'neighborhood' => 'Al Olaya',
            'initial_problem' => 'Speech delay',
        ]);
});

it('reads a macro-enabled workbook without executing macros', function () {
    $workbook = d213Parse(d213Sheets(), ['extension' => 'xlsm', 'macros' => true]);

    expect($workbook->containsMacros)->toBeTrue()
        ->and($workbook->sheet('appointments')?->rows)->toHaveCount(2);
});

it('converts built-in and custom date styles', function () {
    $sheets = d213Sheets();
    $sheets[0]['rows'][1]['G1'] = 'تاريخ التسجيل';
    $sheets[0]['rows'][2]['G2'] = ['value' => 45000.5, 'style' => 2];

    $registration = d213Parse($sheets)->sheet('registration');

    expect($registration->rows[0]->values['registration_date'])->toBe('2023-03-15 12:00:00');
});

it('rejects unsupported file extensions', function () {
    $path = XlsxFixture::create(d213Sheets(), ['extension' => 'xls']);

    $error = d213Throw(fn () => (new WorkbookParser)->parse($path, 'workbook.xls'));

    expect($error['code'])->toBe('UNSUPPORTED_FILE_TYPE')
        ->and($error['details']['allowed_extensions'])->toBe(['xlsx', 'xlsm']);
});

it('rejects a non-spreadsheet file with a spreadsheet extension', function () {
    $path = storage_path('framework/testing/fake.xlsx');
    File::ensureDirectoryExists(dirname($path));
    File::put($path, 'this is not a workbook');

    $error = d213Throw(fn () => (new WorkbookParser)->parse($path, 'fake.xlsx'));

    expect($error['code'])->toBe('UNSUPPORTED_FILE_TYPE');

    File::delete($path);
});

it('rejects a zip container without workbook parts', function () {
    $directory = storage_path('framework/testing/bad-zip');
    File::ensureDirectoryExists($directory);
    $zipPath = $directory.'/bad.zip';
    $archive = new PharData($zipPath);
    $archive->addFromString('hello.txt', 'not a workbook');
    unset($archive);
    $xlsxPath = $directory.'/bad.xlsx';
    rename($zipPath, $xlsxPath);

    $error = d213Throw(fn () => (new WorkbookParser)->parse($xlsxPath, 'bad.xlsx'));

    expect($error['code'])->toBe('INVALID_WORKBOOK');

    File::deleteDirectory($directory);
});

it('rejects a workbook missing expected worksheets', function () {
    $sheets = [d213Sheets()[0]];
    $path = XlsxFixture::create($sheets);

    $error = d213Throw(fn () => (new WorkbookParser)->parse($path, 'workbook.xlsx'));

    expect($error['code'])->toBe('UNSUPPORTED_STRUCTURE')
        ->and($error['details']['missing_sheets'])->toBe(['حجز_ومتابعة_المواعيد', 'إيصال_الموعد']);
});

it('rejects a worksheet without a recognizable header and does not echo values', function () {
    $secret = 'Zainab Secret Name';
    $sheets = d213Sheets();
    $sheets[0]['rows'] = [
        1 => ['A1' => $secret, 'B1' => 'Ali Secret Name'],
    ];
    $path = XlsxFixture::create($sheets);

    $error = d213Throw(fn () => (new WorkbookParser)->parse($path, 'Zainab-Secret.xlsx'));
    $payload = json_encode($error, JSON_UNESCAPED_UNICODE);

    expect($error['code'])->toBe('HEADER_NOT_FOUND')
        ->and($error['details']['sheet'])->toBe('التسجيل_المبدأي')
        ->and($payload)->not->toContain($secret)
        ->and($payload)->not->toContain('Ali Secret Name')
        ->and($payload)->not->toContain('Zainab-Secret');
});

it('rejects a workbook larger than the configured limit', function () {
    config(['import.max_file_size' => 10]);
    $path = XlsxFixture::create(d213Sheets());

    $error = d213Throw(fn () => (new WorkbookParser)->parse($path, 'workbook.xlsx'));

    expect($error['code'])->toBe('FILE_TOO_LARGE')
        ->and($error['details']['max_bytes'])->toBe(10);
});

it('normalizes extended Arabic-Indic (Persian) digits and the Arabic decimal separator', function () {
    $sheets = d213Sheets();
    $sheets[0]['rows'][1]['G1'] = 'مسجل الداتا';
    $sheets[0]['rows'][2]['G2'] = ' ۷ ';
    $sheets[0]['rows'][1]['H1'] = 'الفرع';
    $sheets[0]['rows'][2]['H2'] = '۱٫۵';

    $registration = d213Parse($sheets)->sheet('registration');

    expect($registration->rows[0]->values['data_registrar'])->toBe('7')
        ->and($registration->rows[0]->values['branch'])->toBe('1.5');
});

it('converts dates using the 1904 date system declared by the workbook', function () {
    $sheets = d213Sheets();
    $sheets[0]['rows'][1]['G1'] = 'تاريخ التسجيل';
    $sheets[0]['rows'][2]['G2'] = ['value' => 45000.5, 'style' => 2];

    $registration = d213Parse($sheets, ['date1904' => true])->sheet('registration');

    expect($registration->rows[0]->values['registration_date'])->toBe('2027-03-16 12:00:00');
});

it('maps only the first column for a duplicated label and reports the duplicate as unmapped', function () {
    $sheets = d213Sheets();
    $sheets[0]['rows'][1] = [
        'A1' => 'اسم الطفل',
        'B1' => 'اسم الطفل',
        'C1' => 'العمر',
        'D1' => 'الجنسية',
        'E1' => 'الحي',
        'F1' => 'المشكلة المبدئية',
    ];

    $registration = d213Parse($sheets)->sheet('registration');

    expect($registration->rows[0]->values['child_name'])->toBe('Muhammad Ali')
        ->and($registration->unmappedColumns)->toContain('B');
});

it('reads a vertical form whose value cells and label cells are merged', function () {
    $sheets = d213Sheets();
    $sheets[0]['rows'] = [
        1 => ['C1' => 'اسم الطفل', 'D1' => 'Muhammad Ali'],
        2 => ['C2' => 'عمر الطفل', 'D2' => 7],
        3 => ['C3' => 'الجنسية', 'D3' => 'Saudi'],
        4 => ['C4' => 'المدينة الحي السكني', 'D4' => 'Al Olaya'],
        5 => ['C5' => 'تفاصيل المشكلة وملاحظات الاستقبال', 'D5' => 'Speech delay'],
    ];
    $sheets[0]['merges'] = ['D1:E1', 'C5:C6'];

    $registration = d213Parse($sheets)->sheet('registration');

    expect($registration->rows)->toHaveCount(1)
        ->and($registration->rows[0]->values)->toMatchArray([
            'child_name' => 'Muhammad Ali',
            'age' => 7,
            'nationality' => 'Saudi',
            'neighborhood' => 'Al Olaya',
            'initial_problem' => 'Speech delay',
        ]);
});

it('enforces the configured row limit', function () {
    config(['import.max_rows' => 2]);

    $error = d213Throw(fn () => d213Parse(d213Sheets()));

    expect($error['code'])->toBe('WORKBOOK_TOO_LARGE')
        ->and($error['details']['sheet'])->toBe('حجز_ومتابعة_المواعيد')
        ->and($error['details']['limit'])->toBe(2);
});

it('enforces the configured column limit', function () {
    config(['import.max_columns' => 3]);

    $error = d213Throw(fn () => d213Parse(d213Sheets()));

    expect($error['code'])->toBe('WORKBOOK_TOO_LARGE')
        ->and($error['details']['limit'])->toBe(3);
});

it('enforces the configured cell limit', function () {
    config(['import.max_cells' => 5]);

    $error = d213Throw(fn () => d213Parse(d213Sheets()));

    expect($error['code'])->toBe('WORKBOOK_TOO_LARGE')
        ->and($error['details']['limit'])->toBe(5);
});

it('parses the actual client workbook if available in the workspace', function () {
    $files = glob(base_path('XLSM_Sheets/*.xlsm'));
    if ($files === []) {
        $this->markTestSkipped('Actual client workbook not available');
    }

    $workbook = (new WorkbookParser)->parse($files[0], basename($files[0]));

    expect($workbook->containsMacros)->toBeTrue()
        ->and(array_keys($workbook->sheets))->toEqualCanonicalizing(['registration', 'appointments', 'receipt'])
        ->and($workbook->sheet('registration')->shape)->toBe('single')
        ->and($workbook->sheet('appointments')->shape)->toBe('table')
        ->and($workbook->sheet('appointments')->headerRow)->toBe(7)
        ->and($workbook->sheet('receipt')->shape)->toBe('receipt');
});
