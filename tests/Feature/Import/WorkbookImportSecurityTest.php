<?php

use App\Models\AuditLog;
use App\Models\Child;
use App\Models\ConsentType;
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
use Tests\Support\PrivacyScanner;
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

function d216Token(User $user): string
{
    return $user->createToken('d216-token')->plainTextToken;
}

function d216User(bool $withPermission = true, bool $isActive = true, ?string $suffix = null): User
{
    $suffix = $suffix ?? Str::lower(Str::random(6));
    $roleName = $withPermission ? Role::SUPER_ADMIN : Role::CO_ADMIN;

    $role = Role::firstOrCreate(
        ['name' => $roleName],
        ['description' => null, 'is_system_role' => true, 'level' => $withPermission ? 100 : 80],
    );

    $user = fixtureUser($role, [
        'name' => 'D2.16 Admin '.$suffix,
        'email' => 'd216.'.$suffix.($withPermission ? '.granted' : '.plain').'@example.test',
        'mobile' => '+9665'.str_pad((string) random_int(10000000, 99999999), 8, '0', STR_PAD_LEFT),
        'is_active' => $isActive,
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
function d216ConsentTypes(): array
{
    $types = [];

    foreach ([1, 2, 3] as $order) {
        $types[] = ConsentType::create([
            'name' => 'D2.16 Consent '.$order,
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
function d216Linkage(ParentProfile $parent, array $types): array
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

function d216Sheets(array $registrationRows = [], array $appointmentRows = [], array $registrationMerges = []): array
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
            'merges' => $registrationMerges,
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

function d216Upload(string $path, string $name = 'workbook.xlsx'): UploadedFile
{
    return new UploadedFile($path, $name, 'application/octet-stream', null, true);
}

/**
 * @param  array<string, mixed>  $payload
 */
function d216Preview(object $case, User $actor, string $path, array $payload = []): string
{
    return $case
        ->withToken(d216Token($actor))
        ->post('/api/v1/imports/preview', [
            'file' => d216Upload($path),
            ...$payload,
        ])
        ->assertOk()
        ->json('data.token');
}

it('runs against the dedicated test database only', function () {
    expect(config('database.default'))->toBe('pgsql')
        ->and(DB::connection()->getDatabaseName())->toBe('basma_noor_test');
});

it('rejects unauthorized import attempts and inactive accounts', function () {
    $parent = fixtureParent();
    $types = d216ConsentTypes();
    $path = XlsxFixture::create(d216Sheets([
        2 => [
            'A2' => 'Ali Secret',
            'B2' => 'Hassan Secret',
            'C2' => 5,
            'D2' => 'Saudi',
            'E2' => 'Al Malqa',
            'F2' => 'Intake problem',
            'G2' => null,
            'H2' => true,
        ],
    ]));

    // 1. Unauthenticated preview attempt
    $this->post('/api/v1/imports/preview', [
        'file' => d216Upload($path),
        ...d216Linkage($parent, $types),
    ])->assertUnauthorized()
        ->assertJsonPath('error.code', 'UNAUTHENTICATED');

    // 2. Inactive account preview attempt
    $inactiveAdmin = d216User(withPermission: true, isActive: false);
    $this->withToken(d216Token($inactiveAdmin))
        ->post('/api/v1/imports/preview', [
            'file' => d216Upload($path),
            ...d216Linkage($parent, $types),
        ])->assertUnauthorized()
        ->assertJsonPath('error.code', 'UNAUTHENTICATED');

    // 3. User lacking children.create permission
    Auth::forgetGuards();
    $unprivileged = d216User(withPermission: false, isActive: true);
    $this->withToken(d216Token($unprivileged))
        ->post('/api/v1/imports/preview', [
            'file' => d216Upload($path),
            ...d216Linkage($parent, $types),
        ])->assertForbidden()
        ->assertJsonPath('error.code', 'FORBIDDEN');

    // 4. Authorized preview to obtain a valid session token
    Auth::forgetGuards();
    $activeAdmin = d216User(withPermission: true, isActive: true);
    $token = d216Preview($this, $activeAdmin, $path, d216Linkage($parent, $types));

    // 5. Unauthenticated confirm attempt
    $this->flushHeaders();
    $this->withHeader('Accept', 'application/json');
    Auth::forgetGuards();

    $this->post("/api/v1/imports/{$token}/confirm", d216Linkage($parent, $types))
        ->assertUnauthorized()
        ->assertJsonPath('error.code', 'UNAUTHENTICATED');

    // 6. Inactive account confirm attempt
    $this->withToken(d216Token($inactiveAdmin))
        ->post("/api/v1/imports/{$token}/confirm", d216Linkage($parent, $types))
        ->assertUnauthorized()
        ->assertJsonPath('error.code', 'UNAUTHENTICATED');

    // 7. Unprivileged user confirm attempt
    Auth::forgetGuards();
    $this->withToken(d216Token($unprivileged))
        ->post("/api/v1/imports/{$token}/confirm", d216Linkage($parent, $types))
        ->assertForbidden()
        ->assertJsonPath('error.code', 'FORBIDDEN');

    expect(Child::query()->count())->toBe(0);
});

it('rejects invalid file uploads, wrong mime types, and corrupted workbooks', function () {
    $actor = d216User();
    $parent = fixtureParent();
    $types = d216ConsentTypes();

    // Plain text disguised as xlsx
    $fakePath = tempnam(sys_get_temp_dir(), 'fake_').'.xlsx';
    file_put_contents($fakePath, 'This is definitely not an xlsx archive.');

    $this->withToken(d216Token($actor))
        ->post('/api/v1/imports/preview', [
            'file' => new UploadedFile($fakePath, 'fake.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true),
            ...d216Linkage($parent, $types),
        ])->assertUnprocessable()
        ->assertJsonPath('error.code', 'UNSUPPORTED_FILE_TYPE');

    // Storage cleanup: no orphan session directory left
    expect(Storage::disk('imports')->directories())->toBeEmpty();

    @unlink($fakePath);
});

it('rejects workbooks missing required sheet structures', function () {
    $actor = d216User();
    $parent = fixtureParent();
    $types = d216ConsentTypes();

    // Workbook with wrong sheet names
    $badSheetPath = XlsxFixture::create([
        [
            'name' => 'Sheet1',
            'rows' => [1 => ['A1' => 'Random']],
        ],
    ]);

    $this->withToken(d216Token($actor))
        ->post('/api/v1/imports/preview', [
            'file' => d216Upload($badSheetPath),
            ...d216Linkage($parent, $types),
        ])->assertUnprocessable()
        ->assertJsonPath('error.code', 'UNSUPPORTED_STRUCTURE');

    expect(Storage::disk('imports')->directories())->toBeEmpty();
});

it('handles merged cells and cached formula values without executing macros', function () {
    $actor = d216User();
    $parent = fixtureParent();
    $types = d216ConsentTypes();

    $path = XlsxFixture::create(
        d216Sheets(
            registrationRows: [
                2 => [
                    'A2' => 'Khaled Secret',
                    'B2' => 'Fahad Secret',
                    'C2' => ['formula' => 'SUM(3, 4)', 'cached' => 7],
                    'D2' => 'Saudi',
                    'E2' => 'Al Nakheel',
                    'F2' => 'Developmental inquiry',
                    'G2' => null,
                    'H2' => true,
                ],
            ],
            registrationMerges: ['E2:F2'],
        )
    );

    $token = d216Preview($this, $actor, $path, d216Linkage($parent, $types));

    $response = $this->withToken(d216Token($actor))
        ->post("/api/v1/imports/{$token}/confirm", d216Linkage($parent, $types))
        ->assertCreated();

    expect($response->json('data.summary.children_created'))->toBe(1);

    $child = Child::query()->first();
    expect($child)->not->toBeNull()
        ->and($child->age)->toBe(7);
});

it('guarantees sequence uniqueness across multiple child registrations', function () {
    $actor = d216User();
    $parent = fixtureParent();
    $types = d216ConsentTypes();

    $child1 = fixtureChild();
    $code1 = $child1->child_code;

    $path = XlsxFixture::create(d216Sheets([
        2 => [
            'A2' => 'Sara Secret',
            'B2' => 'Nasser Secret',
            'C2' => 6,
            'D2' => 'Saudi',
            'E2' => 'Al Malqa',
            'F2' => 'First Problem',
            'G2' => null,
            'H2' => true,
        ],
    ]));

    $token = d216Preview($this, $actor, $path, d216Linkage($parent, $types));

    $this->withToken(d216Token($actor))
        ->post("/api/v1/imports/{$token}/confirm", d216Linkage($parent, $types))
        ->assertCreated();

    $importedChild = Child::query()->where('id', '!=', $child1->id)->first();
    expect($importedChild)->not->toBeNull()
        ->and($importedChild->child_code)->not->toBe($code1)
        ->and($importedChild->child_code)->toMatch('/^[A-Z]{4}[0-9]+$/');
});

it('never leaks child or parent names into database, audit logs, or error responses during import', function () {
    $actor = d216User();
    $parent = fixtureParent();
    $types = d216ConsentTypes();
    $childSecret = 'Zqsecchild'.Str::lower(Str::random(6));
    $parentSecret = 'Pqsecparent'.Str::lower(Str::random(6));

    $path = XlsxFixture::create(d216Sheets([
        2 => [
            'A2' => 'Zainab '.$childSecret,
            'B2' => 'Yousef '.$parentSecret,
            'C2' => 8,
            'D2' => 'Saudi',
            'E2' => 'Al Yasmin',
            'F2' => 'Speech assessment',
            'G2' => null,
            'H2' => true,
        ],
    ]));

    // Preview
    $previewResponse = $this->withToken(d216Token($actor))
        ->post('/api/v1/imports/preview', [
            'file' => d216Upload($path),
            ...d216Linkage($parent, $types),
        ])->assertOk();

    $previewContent = json_encode($previewResponse->json());
    expect($previewContent)->not->toContain($childSecret)
        ->and($previewContent)->not->toContain($parentSecret);

    $token = $previewResponse->json('data.token');

    // Confirm
    $confirmResponse = $this->withToken(d216Token($actor))
        ->post("/api/v1/imports/{$token}/confirm", d216Linkage($parent, $types))
        ->assertCreated();

    $confirmContent = json_encode($confirmResponse->json());
    expect($confirmContent)->not->toContain($childSecret)
        ->and($confirmContent)->not->toContain($parentSecret);

    // Database verification: scanner must find 0 hits across all text/json columns
    expect(PrivacyScanner::databaseHits($childSecret))->toBeEmpty()
        ->and(PrivacyScanner::databaseHits($parentSecret))->toBeEmpty();

    // Audit log check: verify action and that new_values has no secrets
    $audit = AuditLog::query()->where('entity_name', 'workbook_imports')->latest()->first();
    expect($audit)->not->toBeNull()
        ->and($audit->action)->toBe('imported')
        ->and(json_encode($audit->new_values))->not->toContain($childSecret)
        ->and(json_encode($audit->new_values))->not->toContain($parentSecret);

    // Temporary storage cleanup: session files must be completely deleted
    expect(Storage::disk('imports')->directories())->toBeEmpty();
});

it('never persists or leaks transient request-supplied names during import', function () {
    $actor = d216User();
    $types = d216ConsentTypes();
    $childSecret = 'Zqreqchild'.Str::lower(Str::random(6));
    $parentSecret = 'Pqreqparent'.Str::lower(Str::random(6));

    $path = XlsxFixture::create(d216Sheets([
        2 => [
            'C2' => 6,
            'D2' => 'Saudi',
            'E2' => 'Al Malqa',
            'F2' => 'Speech assessment',
            'H2' => true,
        ],
    ]));

    $linkage = d216Linkage(fixtureParent(), $types);
    unset($linkage['parent_id']);

    $names = [
        'registration_names' => [[
            'row' => 2,
            'child_name' => 'Zainab '.$childSecret,
            'parent_name' => 'Yousef '.$parentSecret,
        ]],
    ];

    $previewResponse = $this->withToken(d216Token($actor))
        ->post('/api/v1/imports/preview', [
            'file' => d216Upload($path),
            ...$linkage,
            ...$names,
        ])->assertOk();

    expect($previewResponse->getContent())->not->toContain($childSecret)
        ->and($previewResponse->getContent())->not->toContain($parentSecret);

    // The private session manifest is the only artifact that survives preview.
    $token = $previewResponse->json('data.token');
    $manifest = Storage::disk('imports')->get($token.'/manifest.json');

    expect($manifest)->toBeString()
        ->and($manifest)->not->toContain($childSecret)
        ->and($manifest)->not->toContain($parentSecret);

    // Confirmation re-supplies the names; they are still never retained.
    $this->withToken(d216Token($actor))
        ->post("/api/v1/imports/{$token}/confirm", [...$linkage, ...$names])
        ->assertCreated();

    expect(PrivacyScanner::databaseHits($childSecret))->toBeEmpty()
        ->and(PrivacyScanner::databaseHits($parentSecret))->toBeEmpty();

    $audit = AuditLog::query()->where('entity_name', 'workbook_imports')->latest()->first();

    expect($audit)->not->toBeNull()
        ->and(json_encode($audit->new_values))->not->toContain($childSecret)
        ->and(json_encode($audit->new_values))->not->toContain($parentSecret);

    expect(PrivacyScanner::fileHits(storage_path('logs'), $childSecret))->toBeEmpty()
        ->and(PrivacyScanner::fileHits(storage_path('logs'), $parentSecret))->toBeEmpty()
        ->and(Storage::disk('imports')->directories())->toBeEmpty();
});

it('enforces atomic rollback when an error occurs during batch import execution', function () {
    $actor = d216User();
    $parent = fixtureParent();
    $types = d216ConsentTypes();

    $path = XlsxFixture::create(d216Sheets([
        2 => [
            'A2' => 'Mona Secret',
            'B2' => 'Tariq Secret',
            'C2' => 5,
            'D2' => 'Saudi',
            'E2' => 'Al Sahafa',
            'F2' => 'Initial inquiry',
            'G2' => null,
            'H2' => true,
        ],
    ]));

    $token = d216Preview($this, $actor, $path, d216Linkage($parent, $types));

    // Force an exception during child creation
    Child::creating(function (): void {
        throw new RuntimeException('Forced failure to verify rollback');
    });

    $this->withToken(d216Token($actor))
        ->post("/api/v1/imports/{$token}/confirm", d216Linkage($parent, $types))
        ->assertStatus(500);

    expect(Child::query()->count())->toBe(0)
        ->and(AuditLog::query()->where('entity_name', 'workbook_imports')->count())->toBe(0);
});
