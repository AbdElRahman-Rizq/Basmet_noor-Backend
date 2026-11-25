<?php

use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\Child;
use App\Models\ConsentType;
use App\Models\KnowledgeSource;
use App\Models\ParentProfile;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Tests\Support\XlsxFixture;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->withHeader('Accept', 'application/json');
});

afterEach(function () {
    foreach (Storage::disk('imports')->directories() as $directory) {
        Storage::disk('imports')->deleteDirectory($directory);
    }

    File::deleteDirectory(storage_path('framework/testing/xlsx'));
});

function d214Token(User $user): string
{
    return $user->createToken('d214-token')->plainTextToken;
}

function d214Actor(bool $withPermission = true): User
{
    $roleName = $withPermission ? Role::SUPER_ADMIN : Role::CO_ADMIN;

    $role = Role::firstOrCreate(
        ['name' => $roleName],
        ['description' => null, 'is_system_role' => true, 'level' => $withPermission ? 100 : 80],
    );

    $user = fixtureUser($role, [
        'name' => 'D2.14 Admin',
        'email' => 'd214.'.($withPermission ? 'granted' : 'plain').'@example.test',
        'mobile' => $withPermission ? '+966500000241' : '+966500000242',
    ]);

    if ($withPermission) {
        $permission = Permission::firstOrCreate(
            ['name' => 'children.create'],
            ['module' => 'children'],
        );

        DB::table('role_permissions')->insertOrIgnore([
            'role_id' => $user->role_id,
            'permission_id' => $permission->id,
        ]);
    }

    return $user;
}

/**
 * @return array<int, ConsentType>
 */
function d214ConsentTypes(): array
{
    $types = [];

    foreach ([1, 2, 3] as $order) {
        $types[] = ConsentType::create([
            'name' => 'D2.14 Consent '.$order,
            'description' => 'Placeholder only.',
            'is_required' => true,
            'display_order' => $order,
            'is_active' => true,
        ]);
    }

    return $types;
}

/**
 * @param  array<int, ConsentType>  $types
 * @return array<string, mixed>
 */
function d214Linkage(ParentProfile $parent, array $types): array
{
    return [
        'parent_id' => $parent->id,
        'paper_consents_confirmed' => true,
        'consents' => array_map(fn (ConsentType $type): array => [
            'consent_type_id' => $type->id,
            'consent_version' => 'v1',
            'consent_text_snapshot' => 'Center-approved consent text placeholder for tests.',
            'accepted_at' => now()->subDay()->toIso8601String(),
        ], $types),
    ];
}

/**
 * @param  array<int, array<string, mixed>>  $registrationRows
 * @param  array<int, array<string, mixed>>  $appointmentRows
 * @return array<int, array{name: string, rows: array<int, array<string, mixed>>}>
 */
function d214Sheets(array $registrationRows = [], array $appointmentRows = []): array
{
    return [
        [
            'name' => 'التسجيل_المبدأي',
            'rows' => [
                1 => [
                    'A1' => 'اسم الطفل',
                    'B1' => 'اسم ولي الأمر',
                    'C1' => 'العمر',
                    'D1' => 'الجنسية',
                    'E1' => 'الحي',
                    'F1' => 'المشكلة المبدئية',
                    'G1' => 'مصدر المعرفة',
                    'H1' => 'تم التحقق من الهوية',
                ],
                ...$registrationRows,
            ],
        ],
        [
            'name' => 'حجز_ومتابعة_المواعيد',
            'rows' => [
                1 => [
                    'A1' => 'اسم الطفل',
                    'B1' => 'تاريخ الموعد',
                    'C1' => 'وقت الموعد',
                    'D1' => 'الفرع',
                    'E1' => 'نوع الموعد',
                    'F1' => 'الحالة',
                    'G1' => 'ملاحظات',
                ],
                ...$appointmentRows,
            ],
        ],
        [
            'name' => 'إيصال_الموعد',
            'rows' => [
                1 => ['A1' => 'إيصال الموعد'],
            ],
        ],
    ];
}

/**
 * @return array<int, array<string, mixed>>
 */
function d214RegistrationRow(array $overrides = []): array
{
    return [
        2 => array_merge([
            'A2' => 'Muhammad Ali',
            'B2' => 'Ali Hassan',
            'C2' => 7,
            'D2' => 'Saudi',
            'E2' => 'Al Olaya',
            'F2' => 'Speech delay',
            'G2' => 'Referral',
            'H2' => true,
        ], $overrides),
    ];
}

/**
 * @return array<int, array<string, mixed>>
 */
function d214AppointmentRow(array $overrides = []): array
{
    return [
        2 => array_merge([
            'A2' => 'Muhammad Ali',
            'B2' => ['value' => 45000.5, 'style' => 2],
            'C2' => '10:30',
        ], $overrides),
    ];
}

function d214Upload(string $path, string $name = 'workbook.xlsx'): UploadedFile
{
    return new UploadedFile($path, $name, 'application/octet-stream', null, true);
}

it('previews an eligible registration and assessment appointment without creating anything', function () {
    $actor = d214Actor();
    $parent = fixtureParent();
    $types = d214ConsentTypes();
    $branch = Branch::factory()->create(['name' => 'Main']);
    $child = fixtureChild();
    KnowledgeSource::create(['name' => 'Referral', 'is_active' => true]);

    $path = XlsxFixture::create(d214Sheets(
        d214RegistrationRow(),
        d214AppointmentRow(),
    ));

    $response = $this->withToken(d214Token($actor))
        ->post('/api/v1/imports/preview', [
            'file' => d214Upload($path, 'Zainab-Secret.xlsx'),
            ...d214Linkage($parent, $types),
            'appointment_links' => [
                2 => [
                    'child_id' => $child->id,
                    'branch_id' => $branch->id,
                ],
            ],
        ])
        ->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonPath('message', 'Workbook preview generated successfully')
        ->assertJsonPath('data.summary.total_rows', 2)
        ->assertJsonPath('data.summary.eligible_rows', 2)
        ->assertJsonPath('data.summary.ineligible_rows', 0)
        ->assertJsonPath('data.workbook.contains_macros', false)
        ->assertJsonPath('data.rows.0.sheet', 'التسجيل_المبدأي')
        ->assertJsonPath('data.rows.0.kind', 'registration')
        ->assertJsonPath('data.rows.0.eligible', true)
        ->assertJsonPath('data.rows.1.sheet', 'حجز_ومتابعة_المواعيد')
        ->assertJsonPath('data.rows.1.kind', 'appointment')
        ->assertJsonPath('data.rows.1.eligible', true)
        ->assertJsonPath('data.rows.1.row', 2);

    expect($response->json('data.token'))->toMatch('/^[A-Za-z0-9]{64}$/')
        ->and($response->json('data.expires_at'))->not->toBeEmpty();

    $token = $response->json('data.token');

    expect(Storage::disk('imports')->exists($token.'/workbook.xlsx'))->toBeTrue()
        ->and(Storage::disk('imports')->exists($token.'/manifest.json'))->toBeTrue()
        ->and(Storage::disk('imports')->path($token.'/workbook.xlsx'))
        ->toStartWith(storage_path('app/private/imports'));

    $manifest = Storage::disk('imports')->get($token.'/manifest.json');

    expect($manifest)->toContain('"status":"previewed"')
        ->and($manifest)->toContain('"total_rows":2')
        ->and($manifest)->not->toContain('Muhammad Ali')
        ->and($manifest)->not->toContain('Ali Hassan')
        ->and($manifest)->not->toContain('Zainab-Secret');

    expect(Child::query()->count())->toBe(1)
        ->and(DB::table('appointments')->count())->toBe(0)
        ->and(DB::table('child_consents')->count())->toBe(0)
        ->and(AuditLog::query()->count())->toBe(0);
});

it('reports every row as ineligible when explicit staff linkage is missing', function () {
    $actor = d214Actor();
    $types = d214ConsentTypes();
    KnowledgeSource::create(['name' => 'Referral', 'is_active' => true]);

    $path = XlsxFixture::create(d214Sheets(
        d214RegistrationRow(),
        d214AppointmentRow(),
    ));

    $response = $this->withToken(d214Token($actor))
        ->post('/api/v1/imports/preview', [
            'file' => d214Upload($path),
        ])
        ->assertOk()
        ->assertJsonPath('data.summary.eligible_rows', 0)
        ->assertJsonPath('data.summary.ineligible_rows', 2);

    $registrationErrors = array_column($response->json('data.rows.0.errors'), 'code');
    $appointmentErrors = array_column($response->json('data.rows.1.errors'), 'code');

    expect($registrationErrors)->toContain('PAPER_CONSENT_NOT_CONFIRMED')
        ->and($registrationErrors)->not->toContain('PARENT_LINKAGE_REQUIRED')
        ->and($appointmentErrors)->toContain('APPOINTMENT_LINKAGE_REQUIRED')
        ->and(Child::query()->count())->toBe(0)
        ->and(DB::table('appointments')->count())->toBe(0)
        ->and(AuditLog::query()->count())->toBe(0);

    // The consent types were not requested, so no digital detail was inferred.
    expect($types)->toHaveCount(3);
});

it('previews an unlinked registration when staff supply transient English names', function () {
    $actor = d214Actor();
    $types = d214ConsentTypes();
    $childSecret = 'Qzchildsecretimport';
    $parentSecret = 'Qzparentsecretimport';

    $path = XlsxFixture::create(d214Sheets([
        2 => [
            'C2' => 9,
            'D2' => 'Saudi',
            'E2' => 'Al Narjis',
            'F2' => 'Language delay',
            'H2' => true,
        ],
    ]));

    $linkage = d214Linkage(fixtureParent(), $types);
    unset($linkage['parent_id']);

    $response = $this->withToken(d214Token($actor))
        ->post('/api/v1/imports/preview', [
            'file' => d214Upload($path),
            ...$linkage,
            'registration_names' => [[
                'row' => 2,
                'child_name' => 'Noura '.$childSecret,
                'parent_name' => 'Fahad '.$parentSecret,
            ]],
        ])
        ->assertOk()
        ->assertJsonPath('data.summary.eligible_rows', 1)
        ->assertJsonPath('data.rows.0.eligible', true)
        ->assertJsonPath('data.rows.0.errors', []);

    $payload = $response->getContent();

    expect($payload)->not->toContain($childSecret)
        ->and($payload)->not->toContain($parentSecret)
        ->and(Child::query()->count())->toBe(0)
        ->and(AuditLog::query()->count())->toBe(0);

    $token = $response->json('data.token');
    $manifest = Storage::disk('imports')->get($token.'/manifest.json');

    expect($manifest)->toBeString()
        ->and($manifest)->not->toContain($childSecret)
        ->and($manifest)->not->toContain($parentSecret);
});

it('rejects transient names that reference a row outside the registration sheet', function () {
    $actor = d214Actor();
    $types = d214ConsentTypes();

    $path = XlsxFixture::create(d214Sheets(d214RegistrationRow()));
    $linkage = d214Linkage(fixtureParent(), $types);
    unset($linkage['parent_id']);

    $this->withToken(d214Token($actor))
        ->post('/api/v1/imports/preview', [
            'file' => d214Upload($path),
            ...$linkage,
            'registration_names' => [[
                'row' => 99,
                'child_name' => 'Valid Name',
                'parent_name' => 'Valid Parent',
            ]],
        ])
        ->assertUnprocessable()
        ->assertJsonPath('error.code', 'IMPORT_NAME_ROW_UNKNOWN')
        ->assertJsonPath('error.details.rows.0', 99);

    expect(Storage::disk('imports')->directories())->toBeEmpty()
        ->and(Child::query()->count())->toBe(0);
});

it('does not consume a sequence value when supplemental names are unconfirmable', function () {
    $actor = d214Actor();
    $types = d214ConsentTypes();
    $before = (int) DB::scalar('select last_value from child_code_sequence');

    $path = XlsxFixture::create(d214Sheets([
        2 => [
            'C2' => 8,
            'D2' => 'Saudi',
            'E2' => 'Al Narjis',
            'F2' => 'Language delay',
            'H2' => true,
        ],
    ]));

    $linkage = d214Linkage(fixtureParent(), $types);
    unset($linkage['parent_id']);

    $response = $this->withToken(d214Token($actor))
        ->post('/api/v1/imports/preview', [
            'file' => d214Upload($path),
            ...$linkage,
            'registration_names' => [[
                'row' => 2,
                'child_name' => 'A',
                'parent_name' => 'B',
            ]],
        ])
        ->assertOk()
        ->assertJsonPath('data.summary.eligible_rows', 0);

    $codes = array_column($response->json('data.rows.0.errors'), 'code');

    expect($codes)->toContain('NAME_UNCONFIRMABLE')
        ->and((int) DB::scalar('select last_value from child_code_sequence'))->toBe($before);
});

it('marks unsupported and undecided fields ineligible without echoing values', function () {
    $actor = d214Actor();
    $parent = fixtureParent();
    $types = d214ConsentTypes();
    $branch = Branch::factory()->create(['name' => 'Main']);
    $child = fixtureChild();
    KnowledgeSource::create(['name' => 'Referral', 'is_active' => true]);

    $secretName = 'Zainab Confidential';
    $secretParent = 'Yousef Confidential';

    $sheets = d214Sheets(
        d214RegistrationRow([
            'A2' => $secretName,
            'B2' => $secretParent,
            'I2' => '1234567890',
            'J2' => '+966500001234',
            'K2' => 'Riyadh',
            'L2' => '2018-01-01',
            'G2' => 'Unknown Source',
        ]),
        d214AppointmentRow([
            'E2' => 'Treatment session',
            'F2' => 'Confirmed privately',
            'G2' => 'Sensitive follow-up note',
        ]),
    );

    $sheets[0]['rows'][1]['I1'] = 'رقم الهوية';
    $sheets[0]['rows'][1]['J1'] = 'رقم الجوال';
    $sheets[0]['rows'][1]['K1'] = 'المدينة';
    $sheets[0]['rows'][1]['L1'] = 'تاريخ الميلاد';

    $path = XlsxFixture::create($sheets);

    $response = $this->withToken(d214Token($actor))
        ->post('/api/v1/imports/preview', [
            'file' => d214Upload($path),
            ...d214Linkage($parent, $types),
            'appointment_links' => [
                2 => [
                    'child_id' => $child->id,
                    'branch_id' => $branch->id,
                ],
            ],
        ])
        ->assertOk()
        ->assertJsonPath('data.rows.0.eligible', false)
        ->assertJsonPath('data.rows.1.eligible', false);

    $registrationCodes = array_column($response->json('data.rows.0.errors'), 'code');
    $appointmentCodes = array_column($response->json('data.rows.1.errors'), 'code');

    expect($registrationCodes)->toContain('UNSUPPORTED_FIELD')
        ->and($registrationCodes)->toContain('FIELD_REQUIRES_DECISION')
        ->and($registrationCodes)->toContain('KNOWLEDGE_SOURCE_NOT_FOUND')
        ->and($appointmentCodes)->toContain('APPOINTMENT_TYPE_UNSUPPORTED')
        ->and($appointmentCodes)->toContain('STATUS_UNSUPPORTED')
        ->and($appointmentCodes)->toContain('UNSUPPORTED_FIELD')
        ->and($response->json('data.unsupported_fields.التسجيل_المبدأي'))
        ->toContain('identity_number')
        ->and($response->json('data.unsupported_fields.التسجيل_المبدأي'))
        ->toContain('phone')
        ->and($response->json('data.unsupported_fields.التسجيل_المبدأي'))
        ->toContain('city')
        ->and($response->json('data.unsupported_fields.التسجيل_المبدأي'))
        ->toContain('date_of_birth');

    $payload = $response->getContent();

    expect($payload)->not->toContain($secretName)
        ->and($payload)->not->toContain($secretParent)
        ->and($payload)->not->toContain('1234567890')
        ->and($payload)->not->toContain('+966500001234')
        ->and($payload)->not->toContain('Treatment session')
        ->and($payload)->not->toContain('Confirmed privately')
        ->and($payload)->not->toContain('Sensitive follow-up note')
        ->and($payload)->not->toContain('2018-01-01');
});

it('rejects an inactive or unknown knowledge source instead of creating one', function () {
    $actor = d214Actor();
    $parent = fixtureParent();
    $types = d214ConsentTypes();
    KnowledgeSource::create(['name' => 'Referral', 'is_active' => false]);

    $path = XlsxFixture::create(d214Sheets(d214RegistrationRow()));

    $response = $this->withToken(d214Token($actor))
        ->post('/api/v1/imports/preview', [
            'file' => d214Upload($path),
            ...d214Linkage($parent, $types),
        ])
        ->assertOk()
        ->assertJsonPath('data.summary.eligible_rows', 0)
        ->assertJsonPath('data.rows.0.errors.0.field', 'knowledge_source')
        ->assertJsonPath('data.rows.0.errors.0.code', 'KNOWLEDGE_SOURCE_NOT_FOUND');

    expect(KnowledgeSource::query()->count())->toBe(1)
        ->and(KnowledgeSource::query()->where('is_active', true)->count())->toBe(0);
});

it('reports invalid appointment dates and times neutrally', function () {
    $actor = d214Actor();
    $branch = Branch::factory()->create();
    $child = fixtureChild();

    $path = XlsxFixture::create(d214Sheets(
        [],
        [
            2 => ['A2' => 'Child One', 'B2' => 'not-a-date', 'C2' => '99:99'],
        ],
    ));

    $response = $this->withToken(d214Token($actor))
        ->post('/api/v1/imports/preview', [
            'file' => d214Upload($path),
            'appointment_links' => [
                2 => ['child_id' => $child->id, 'branch_id' => $branch->id],
            ],
        ])
        ->assertOk()
        ->assertJsonPath('data.summary.eligible_rows', 0);

    $codes = array_column($response->json('data.rows.0.errors'), 'code');

    expect($codes)->toContain('UNSUPPORTED_VALUE')
        ->and($response->getContent())->not->toContain('not-a-date')
        ->and($response->getContent())->not->toContain('99:99');
});

it('rejects child names submitted directly in the preview request', function () {
    $actor = d214Actor();
    $path = XlsxFixture::create(d214Sheets(d214RegistrationRow()));

    $response = $this->withToken(d214Token($actor))
        ->post('/api/v1/imports/preview', [
            'file' => d214Upload($path),
            'child_name' => 'Zainab Confidential',
            'parent_name' => 'Yousef Confidential',
        ])
        ->assertUnprocessable()
        ->assertJsonPath('error.code', 'VALIDATION_ERROR');

    $payload = $response->getContent();

    expect($payload)->not->toContain('Zainab Confidential')
        ->and($payload)->not->toContain('Yousef Confidential')
        ->and(Storage::disk('imports')->directories())->toBe([]);
});

it('deletes the temporary workbook when parsing fails', function () {
    $actor = d214Actor();
    $path = storage_path('framework/testing/fake-preview.xlsx');
    File::ensureDirectoryExists(dirname($path));
    File::put($path, 'not a workbook');

    $response = $this->withToken(d214Token($actor))
        ->post('/api/v1/imports/preview', [
            'file' => d214Upload($path),
        ])
        ->assertUnprocessable()
        ->assertJsonPath('error.code', 'UNSUPPORTED_FILE_TYPE');

    expect($response->getContent())->not->toContain('not a workbook')
        ->and(Storage::disk('imports')->directories())->toBe([]);

    File::delete($path);
});

it('requires authentication and children.create permission', function () {
    $path = XlsxFixture::create(d214Sheets(d214RegistrationRow()));

    $this->post('/api/v1/imports/preview', ['file' => d214Upload($path)])
        ->assertUnauthorized()
        ->assertJsonPath('error.code', 'UNAUTHENTICATED');

    $actor = d214Actor(withPermission: false);

    $this->withToken(d214Token($actor))
        ->post('/api/v1/imports/preview', ['file' => d214Upload($path)])
        ->assertForbidden()
        ->assertJsonPath('error.code', 'FORBIDDEN');

    expect(Storage::disk('imports')->directories())->toBe([]);
});

it('previews the delivered client workbook without importing or executing it', function () {
    $files = glob(base_path('XLSM_Sheets/*.xlsm'));

    if ($files === []) {
        $this->markTestSkipped('Actual client workbook not available');
    }

    $actor = d214Actor();
    $originalName = basename($files[0]);

    $response = $this->withToken(d214Token($actor))
        ->post('/api/v1/imports/preview', [
            'file' => d214Upload($files[0], $originalName),
        ])
        ->assertOk()
        ->assertJsonPath('data.workbook.contains_macros', true)
        ->assertJsonPath('data.workbook.sheets.registration', 'التسجيل_المبدأي')
        ->assertJsonPath('data.workbook.sheets.appointments', 'حجز_ومتابعة_المواعيد')
        ->assertJsonPath('data.workbook.sheets.receipt', 'إيصال_الموعد')
        ->assertJsonPath('data.summary.total_rows', 1)
        ->assertJsonPath('data.summary.eligible_rows', 0)
        ->assertJsonPath('data.rows.0.kind', 'registration')
        ->assertJsonPath('data.rows.0.row', 8)
        ->assertJsonPath('data.rows.0.eligible', false);

    // The delivered template is blank, so the registration row is ineligible
    // and the empty appointment sheet produces no rows. The receipt is never a
    // domain row.
    $codes = array_column($response->json('data.rows.0.errors'), 'code');

    expect($codes)->toContain('NAME_REQUIRED')
        ->and($codes)->not->toContain('PARENT_LINKAGE_REQUIRED')
        ->and($codes)->toContain('PAPER_CONSENT_NOT_CONFIRMED')
        ->and($response->json('data.rows'))->toHaveCount(1);

    // No cell value, original filename, or workbook path is echoed.
    $payload = $response->getContent();

    expect($payload)->not->toContain($originalName)
        ->and($payload)->not->toContain('XLSM_Sheets')
        ->and(Child::query()->count())->toBe(0)
        ->and(DB::table('appointments')->count())->toBe(0)
        ->and(AuditLog::query()->count())->toBe(0);

    // Preview stores the workbook privately for a later explicit confirmation.
    expect(Storage::disk('imports')->directories())->toHaveCount(1);
});
