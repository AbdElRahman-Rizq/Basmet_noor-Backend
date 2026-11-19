<?php

use App\Models\Child;
use App\Models\ConsentType;
use App\Models\ParentProfile;
use App\Models\Role;
use App\Models\User;
use App\Support\ChildCodeGenerator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Tests\Support\PrivacyScanner;

uses(RefreshDatabase::class);

function d26Token(User $user): string
{
    return $user->createToken('d26-token')->plainTextToken;
}

function d26SuperAdmin(): User
{
    return fixtureUser(fixtureRole(Role::SUPER_ADMIN, 100), [
        'name' => 'D2.6 Super Admin',
        'email' => 'd26.super@example.test',
        'mobile' => '+966500000261',
    ]);
}

/**
 * @return array<int, ConsentType>
 */
function d26ConsentTypes(): array
{
    return [
        ConsentType::create([
            'name' => 'D2.6 Consent 01',
            'description' => 'Placeholder only.',
            'is_required' => true,
            'display_order' => 1,
            'is_active' => true,
        ]),
        ConsentType::create([
            'name' => 'D2.6 Consent 02',
            'description' => 'Placeholder only.',
            'is_required' => true,
            'display_order' => 2,
            'is_active' => true,
        ]),
        ConsentType::create([
            'name' => 'D2.6 Consent 03',
            'description' => 'Placeholder only.',
            'is_required' => true,
            'display_order' => 3,
            'is_active' => true,
        ]),
    ];
}

/**
 * @param  array<int, ConsentType>  $types
 * @return array<string, mixed>
 */
function d26Payload(ParentProfile $parent, array $types, array $overrides = []): array
{
    return array_merge([
        'parent_id' => $parent->id,
        'child_name' => 'Muhammad Ali',
        'parent_name' => 'Ali Hassan',
        'age' => 8,
        'age_recorded_at' => now()->toDateString(),
        'nationality' => 'Saudi',
        'neighborhood' => 'Al Malqa',
        'initial_problem' => 'Behavioral assessment',
        'knowledge_source_id' => null,
        'identity_verified' => true,
        'consents' => array_map(fn (ConsentType $type): array => [
            'consent_type_id' => $type->id,
            'consent_version' => 'v1',
            'consent_text_snapshot' => 'Center-approved consent text placeholder for tests.',
            'accepted_at' => now()->subDay()->toIso8601String(),
        ], $types),
    ], $overrides);
}

it('never stores the submitted child or parent name in any database text column', function () {
    $actor = d26SuperAdmin();
    $parent = fixtureParent();
    $types = d26ConsentTypes();
    $childToken = 'Zqprivacychild'.Str::lower(Str::random(6));
    $parentToken = 'Pqprivacyparent'.Str::lower(Str::random(6));

    $response = $this->withToken(d26Token($actor))
        ->postJson('/api/v1/children', d26Payload($parent, $types, [
            'child_name' => 'Zainab '.$childToken,
            'parent_name' => 'Yousef '.$parentToken,
        ]))
        ->assertCreated();

    expect(PrivacyScanner::databaseHits($childToken))->toBe([])
        ->and(PrivacyScanner::databaseHits($parentToken))->toBe([])
        ->and($response->getContent())->not->toContain($childToken)
        ->and($response->getContent())->not->toContain($parentToken)
        ->and(Child::query()->count())->toBe(1);
});

it('uses the submitted names transiently and reflects them only in the generated code', function () {
    $actor = d26SuperAdmin();
    $parent = fixtureParent();
    $types = d26ConsentTypes();
    $childToken = 'Zqtransient'.Str::lower(Str::random(6));
    $parentToken = 'Pqtransient'.Str::lower(Str::random(6));

    $response = $this->withToken(d26Token($actor))
        ->postJson('/api/v1/children', d26Payload($parent, $types, [
            'child_name' => 'Noura '.$childToken,
            'parent_name' => 'Saleh '.$parentToken,
        ]))
        ->assertCreated();

    $child = Child::query()->sole();

    expect($child->child_code)->toStartWith('NOSA')
        ->and(PrivacyScanner::databaseHits($childToken))->toBe([])
        ->and(PrivacyScanner::databaseHits($parentToken))->toBe([])
        ->and($response->getContent())->not->toContain($childToken)
        ->and($response->getContent())->not->toContain($parentToken);
});

it('keeps names out of validation error responses and details', function () {
    $actor = d26SuperAdmin();
    $parent = fixtureParent();
    $types = d26ConsentTypes();
    $childToken = 'Zqvalidation'.Str::lower(Str::random(6));
    $parentToken = 'Pqvalidation'.Str::lower(Str::random(6));

    $payload = d26Payload($parent, $types, [
        'child_name' => 'Zainab '.$childToken,
        'parent_name' => 'Yousef '.$parentToken,
    ]);
    unset($payload['consents'][0]['consent_version']);

    $response = $this->withToken(d26Token($actor))
        ->postJson('/api/v1/children', $payload)
        ->assertUnprocessable()
        ->assertJsonPath('error.code', 'VALIDATION_ERROR')
        ->assertJsonStructure(['error' => ['details' => ['consents.0.consent_version']]]);

    expect($response->getContent())->not->toContain($childToken)
        ->and($response->getContent())->not->toContain($parentToken)
        ->and(json_encode($response->json('error.details')))->not->toContain($childToken)
        ->and(Child::query()->count())->toBe(0);
});

it('keeps names out of exception messages when the code cannot be generated', function () {
    $actor = d26SuperAdmin();
    $parent = fixtureParent();
    $types = d26ConsentTypes();
    $childToken = '913571357';
    $parentToken = '824682468';

    $response = $this->withToken(d26Token($actor))
        ->postJson('/api/v1/children', d26Payload($parent, $types, [
            'child_name' => $childToken,
            'parent_name' => $parentToken,
        ]))
        ->assertUnprocessable()
        ->assertJsonPath('error.code', 'CHILD_NAME_UNCONFIRMABLE');

    expect($response->getContent())->not->toContain($childToken)
        ->and($response->getContent())->not->toContain($parentToken);

    try {
        app(ChildCodeGenerator::class)->generate($childToken, $parentToken);
        $this->fail('Expected the generator to reject unconfirmable names.');
    } catch (InvalidArgumentException $exception) {
        expect($exception->getMessage())
            ->not->toContain($childToken)
            ->not->toContain($parentToken);
    }
});

it('keeps names out of application logs on success and on server errors', function () {
    $logPath = storage_path('logs/privacy-regression.log');
    File::delete($logPath);

    config([
        'logging.default' => 'privacy',
        'logging.channels.privacy' => [
            'driver' => 'single',
            'path' => $logPath,
            'level' => 'debug',
            'replace_placeholders' => true,
        ],
    ]);
    app('log')->forgetChannel('privacy');

    $actor = d26SuperAdmin();
    $parent = fixtureParent();
    $types = d26ConsentTypes();
    $childToken = 'Zqlogs'.Str::lower(Str::random(6));
    $parentToken = 'Pqlogs'.Str::lower(Str::random(6));
    $payload = d26Payload($parent, $types, [
        'child_name' => 'Zainab '.$childToken,
        'parent_name' => 'Yousef '.$parentToken,
    ]);

    $this->withToken(d26Token($actor))
        ->postJson('/api/v1/children', $payload)
        ->assertCreated();

    Child::created(function (): void {
        throw new RuntimeException('forced failure after child insert');
    });

    $this->withToken(d26Token($actor))
        ->postJson('/api/v1/children', $payload)
        ->assertStatus(500);

    Log::info('privacy-regression-log-marker');

    expect(File::exists($logPath))->toBeTrue();

    $contents = File::get($logPath);

    expect($contents)->toContain('privacy-regression-log-marker')
        ->and($contents)->not->toContain($childToken)
        ->and($contents)->not->toContain($parentToken);
});

it('has no name column, raw-row column, or import staging table in the schema', function () {
    $childColumns = PrivacyScanner::columnNames('children');
    $allColumns = array_map(
        fn (array $column): string => $column['column'],
        PrivacyScanner::scannableColumns(),
    );
    $tables = PrivacyScanner::tableNames();

    expect($childColumns)
        ->not->toContain('child_name')
        ->not->toContain('parent_name')
        ->not->toContain('name')
        ->not->toContain('identity_number')
        ->not->toContain('document_number')
        ->not->toContain('national_id');

    expect($allColumns)->not->toContain('child_name')
        ->and($allColumns)->not->toContain('raw_payload')
        ->and($allColumns)->not->toContain('raw_row')
        ->and($allColumns)->not->toContain('row_payload')
        ->and($allColumns)->not->toContain('sheet_rows')
        ->and($allColumns)->not->toContain('source_rows');

    foreach ($tables as $table) {
        expect($table)->not->toMatch('/(^|_)(import|staging|excel|workbook)(_|$)/i');
    }
});

it('leaves no names behind when registration is rejected', function () {
    $actor = d26SuperAdmin();
    $parent = fixtureParent();
    $types = d26ConsentTypes();
    $childToken = 'Zqrejected'.Str::lower(Str::random(6));
    $parentToken = 'Pqrejected'.Str::lower(Str::random(6));
    $payload = d26Payload($parent, $types, [
        'child_name' => 'Zainab '.$childToken,
        'parent_name' => 'Yousef '.$parentToken,
    ]);
    array_pop($payload['consents']);

    $this->withToken(d26Token($actor))
        ->postJson('/api/v1/children', $payload)
        ->assertUnprocessable()
        ->assertJsonPath('error.code', 'CONSENTS_INCOMPLETE');

    expect(PrivacyScanner::databaseHits($childToken))->toBe([])
        ->and(PrivacyScanner::databaseHits($parentToken))->toBe([])
        ->and(Child::query()->count())->toBe(0)
        ->and(DB::table('audit_logs')->count())->toBe(0);
});
