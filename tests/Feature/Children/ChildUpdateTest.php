<?php

use App\Models\AuditLog;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

/**
 * T-3.11 / D-064: administrative child update.
 *
 * Only age, nationality, and neighborhood may change. The child code, the
 * sequence number, the parent link, and identity verification are rejected
 * rather than ignored, and age always refreshes age_recorded_at server-side.
 */
beforeEach(function () {
    $this->seed(RoleSeeder::class);
    $this->seed(PermissionSeeder::class);
    $this->seed(RolePermissionSeeder::class);
});

function d8Token(User $user): string
{
    return $user->createToken('d8-token')->plainTextToken;
}

function d8Staff(string $role, int $level, string $suffix): User
{
    return fixtureUser(fixtureRole($role, $level), [
        'name' => 'D8 '.$role,
        'email' => "d8.{$suffix}@example.test",
        'mobile' => null,
    ]);
}

function d8CoAdmin(string $suffix = 'co-admin'): User
{
    return d8Staff(Role::CO_ADMIN, 80, $suffix);
}

function d8UpdateUrl(string $childId): string
{
    return '/api/v1/children/'.$childId;
}

it('updates a single approved field for a co admin', function (string $field, mixed $value) {
    $child = fixtureChild();
    $token = d8Token(d8CoAdmin());

    $response = $this->withToken($token)
        ->patchJson(d8UpdateUrl($child->id), [$field => $value])
        ->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonPath('message', 'Child updated successfully')
        ->assertJsonPath('data.'.$field, $value);

    expect($child->fresh()->{$field})->toBe($value)
        ->and($response->json('data'))->not->toHaveKeys([
            'child_name', 'parent_name', 'name', 'consents', 'sequence_number',
        ]);
})->with([
    'age' => ['age', 9],
    'nationality' => ['nationality', 'Saudi'],
    'neighborhood' => ['neighborhood', 'Al Olaya'],
]);

it('lets a super admin update a child through the bypass', function () {
    $child = fixtureChild();
    $token = d8Token(d8Staff(Role::SUPER_ADMIN, 100, 'super-admin'));

    $this->withToken($token)
        ->patchJson(d8UpdateUrl($child->id), ['age' => 10])
        ->assertOk()
        ->assertJsonPath('data.age', 10);
});

it('forbids roles without children.update', function (string $role, int $level) {
    $child = fixtureChild();
    $originalAge = $child->age;
    $token = d8Token(d8Staff($role, $level, strtolower($role)));

    $this->withToken($token)
        ->patchJson(d8UpdateUrl($child->id), ['age' => $originalAge + 1])
        ->assertForbidden()
        ->assertJsonPath('error.code', 'FORBIDDEN');

    expect($child->fresh()->age)->toBe($originalAge)
        ->and(AuditLog::query()->count())->toBe(0);
})->with([
    'SPECIALIST' => [Role::SPECIALIST, 40],
    'PARENT' => ['PARENT', 20],
    'RECEPTION' => ['RECEPTION', 10],
]);

it('lets an explicit deny override the seeded co admin permission', function () {
    $actor = d8CoAdmin('denied');
    $token = d8Token($actor);
    $child = fixtureChild();

    $permission = Permission::query()->where('name', 'children.update')->sole();

    DB::table('user_permissions')->insert([
        'user_id' => $actor->id,
        'permission_id' => $permission->id,
        'is_granted' => false,
        'granted_by_user_id' => null,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $this->withToken($token)
        ->patchJson(d8UpdateUrl($child->id), ['age' => 11])
        ->assertForbidden()
        ->assertJsonPath('error.code', 'FORBIDDEN');

    expect($child->fresh()->age)->not->toBe(11);
});

it('rejects unauthenticated updates', function () {
    $child = fixtureChild();

    $this->patchJson(d8UpdateUrl($child->id), ['age' => 9])
        ->assertUnauthorized()
        ->assertJsonPath('error.code', 'UNAUTHENTICATED');
});

it('returns 404 for unknown and soft-deleted children', function () {
    $token = d8Token(d8CoAdmin());

    $this->withToken($token)
        ->patchJson(d8UpdateUrl(Str::uuid()), ['age' => 9])
        ->assertNotFound()
        ->assertJsonPath('error.code', 'NOT_FOUND');

    $child = fixtureChild();
    $child->delete();

    $this->withToken($token)
        ->patchJson(d8UpdateUrl($child->id), ['age' => 9])
        ->assertNotFound()
        ->assertJsonPath('error.code', 'NOT_FOUND');

    expect(AuditLog::query()->count())->toBe(0);
});

it('rejects forbidden and unknown keys and leaves the row unchanged', function (string $key, mixed $value) {
    $child = fixtureChild();
    $before = Arr::only($child->fresh()->getAttributes(), [
        'age', 'nationality', 'neighborhood', 'child_code', 'sequence_number',
        'parent_id', 'identity_verified', 'age_recorded_at', 'initial_problem',
        'knowledge_source_id',
    ]);
    $token = d8Token(d8CoAdmin());

    $this->withToken($token)
        ->patchJson(d8UpdateUrl($child->id), ['age' => $child->age + 1, $key => $value])
        ->assertStatus(422)
        ->assertJsonPath('success', false)
        ->assertJsonPath('error.code', 'VALIDATION_ERROR')
        ->assertJsonValidationErrors($key, 'error.details');

    expect(Arr::only($child->fresh()->getAttributes(), array_keys($before)))->toBe($before)
        ->and(AuditLog::query()->count())->toBe(0);
})->with([
    'child_code' => ['child_code', 'ZZZZ999'],
    'sequence_number' => ['sequence_number', 999999],
    'parent_id' => ['parent_id', '00000000-0000-4000-8000-000000000000'],
    'identity_verified' => ['identity_verified', true],
    'age_recorded_at' => ['age_recorded_at', '2020-01-01'],
    'initial_problem' => ['initial_problem', 'Rewritten problem'],
    'knowledge_source_id' => ['knowledge_source_id', '00000000-0000-4000-8000-000000000001'],
    'child_name' => ['child_name', 'Ali'],
    'parent_name' => ['parent_name', 'Sami'],
    'consents' => ['consents', [['consent_type_id' => '00000000-0000-4000-8000-000000000002']]],
    'unknown_key' => ['nickname', 'Ali'],
]);

it('rejects forbidden keys even when sent as null or empty', function (string $key, mixed $value) {
    $child = fixtureChild();
    $originalAge = $child->age;
    $token = d8Token(d8CoAdmin());

    $this->withToken($token)
        ->patchJson(d8UpdateUrl($child->id), ['age' => $originalAge + 1, $key => $value])
        ->assertStatus(422)
        ->assertJsonPath('error.code', 'VALIDATION_ERROR')
        ->assertJsonValidationErrors($key, 'error.details');

    expect($child->fresh()->age)->toBe($originalAge);
})->with([
    'child_code null' => ['child_code', null],
    'parent_id empty' => ['parent_id', ''],
    'identity_verified null' => ['identity_verified', null],
    'age_recorded_at null' => ['age_recorded_at', null],
]);

it('stamps age_recorded_at with today when age is sent', function () {
    $child = fixtureChild(['age_recorded_at' => '2020-01-01']);
    $token = d8Token(d8CoAdmin());

    $this->withToken($token)
        ->patchJson(d8UpdateUrl($child->id), ['age' => 12])
        ->assertOk()
        ->assertJsonPath('data.age', 12)
        ->assertJsonPath('data.age_recorded_at', today()->toDateString());

    expect($child->fresh()->age_recorded_at?->toDateString())->toBe(today()->toDateString());
});

it('never changes the child code or sequence number', function () {
    $child = fixtureChild();
    $code = $child->child_code;
    $sequence = $child->sequence_number;
    $token = d8Token(d8CoAdmin());

    $this->withToken($token)
        ->patchJson(d8UpdateUrl($child->id), ['nationality' => 'Kuwaiti'])
        ->assertOk();

    $fresh = $child->fresh();

    expect($fresh->child_code)->toBe($code)
        ->and($fresh->sequence_number)->toBe($sequence);
});

it('audits only the changed fields with old and new values', function () {
    $child = fixtureChild([
        'age' => 7,
        'age_recorded_at' => '2020-01-01',
        'nationality' => 'Saudi',
        'neighborhood' => 'Old District',
    ]);
    $actor = d8CoAdmin();
    $token = d8Token($actor);

    $this->withToken($token)
        ->patchJson(d8UpdateUrl($child->id), ['age' => 9, 'nationality' => 'Kuwaiti'])
        ->assertOk();

    $log = AuditLog::query()
        ->where('entity_name', 'children')
        ->where('record_id', $child->id)
        ->sole();

    expect($log->action)->toBe('updated')
        ->and($log->user_id)->toBe($actor->id)
        ->and($log->actor_role)->toBe(Role::CO_ADMIN)
        ->and($log->old_values)->toEqual([
            'age' => 7,
            'age_recorded_at' => '2020-01-01',
            'nationality' => 'Saudi',
        ])
        ->and($log->new_values)->toEqual([
            'age' => 9,
            'age_recorded_at' => today()->toDateString(),
            'nationality' => 'Kuwaiti',
        ]);
});

it('does not write an audit row when nothing changes', function () {
    $child = fixtureChild([
        'age_recorded_at' => today()->toDateString(),
    ]);
    $token = d8Token(d8CoAdmin());

    $this->withToken($token)
        ->patchJson(d8UpdateUrl($child->id), [
            'age' => $child->age,
            'nationality' => $child->nationality,
            'neighborhood' => $child->neighborhood,
        ])
        ->assertOk();

    expect(AuditLog::query()->count())->toBe(0);
});

it('rejects an empty update body', function () {
    $child = fixtureChild();
    $token = d8Token(d8CoAdmin());

    $this->withToken($token)
        ->patchJson(d8UpdateUrl($child->id), [])
        ->assertStatus(422)
        ->assertJsonPath('success', false)
        ->assertJsonPath('error.code', 'VALIDATION_ERROR');

    expect(AuditLog::query()->count())->toBe(0);
});

it('validates the approved fields with the registration rules', function (string $field, mixed $value) {
    $child = fixtureChild();
    $token = d8Token(d8CoAdmin());

    $this->withToken($token)
        ->patchJson(d8UpdateUrl($child->id), [$field => $value])
        ->assertStatus(422)
        ->assertJsonPath('error.code', 'VALIDATION_ERROR')
        ->assertJsonValidationErrors($field, 'error.details');
})->with([
    'age too high' => ['age', 121],
    'age negative' => ['age', -1],
    'age not integer' => ['age', 'seven'],
    'nationality too long' => ['nationality', str_repeat('a', 61)],
    'neighborhood too long' => ['neighborhood', str_repeat('a', 121)],
    'nationality empty' => ['nationality', ''],
    'neighborhood empty' => ['neighborhood', ''],
]);
