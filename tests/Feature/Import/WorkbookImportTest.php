<?php

use App\Import\ImportEvaluation;
use App\Import\ImportPreview;
use App\Import\ImportPreviewRow;
use App\Import\ImportRecord;
use App\Import\WorkbookImportExecutor;
use App\Models\Appointment;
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
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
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

function d215Token(User $user): string
{
    return $user->createToken('d215-token')->plainTextToken;
}

function d215Actor(bool $withPermission = true, string $suffix = 'a'): User
{
    $roleName = $withPermission ? Role::SUPER_ADMIN : Role::CO_ADMIN;

    $role = Role::firstOrCreate(
        ['name' => $roleName],
        ['description' => null, 'is_system_role' => true, 'level' => $withPermission ? 100 : 80],
    );

    $user = fixtureUser($role, [
        'name' => 'D2.15 Admin '.$suffix,
        'email' => 'd215.'.$suffix.($withPermission ? '.granted' : '.plain').'@example.test',
        'mobile' => $withPermission
            ? '+9665000003'.($suffix === 'a' ? '01' : '02')
            : '+9665000003'.($suffix === 'a' ? '03' : '04'),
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
function d215ConsentTypes(): array
{
    $types = [];

    foreach ([1, 2, 3] as $order) {
        $types[] = ConsentType::create([
            'name' => 'D2.15 Consent '.$order,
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
function d215Linkage(ParentProfile $parent, array $types): array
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
function d215Sheets(array $registrationRows = [], array $appointmentRows = []): array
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
function d215RegistrationRow(array $overrides = []): array
{
    return [
        2 => array_merge([
            'A2' => 'Zainab Secret',
            'B2' => 'Yousef Secret',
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
function d215AppointmentRow(array $overrides = []): array
{
    return [
        2 => array_merge([
            'A2' => 'Zainab Secret',
            'B2' => ['value' => 45000.5, 'style' => 2],
            'C2' => '10:30',
        ], $overrides),
    ];
}

function d215Upload(string $path, string $name = 'workbook.xlsx'): UploadedFile
{
    return new UploadedFile($path, $name, 'application/octet-stream', null, true);
}

/**
 * @param  array<string, mixed>  $payload
 */
function d215Preview(object $case, User $actor, string $path, array $payload = []): string
{
    return $case
        ->withToken(d215Token($actor))
        ->post('/api/v1/imports/preview', [
            'file' => d215Upload($path),
            ...$payload,
        ])
        ->assertOk()
        ->json('data.token');
}

it('imports eligible registrations and assessment appointments after explicit confirmation', function () {
    $actor = d215Actor();
    $parent = fixtureParent();
    $types = d215ConsentTypes();
    $branch = Branch::factory()->create(['name' => 'Main']);
    $existingChild = fixtureChild();
    KnowledgeSource::create(['name' => 'Referral', 'is_active' => true]);

    $path = XlsxFixture::create(d215Sheets(
        d215RegistrationRow(),
        d215AppointmentRow(),
    ));

    $token = d215Preview($this, $actor, $path, [
        ...d215Linkage($parent, $types),
        'appointment_links' => [
            2 => [
                'child_id' => $existingChild->id,
                'branch_id' => $branch->id,
            ],
        ],
    ]);

    $response = $this->withToken(d215Token($actor))
        ->post("/api/v1/imports/{$token}/confirm", [
            ...d215Linkage($parent, $types),
            'appointment_links' => [
                2 => [
                    'child_id' => $existingChild->id,
                    'branch_id' => $branch->id,
                ],
            ],
        ])
        ->assertCreated()
        ->assertJsonPath('success', true)
        ->assertJsonPath('message', 'Workbook imported successfully')
        ->assertJsonPath('data.summary.children_created', 1)
        ->assertJsonPath('data.summary.appointments_created', 1)
        ->assertJsonPath('data.summary.consent_records', 3)
        ->assertJsonPath('data.summary.rows_imported', 2)
        ->assertJsonPath('data.rows.0.kind', 'registration')
        ->assertJsonPath('data.rows.1.kind', 'appointment');

    $importId = $response->json('data.import_id');

    expect($importId)->toBeString()->toMatch('/^[0-9a-f-]{36}$/');

    expect(Child::query()->count())->toBe(2)
        ->and(DB::table('child_consents')->count())->toBe(3)
        ->and(DB::table('child_consents')->whereNull('accepted_by_user_id')->count())->toBe(3)
        ->and(Appointment::query()->count())->toBe(1);

    $appointment = Appointment::query()->first();

    expect($appointment->child_id)->toBe($existingChild->id)
        ->and($appointment->branch_id)->toBe($branch->id)
        ->and($appointment->scheduled_by_user_id)->toBe($actor->id)
        ->and($appointment->status)->toBeNull()
        ->and($appointment->specialist_id)->toBeNull()
        ->and($appointment->appointment_date)->not->toBeNull();

    $importAudit = AuditLog::query()->where('action', 'imported')->first();

    expect($importAudit)->not->toBeNull()
        ->and($importAudit->entity_name)->toBe('workbook_imports')
        ->and($importAudit->record_id)->toBe($importId)
        ->and($importAudit->new_values)->toMatchArray([
            'children_created' => 1,
            'appointments_created' => 1,
            'consent_records' => 3,
            'rows_imported' => 2,
        ]);

    // Success removes every temporary workbook artifact.
    expect(Storage::disk('imports')->directories())->toBe([]);

    // Names never reach the response, database, or audit trail.
    $payload = $response->getContent();

    expect($payload)->not->toContain('Zainab Secret')
        ->and($payload)->not->toContain('Yousef Secret')
        ->and($payload)->not->toContain('workbook.xlsx');

    $auditPayload = json_encode(AuditLog::query()->get()->toArray());

    expect($auditPayload)->not->toContain('Zainab Secret')
        ->and($auditPayload)->not->toContain('Yousef Secret');
});

it('refuses to execute a preview that is not fully eligible and deletes the workbook', function () {
    $actor = d215Actor();
    $types = d215ConsentTypes();
    KnowledgeSource::create(['name' => 'Referral', 'is_active' => true]);

    $path = XlsxFixture::create(d215Sheets(
        d215RegistrationRow(),
        d215AppointmentRow(),
    ));

    // Preview without any staff linkage: every row is ineligible.
    $token = d215Preview($this, $actor, $path);

    $this->withToken(d215Token($actor))
        ->post("/api/v1/imports/{$token}/confirm", [])
        ->assertUnprocessable()
        ->assertJsonPath('error.code', 'IMPORT_ROWS_INELIGIBLE');

    expect(Child::query()->count())->toBe(0)
        ->and(DB::table('child_consents')->count())->toBe(0)
        ->and(Appointment::query()->count())->toBe(0)
        ->and(AuditLog::query()->count())->toBe(0)
        ->and(Storage::disk('imports')->directories())->toBe([]);

    // The configured consent types were never used.
    expect($types)->toHaveCount(3);
});

it('cannot execute the same confirmed import twice', function () {
    $actor = d215Actor();
    $parent = fixtureParent();
    $types = d215ConsentTypes();
    KnowledgeSource::create(['name' => 'Referral', 'is_active' => true]);

    $path = XlsxFixture::create(d215Sheets(d215RegistrationRow()));

    $token = d215Preview($this, $actor, $path, d215Linkage($parent, $types));

    $this->withToken(d215Token($actor))
        ->post("/api/v1/imports/{$token}/confirm", d215Linkage($parent, $types))
        ->assertCreated();

    expect(Child::query()->count())->toBe(1)
        ->and(DB::table('child_consents')->count())->toBe(3);

    $this->withToken(d215Token($actor))
        ->post("/api/v1/imports/{$token}/confirm", d215Linkage($parent, $types))
        ->assertNotFound()
        ->assertJsonPath('error.code', 'IMPORT_SESSION_NOT_FOUND');

    expect(Child::query()->count())->toBe(1)
        ->and(DB::table('child_consents')->count())->toBe(3)
        ->and(Appointment::query()->count())->toBe(0)
        ->and(AuditLog::query()->where('action', 'imported')->count())->toBe(1);
});

it('rolls back every registration and appointment when a later write fails', function () {
    $actor = d215Actor();
    $parent = fixtureParent();
    $types = d215ConsentTypes();
    $branch = Branch::factory()->create();
    $knowledge = KnowledgeSource::create(['name' => 'Referral', 'is_active' => true]);

    $registrationPreview = new ImportPreviewRow(
        sheetKey: 'registration',
        sheetName: 'التسجيل_المبدأي',
        rowNumber: 2,
        kind: 'registration',
        eligible: true,
        fields: ['child_name', 'parent_name', 'age'],
        errors: [],
    );

    $appointmentPreview = new ImportPreviewRow(
        sheetKey: 'appointments',
        sheetName: 'حجز_ومتابعة_المواعيد',
        rowNumber: 2,
        kind: 'appointment',
        eligible: true,
        fields: ['appointment_date'],
        errors: [],
    );

    $preview = new ImportPreview(
        token: str_repeat('a', 64),
        expiresAt: now()->addHour()->toIso8601String(),
        containsMacros: false,
        sheetNames: [
            'registration' => 'التسجيل_المبدأي',
            'appointments' => 'حجز_ومتابعة_المواعيد',
        ],
        rows: [$registrationPreview, $appointmentPreview],
        unsupportedFields: [],
        unmappedColumns: [],
        notices: [],
    );

    $evaluation = new ImportEvaluation(
        preview: $preview,
        records: [
            new ImportRecord(
                kind: 'registration',
                sheet: 'التسجيل_المبدأي',
                rowNumber: 2,
                payload: [
                    'parent_id' => $parent->id,
                    'child_name' => 'Zainab Secret',
                    'parent_name' => 'Yousef Secret',
                    'age' => 7,
                    'nationality' => 'Saudi',
                    'neighborhood' => 'Al Olaya',
                    'initial_problem' => 'Speech delay',
                    'knowledge_source_id' => $knowledge->id,
                    'identity_verified' => true,
                    'consents' => array_map(fn (ConsentType $type): array => [
                        'consent_type_id' => $type->id,
                        'consent_version' => 'v1',
                        'consent_text_snapshot' => 'Center-approved consent text placeholder for tests.',
                        'accepted_at' => now()->subDay()->toIso8601String(),
                    ], $types),
                ],
            ),
            new ImportRecord(
                kind: 'appointment',
                sheet: 'حجز_ومتابعة_المواعيد',
                rowNumber: 2,
                payload: [
                    'child_id' => (string) Str::uuid(),
                    'branch_id' => $branch->id,
                    'specialist_id' => null,
                    'appointment_date' => '2026-01-01 10:30:00',
                ],
            ),
        ],
        importId: (string) Str::uuid(),
    );

    $thrown = null;

    try {
        app(WorkbookImportExecutor::class)->execute($evaluation, $actor);
    } catch (Throwable $exception) {
        $thrown = $exception;
    }

    expect($thrown)->not->toBeNull()
        ->and(Child::query()->count())->toBe(0)
        ->and(DB::table('child_consents')->count())->toBe(0)
        ->and(Appointment::query()->count())->toBe(0)
        ->and(AuditLog::query()->count())->toBe(0);
});

it('does not let another user confirm or steal a preview session', function () {
    $owner = d215Actor(suffix: 'a');
    $intruder = d215Actor(suffix: 'b');
    $parent = fixtureParent();
    $types = d215ConsentTypes();
    KnowledgeSource::create(['name' => 'Referral', 'is_active' => true]);

    $path = XlsxFixture::create(d215Sheets(d215RegistrationRow()));

    $token = d215Preview($this, $owner, $path, d215Linkage($parent, $types));

    Auth::forgetGuards();

    $intruderResponse = $this->withToken(d215Token($intruder))
        ->post("/api/v1/imports/{$token}/confirm", d215Linkage($parent, $types));

    $intruderResponse
        ->assertNotFound()
        ->assertJsonPath('error.code', 'IMPORT_SESSION_NOT_FOUND');

    expect(Child::query()->count())->toBe(0)
        ->and(Storage::disk('imports')->directories())->toHaveCount(1);
});

it('requires authentication and children.create permission to confirm', function () {
    $owner = d215Actor(suffix: 'a');
    $parent = fixtureParent();
    $types = d215ConsentTypes();
    KnowledgeSource::create(['name' => 'Referral', 'is_active' => true]);

    $path = XlsxFixture::create(d215Sheets(d215RegistrationRow()));

    $token = d215Preview($this, $owner, $path, d215Linkage($parent, $types));

    $this->flushHeaders();
    $this->withHeader('Accept', 'application/json');
    Auth::forgetGuards();

    $this->post("/api/v1/imports/{$token}/confirm", d215Linkage($parent, $types))
        ->assertUnauthorized()
        ->assertJsonPath('error.code', 'UNAUTHENTICATED');

    $plain = d215Actor(withPermission: false, suffix: 'c');

    $this->withToken(d215Token($plain))
        ->post("/api/v1/imports/{$token}/confirm", d215Linkage($parent, $types))
        ->assertForbidden()
        ->assertJsonPath('error.code', 'FORBIDDEN');

    expect(Child::query()->count())->toBe(0)
        ->and(Storage::disk('imports')->directories())->toHaveCount(1);
});

it('imports a child without a parent using transient staff-supplied names', function () {
    $actor = d215Actor();
    $types = d215ConsentTypes();
    KnowledgeSource::create(['name' => 'Referral', 'is_active' => true]);

    // The delivered workbook has no name values; staff supply them explicitly.
    $path = XlsxFixture::create(d215Sheets(d215RegistrationRow([
        'A2' => null,
        'B2' => null,
    ])));

    $linkage = d215Linkage(fixtureParent(), $types);
    unset($linkage['parent_id']);

    $names = [
        'registration_names' => [[
            'row' => 2,
            'child_name' => 'Noura Import',
            'parent_name' => 'Fahad Import',
        ]],
    ];

    $token = d215Preview($this, $actor, $path, [...$linkage, ...$names]);

    $this->withToken(d215Token($actor))
        ->post("/api/v1/imports/{$token}/confirm", [...$linkage, ...$names])
        ->assertCreated()
        ->assertJsonPath('data.summary.children_created', 1)
        ->assertJsonPath('data.summary.consent_records', 3);

    $child = Child::query()->sole();

    expect($child->parent_id)->toBeNull()
        ->and($child->parent)->toBeNull()
        ->and($child->child_code)->toStartWith('NOFA')
        ->and(DB::table('child_consents')->count())->toBe(3)
        ->and(DB::table('child_consents')->whereNull('accepted_by_user_id')->count())->toBe(3)
        ->and(DB::table('child_consents')->where('recorded_by_user_id', $actor->id)->count())->toBe(3)
        ->and(Storage::disk('imports')->directories())->toBeEmpty();
});

it('lets staff-supplied names override workbook names for code generation', function () {
    $actor = d215Actor();
    $parent = fixtureParent();
    $types = d215ConsentTypes();
    KnowledgeSource::create(['name' => 'Referral', 'is_active' => true]);

    $path = XlsxFixture::create(d215Sheets(d215RegistrationRow([
        'A2' => 'Stale Child',
        'B2' => 'Stale Parent',
    ])));

    $names = [
        'registration_names' => [[
            'row' => 2,
            'child_name' => 'Mona Override',
            'parent_name' => 'Sami Override',
        ]],
    ];

    $linkage = d215Linkage($parent, $types);
    $token = d215Preview($this, $actor, $path, [...$linkage, ...$names]);

    $this->withToken(d215Token($actor))
        ->post("/api/v1/imports/{$token}/confirm", [...$linkage, ...$names])
        ->assertCreated();

    $child = Child::query()->sole();

    expect($child->child_code)->toStartWith('MOSA')
        ->and($child->child_code)->not->toStartWith('STST')
        ->and($child->parent_id)->toBe($parent->id);
});

it('refuses confirmation when transient names are not re-supplied', function () {
    $actor = d215Actor();
    $types = d215ConsentTypes();
    KnowledgeSource::create(['name' => 'Referral', 'is_active' => true]);

    $path = XlsxFixture::create(d215Sheets(d215RegistrationRow([
        'A2' => null,
        'B2' => null,
    ])));

    $linkage = d215Linkage(fixtureParent(), $types);
    unset($linkage['parent_id']);

    $names = [
        'registration_names' => [[
            'row' => 2,
            'child_name' => 'Noura Import',
            'parent_name' => 'Fahad Import',
        ]],
    ];

    $token = d215Preview($this, $actor, $path, [...$linkage, ...$names]);

    // Names are never retained in the session manifest, so omitting them at
    // confirmation makes the row ineligible instead of silently reusing them.
    $this->withToken(d215Token($actor))
        ->post("/api/v1/imports/{$token}/confirm", $linkage)
        ->assertUnprocessable()
        ->assertJsonPath('error.code', 'IMPORT_ROWS_INELIGIBLE');

    expect(Child::query()->count())->toBe(0)
        ->and(DB::table('child_consents')->count())->toBe(0)
        ->and(Storage::disk('imports')->directories())->toBeEmpty();
});
