<?php

use App\Models\AuditLog;
use App\Models\Child;
use App\Models\ConsentType;
use App\Models\ParentProfile;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

function d25Token(User $user): string
{
    return $user->createToken('d25-token')->plainTextToken;
}

function d25Grant(User $user, string $permissionName): void
{
    $permission = Permission::firstOrCreate(
        ['name' => $permissionName],
        ['module' => 'children'],
    );

    DB::table('role_permissions')->insertOrIgnore([
        'role_id' => $user->role_id,
        'permission_id' => $permission->id,
    ]);
}

function d25SuperAdmin(): User
{
    return fixtureUser(fixtureRole(Role::SUPER_ADMIN, 100), [
        'name' => 'D2.5 Super Admin',
        'email' => 'd25.super@example.test',
        'mobile' => '+966500000251',
    ]);
}

function d25CoAdmin(bool $withPermission = true): User
{
    $user = fixtureUser(fixtureRole(Role::CO_ADMIN, 80), [
        'name' => 'D2.5 Co Admin',
        'email' => 'd25.coadmin'.($withPermission ? '.granted' : '.plain').'@example.test',
        'mobile' => $withPermission ? '+966500000252' : '+966500000253',
    ]);

    if ($withPermission) {
        d25Grant($user, 'children.create');
    }

    return $user;
}

/**
 * @return array<int, ConsentType>
 */
function d25ConsentTypes(): array
{
    return [
        ConsentType::create([
            'name' => 'D2.5 Consent 01',
            'description' => 'Placeholder only.',
            'is_required' => true,
            'display_order' => 1,
            'is_active' => true,
        ]),
        ConsentType::create([
            'name' => 'D2.5 Consent 02',
            'description' => 'Placeholder only.',
            'is_required' => true,
            'display_order' => 2,
            'is_active' => true,
        ]),
        ConsentType::create([
            'name' => 'D2.5 Consent 03',
            'description' => 'Placeholder only.',
            'is_required' => true,
            'display_order' => 3,
            'is_active' => true,
        ]),
    ];
}

/**
 * @param  array<int, ConsentType>  $types
 * @return array<int, array<string, mixed>>
 */
function d25Consents(array $types): array
{
    return array_map(fn (ConsentType $type): array => [
        'consent_type_id' => $type->id,
        'consent_version' => 'v1',
        'consent_text_snapshot' => 'Center-approved consent text placeholder for tests.',
        'accepted_at' => now()->subDay()->toIso8601String(),
    ], $types);
}

/**
 * @param  array<int, ConsentType>  $types
 * @return array<string, mixed>
 */
function d25Payload(ParentProfile $parent, array $types, array $overrides = []): array
{
    return array_merge([
        'parent_id' => $parent->id,
        'child_name' => 'Muhammad Ali',
        'parent_name' => 'Ali Hassan',
        'age' => 7,
        'age_recorded_at' => now()->toDateString(),
        'nationality' => 'Saudi',
        'neighborhood' => 'Al Olaya',
        'initial_problem' => 'Speech delay',
        'knowledge_source_id' => null,
        'identity_verified' => true,
        'consents' => d25Consents($types),
    ], $overrides);
}

it('registers a child for an existing parent with three paper consents', function () {
    $actor = d25SuperAdmin();
    $parent = fixtureParent();
    $types = d25ConsentTypes();

    $response = $this->withToken(d25Token($actor))
        ->postJson('/api/v1/children', d25Payload($parent, $types))
        ->assertCreated()
        ->assertJsonPath('success', true)
        ->assertJsonPath('message', 'Child registered successfully')
        ->assertJsonPath('data.parent_id', $parent->id)
        ->assertJsonPath('data.age', 7)
        ->assertJsonPath('data.consents.0.accepted_by_user_id', null)
        ->assertJsonPath('data.consents.0.recorded_by_user_id', $actor->id)
        ->assertJsonPath('meta', null);

    $child = Child::query()->sole();

    expect($child->parent_id)->toBe($parent->id)
        ->and($child->child_code)->toMatch('/^[A-Z]{4}[0-9]+$/')
        ->and($child->child_code)->toStartWith('MUAL')
        ->and($child->sequence_number)->toBeGreaterThan(0)
        ->and($response->json('data.child_code'))->toBe($child->child_code)
        ->and($response->json('data.sequence_number'))->toBe($child->sequence_number)
        ->and(DB::table('child_consents')->count())->toBe(3)
        ->and(DB::table('child_consents')->whereNull('accepted_by_user_id')->count())->toBe(3)
        ->and(DB::table('child_consents')->where('recorded_by_user_id', $actor->id)->count())->toBe(3)
        ->and($child->parent->id)->toBe($parent->id)
        ->and($parent->children()->count())->toBe(1);

    $log = AuditLog::query()->where('record_id', $child->id)->sole();

    expect($log->action)->toBe('created')
        ->and($log->entity_name)->toBe('children')
        ->and($log->user_id)->toBe($actor->id)
        ->and($log->new_values)->not->toHaveKey('child_name')
        ->and($log->new_values)->not->toHaveKey('parent_name')
        ->and($log->new_values['consents'][0])->not->toHaveKey('consent_text_snapshot')
        ->and(json_encode($log->new_values))->not->toContain('Muhammad Ali')
        ->and(json_encode($log->new_values))->not->toContain('Ali Hassan');

    expect($response->getContent())
        ->not->toContain('Muhammad Ali')
        ->not->toContain('Ali Hassan')
        ->not->toContain('consent_text_snapshot');
});

it('lets a co admin with children.create register a child', function () {
    $actor = d25CoAdmin();
    $parent = fixtureParent();
    $types = d25ConsentTypes();

    $this->withToken(d25Token($actor))
        ->postJson('/api/v1/children', d25Payload($parent, $types))
        ->assertCreated()
        ->assertJsonPath('data.parent_id', $parent->id);
});

it('registers a child without a linked parent account', function () {
    $actor = d25SuperAdmin();
    $types = d25ConsentTypes();
    $payload = d25Payload(fixtureParent(), $types, ['parent_id' => null]);

    $this->withToken(d25Token($actor))
        ->postJson('/api/v1/children', $payload)
        ->assertCreated()
        ->assertJsonPath('data.parent_id', null);

    $child = Child::query()->sole();

    expect($child->parent_id)->toBeNull()
        ->and($child->parent)->toBeNull()
        ->and($child->child_code)->toStartWith('MUAL')
        ->and(DB::table('child_consents')->count())->toBe(3)
        ->and(DB::table('child_consents')->whereNull('accepted_by_user_id')->count())->toBe(3)
        ->and(DB::table('child_consents')->where('recorded_by_user_id', $actor->id)->count())->toBe(3)
        ->and(DB::table('parents')->count())->toBe(1);

    $log = AuditLog::query()->where('record_id', $child->id)->sole();

    expect($log->new_values)->toHaveKey('parent_id')
        ->and($log->new_values['parent_id'])->toBeNull()
        ->and(json_encode($log->new_values))->not->toContain('Muhammad Ali')
        ->and(json_encode($log->new_values))->not->toContain('Ali Hassan');
});

it('accepts a registration payload that omits parent_id entirely', function () {
    $actor = d25SuperAdmin();
    $types = d25ConsentTypes();
    $payload = d25Payload(fixtureParent(), $types);
    unset($payload['parent_id']);

    $this->withToken(d25Token($actor))
        ->postJson('/api/v1/children', $payload)
        ->assertCreated()
        ->assertJsonPath('data.parent_id', null);

    expect(Child::query()->sole()->parent_id)->toBeNull()
        ->and(DB::table('parents')->count())->toBe(1);
});

it('rejects registration when the parent does not exist', function () {
    $actor = d25SuperAdmin();
    $types = d25ConsentTypes();

    $this->withToken(d25Token($actor))
        ->postJson('/api/v1/children', d25Payload(fixtureParent(), $types, [
            'parent_id' => (string) Str::uuid(),
        ]))
        ->assertUnprocessable()
        ->assertJsonPath('error.code', 'VALIDATION_ERROR')
        ->assertJsonStructure(['error' => ['details' => ['parent_id']]]);

    expect(Child::query()->count())->toBe(0)
        ->and(DB::table('audit_logs')->count())->toBe(0);
});

it('rejects registration when the parent account is soft deleted', function () {
    $actor = d25SuperAdmin();
    $parent = fixtureParent();
    $parent->delete();
    $types = d25ConsentTypes();

    $this->withToken(d25Token($actor))
        ->postJson('/api/v1/children', d25Payload($parent, $types))
        ->assertUnprocessable()
        ->assertJsonPath('error.code', 'VALIDATION_ERROR')
        ->assertJsonStructure(['error' => ['details' => ['parent_id']]]);

    expect(Child::query()->count())->toBe(0);
});

it('rejects registration when a required consent is missing', function () {
    $actor = d25SuperAdmin();
    $parent = fixtureParent();
    $types = d25ConsentTypes();
    $consents = d25Consents($types);
    $missing = array_pop($consents);

    $this->withToken(d25Token($actor))
        ->postJson('/api/v1/children', d25Payload($parent, $types, ['consents' => $consents]))
        ->assertUnprocessable()
        ->assertJsonPath('error.code', 'CONSENTS_INCOMPLETE')
        ->assertJsonPath('error.details.missing_consent_type_ids.0', $missing['consent_type_id']);

    expect(Child::query()->count())->toBe(0)
        ->and(DB::table('child_consents')->count())->toBe(0)
        ->and(DB::table('audit_logs')->count())->toBe(0);
});

it('rejects a duplicated consent type', function () {
    $actor = d25SuperAdmin();
    $parent = fixtureParent();
    $types = d25ConsentTypes();
    $consents = d25Consents($types);
    $consents[] = $consents[0];

    $this->withToken(d25Token($actor))
        ->postJson('/api/v1/children', d25Payload($parent, $types, ['consents' => $consents]))
        ->assertUnprocessable()
        ->assertJsonPath('error.code', 'CONSENT_DUPLICATE');

    expect(Child::query()->count())->toBe(0);
});

it('rejects an unknown consent type', function () {
    $actor = d25SuperAdmin();
    $parent = fixtureParent();
    $types = d25ConsentTypes();
    $consents = d25Consents($types);
    $consents[0]['consent_type_id'] = (string) Str::uuid();

    $this->withToken(d25Token($actor))
        ->postJson('/api/v1/children', d25Payload($parent, $types, ['consents' => $consents]))
        ->assertUnprocessable()
        ->assertJsonPath('error.code', 'CONSENT_TYPE_INVALID');

    expect(Child::query()->count())->toBe(0);
});

it('rejects an extra non-required consent type until the optional policy is approved', function () {
    $actor = d25SuperAdmin();
    $parent = fixtureParent();
    $types = d25ConsentTypes();
    $optional = ConsentType::create([
        'name' => 'D2.5 Optional Consent',
        'description' => 'Placeholder only.',
        'is_required' => false,
        'display_order' => 4,
        'is_active' => true,
    ]);

    $this->withToken(d25Token($actor))
        ->postJson('/api/v1/children', d25Payload($parent, $types, [
            'consents' => array_merge(d25Consents($types), [d25Consents([$optional])[0]]),
        ]))
        ->assertUnprocessable()
        ->assertJsonPath('error.code', 'CONSENT_TYPE_INVALID');

    expect(Child::query()->count())->toBe(0);
});

it('requires an approved consent version and text snapshot', function (string $field) {
    $actor = d25SuperAdmin();
    $parent = fixtureParent();
    $types = d25ConsentTypes();
    $payload = d25Payload($parent, $types);
    unset($payload['consents'][0][$field]);

    $this->withToken(d25Token($actor))
        ->postJson('/api/v1/children', $payload)
        ->assertUnprocessable()
        ->assertJsonPath('error.code', 'VALIDATION_ERROR')
        ->assertJsonStructure(['error' => ['details' => ["consents.0.{$field}"]]]);

    expect(Child::query()->count())->toBe(0)
        ->and(DB::table('child_consents')->count())->toBe(0);
})->with([
    'missing consent version' => ['consent_version'],
    'missing consent text' => ['consent_text_snapshot'],
]);

it('rejects a consent accepted in the future', function () {
    $actor = d25SuperAdmin();
    $parent = fixtureParent();
    $types = d25ConsentTypes();
    $payload = d25Payload($parent, $types);
    $payload['consents'][0]['accepted_at'] = now()->addDay()->toIso8601String();

    $this->withToken(d25Token($actor))
        ->postJson('/api/v1/children', $payload)
        ->assertUnprocessable()
        ->assertJsonPath('error.code', 'CONSENT_DATE_INVALID');

    expect(Child::query()->count())->toBe(0);
});

it('rejects digital consent acceptance fields', function (string $field) {
    $actor = d25SuperAdmin();
    $parent = fixtureParent();
    $types = d25ConsentTypes();
    $payload = d25Payload($parent, $types);
    $payload['consents'][0][$field] = $actor->id;

    $this->withToken(d25Token($actor))
        ->postJson('/api/v1/children', $payload)
        ->assertUnprocessable()
        ->assertJsonPath('error.code', 'VALIDATION_ERROR')
        ->assertJsonStructure(['error' => ['details' => ["consents.0.{$field}"]]]);

    expect(Child::query()->count())->toBe(0);
})->with([
    'accepted_by_user_id' => ['accepted_by_user_id'],
    'recorded_by_user_id' => ['recorded_by_user_id'],
]);

it('rejects an actor without children.create', function () {
    $actor = d25CoAdmin(withPermission: false);
    $parent = fixtureParent();
    $types = d25ConsentTypes();

    $this->withToken(d25Token($actor))
        ->postJson('/api/v1/children', d25Payload($parent, $types))
        ->assertForbidden()
        ->assertJsonPath('error.code', 'FORBIDDEN');

    expect(Child::query()->count())->toBe(0)
        ->and(DB::table('child_consents')->count())->toBe(0)
        ->and(DB::table('audit_logs')->count())->toBe(0);
});

it('rejects unauthenticated and inactive actors', function () {
    $parent = fixtureParent();
    $types = d25ConsentTypes();
    $payload = d25Payload($parent, $types);

    $this->postJson('/api/v1/children', $payload)
        ->assertUnauthorized()
        ->assertJsonPath('error.code', 'UNAUTHENTICATED');

    $inactive = d25CoAdmin();
    $inactive->forceFill(['is_active' => false])->save();

    $this->withToken(d25Token($inactive))
        ->postJson('/api/v1/children', $payload)
        ->assertUnauthorized()
        ->assertJsonPath('error.code', 'UNAUTHENTICATED');

    expect(Child::query()->count())->toBe(0)
        ->and(DB::table('audit_logs')->count())->toBe(0);
});

it('rolls back the child, consents, and audit row when a later step fails', function () {
    $actor = d25SuperAdmin();
    $parent = fixtureParent();
    $types = d25ConsentTypes();

    Child::created(function (): void {
        throw new RuntimeException('forced failure after child insert');
    });

    $this->withToken(d25Token($actor))
        ->postJson('/api/v1/children', d25Payload($parent, $types))
        ->assertStatus(500)
        ->assertJsonPath('error.code', 'SERVER_ERROR');

    expect(Child::query()->count())->toBe(0)
        ->and(DB::table('child_consents')->count())->toBe(0)
        ->and(DB::table('audit_logs')->count())->toBe(0);
});

it('generates a distinct sequential code for each child of the same parent', function () {
    $actor = d25SuperAdmin();
    $parent = fixtureParent();
    $types = d25ConsentTypes();
    $token = d25Token($actor);

    $first = $this->withToken($token)
        ->postJson('/api/v1/children', d25Payload($parent, $types))
        ->assertCreated();

    $second = $this->withToken($token)
        ->postJson('/api/v1/children', d25Payload($parent, $types))
        ->assertCreated();

    $firstChild = Child::query()->whereKey($first->json('data.id'))->sole();
    $secondChild = Child::query()->whereKey($second->json('data.id'))->sole();

    expect($firstChild->parent_id)->toBe($parent->id)
        ->and($secondChild->parent_id)->toBe($parent->id)
        ->and($firstChild->child_code)->not->toBe($secondChild->child_code)
        ->and($secondChild->sequence_number)->toBe($firstChild->sequence_number + 1)
        ->and($parent->children()->count())->toBe(2)
        ->and(DB::table('parents')->count())->toBe(1)
        ->and(DB::table('users')->count())->toBe(2)
        ->and(DB::table('child_consents')->count())->toBe(6);
});

it('rejects unconfirmable names without consuming a sequence value', function () {
    $actor = d25SuperAdmin();
    $parent = fixtureParent();
    $types = d25ConsentTypes();
    $token = d25Token($actor);

    $first = $this->withToken($token)
        ->postJson('/api/v1/children', d25Payload($parent, $types))
        ->assertCreated();

    $this->withToken($token)
        ->postJson('/api/v1/children', d25Payload($parent, $types, ['child_name' => 'A']))
        ->assertUnprocessable()
        ->assertJsonPath('error.code', 'CHILD_NAME_UNCONFIRMABLE')
        ->assertJsonPath('error.details.fields.0', 'child_name');

    expect(Child::query()->count())->toBe(1);

    $second = $this->withToken($token)
        ->postJson('/api/v1/children', d25Payload($parent, $types))
        ->assertCreated();

    expect($second->json('data.sequence_number'))->toBe($first->json('data.sequence_number') + 1)
        ->and(Child::query()->count())->toBe(2);
});

it('does not persist or leak the child name in database, audit, or response', function () {
    $actor = d25SuperAdmin();
    $parent = fixtureParent();
    $types = d25ConsentTypes();
    $secretChild = 'Zainab Confidential';
    $secretParent = 'Yousef Confidential';

    $response = $this->withToken(d25Token($actor))
        ->postJson('/api/v1/children', d25Payload($parent, $types, [
            'child_name' => $secretChild,
            'parent_name' => $secretParent,
        ]))
        ->assertCreated();

    $childRow = json_encode(DB::table('children')->get());
    $consentRows = json_encode(DB::table('child_consents')->get());
    $parentRows = json_encode(DB::table('parents')->get());
    $userRows = json_encode(DB::table('users')->get());
    $auditRows = json_encode(DB::table('audit_logs')->get());

    expect($response->getContent())->not->toContain($secretChild)
        ->and($response->getContent())->not->toContain($secretParent)
        ->and($childRow)->not->toContain($secretChild)
        ->and($consentRows)->not->toContain($secretChild)
        ->and($parentRows)->not->toContain($secretChild)
        ->and($userRows)->not->toContain($secretChild)
        ->and($auditRows)->not->toContain($secretChild)
        ->and($auditRows)->not->toContain('consent_text_snapshot');
});
