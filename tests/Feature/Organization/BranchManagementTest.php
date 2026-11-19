<?php

use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

function d21Token(User $user): string
{
    return $user->createToken('d21-token')->plainTextToken;
}

function d21Grant(User $user, string $permissionName): void
{
    $permission = Permission::firstOrCreate(
        ['name' => $permissionName],
        ['module' => 'branches'],
    );

    DB::table('role_permissions')->insertOrIgnore([
        'role_id' => $user->role_id,
        'permission_id' => $permission->id,
    ]);
}

function d21SuperAdmin(): User
{
    return fixtureUser(fixtureRole(Role::SUPER_ADMIN, 100), [
        'name' => 'D2.1 Super Admin',
        'email' => 'd21.super@example.test',
        'mobile' => '+966500000211',
    ]);
}

function d21CoAdmin(bool $withPermissions = true): User
{
    $role = fixtureRole(Role::CO_ADMIN, 80);
    $user = fixtureUser($role, [
        'name' => 'D2.1 Co Admin',
        'email' => 'd21.coadmin'.($withPermissions ? '.granted' : '.plain').'@example.test',
        'mobile' => $withPermissions ? '+966500000212' : '+966500000213',
    ]);

    if ($withPermissions) {
        d21Grant($user, 'branches.view');
        d21Grant($user, 'branches.manage');
    }

    return $user;
}

it('lets an authorized user create, list, show, update, and soft delete a branch', function () {
    $actor = d21SuperAdmin();
    $token = d21Token($actor);

    $created = $this->withToken($token)
        ->postJson('/api/v1/branches', ['name' => 'North Branch'])
        ->assertCreated()
        ->assertJsonPath('success', true)
        ->assertJsonPath('message', 'Branch created successfully')
        ->assertJsonPath('data.name', 'North Branch')
        ->assertJsonPath('data.is_active', true)
        ->assertJsonPath('meta', null);

    $branchId = $created->json('data.id');

    $this->withToken($token)
        ->getJson('/api/v1/branches')
        ->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonPath('message', 'Branches retrieved successfully')
        ->assertJsonPath('data.0.id', $branchId)
        ->assertJsonPath('data.0.name', 'North Branch');

    $this->withToken($token)
        ->getJson("/api/v1/branches/{$branchId}")
        ->assertOk()
        ->assertJsonPath('data.id', $branchId)
        ->assertJsonPath('data.name', 'North Branch');

    $this->withToken($token)
        ->patchJson("/api/v1/branches/{$branchId}", [
            'name' => 'North Branch Renamed',
            'is_active' => false,
        ])
        ->assertOk()
        ->assertJsonPath('message', 'Branch updated successfully')
        ->assertJsonPath('data.name', 'North Branch Renamed')
        ->assertJsonPath('data.is_active', false);

    $this->withToken($token)
        ->deleteJson("/api/v1/branches/{$branchId}")
        ->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonPath('message', 'Branch deleted successfully')
        ->assertJsonPath('data', []);

    $this->assertSoftDeleted('branches', ['id' => $branchId]);
});

it('lets a co admin manage branches when the permissions are granted', function () {
    $actor = d21CoAdmin();

    $this->withToken(d21Token($actor))
        ->postJson('/api/v1/branches', ['name' => 'Co Admin Branch'])
        ->assertCreated()
        ->assertJsonPath('data.name', 'Co Admin Branch');
});

it('rejects an actor without the branch permissions', function () {
    $actor = d21CoAdmin(withPermissions: false);
    $branch = Branch::factory()->create();
    $token = d21Token($actor);

    $this->withToken($token)
        ->getJson('/api/v1/branches')
        ->assertForbidden()
        ->assertJsonPath('error.code', 'FORBIDDEN');

    $this->withToken($token)
        ->postJson('/api/v1/branches', ['name' => 'Forbidden Branch'])
        ->assertForbidden();

    $this->withToken($token)
        ->getJson("/api/v1/branches/{$branch->id}")
        ->assertForbidden();

    $this->withToken($token)
        ->patchJson("/api/v1/branches/{$branch->id}", ['name' => 'Hijacked'])
        ->assertForbidden();

    $this->withToken($token)
        ->deleteJson("/api/v1/branches/{$branch->id}")
        ->assertForbidden();

    expect(Branch::query()->where('name', 'Forbidden Branch')->exists())->toBeFalse()
        ->and($branch->fresh())->not->toBeNull()
        ->and(DB::table('audit_logs')->count())->toBe(0);
});

it('rejects unauthenticated requests with the standard envelope', function () {
    $branch = Branch::factory()->create();

    foreach ([
        fn () => $this->getJson('/api/v1/branches'),
        fn () => $this->postJson('/api/v1/branches', ['name' => 'Anonymous']),
        fn () => $this->getJson("/api/v1/branches/{$branch->id}"),
        fn () => $this->patchJson("/api/v1/branches/{$branch->id}", ['name' => 'Anonymous']),
        fn () => $this->deleteJson("/api/v1/branches/{$branch->id}"),
    ] as $request) {
        $request()
            ->assertUnauthorized()
            ->assertExactJson([
                'success' => false,
                'message' => 'Authentication required.',
                'error' => [
                    'code' => 'UNAUTHENTICATED',
                    'details' => [],
                ],
            ]);
    }
});

it('rejects a duplicate active branch name', function () {
    $actor = d21SuperAdmin();

    Branch::factory()->create(['name' => 'Duplicate Branch']);

    $this->withToken(d21Token($actor))
        ->postJson('/api/v1/branches', ['name' => 'Duplicate Branch'])
        ->assertUnprocessable()
        ->assertJsonPath('error.code', 'VALIDATION_ERROR')
        ->assertJsonStructure(['error' => ['details' => ['name']]]);

    expect(Branch::query()->where('name', 'Duplicate Branch')->count())->toBe(1)
        ->and(DB::table('audit_logs')->count())->toBe(0);
});

it('rejects renaming a branch to another active branch name', function () {
    $actor = d21SuperAdmin();

    Branch::factory()->create(['name' => 'Taken Branch']);
    $target = Branch::factory()->create(['name' => 'Target Branch']);

    $this->withToken(d21Token($actor))
        ->patchJson("/api/v1/branches/{$target->id}", ['name' => 'Taken Branch'])
        ->assertUnprocessable()
        ->assertJsonStructure(['error' => ['details' => ['name']]]);

    expect($target->fresh()->name)->toBe('Target Branch');
});

it('allows reusing a soft-deleted branch name while keeping the deleted row', function () {
    $actor = d21SuperAdmin();
    $token = d21Token($actor);

    $deleted = Branch::factory()->create(['name' => 'Reusable Branch']);

    $this->withToken($token)
        ->deleteJson("/api/v1/branches/{$deleted->id}")
        ->assertOk();

    $this->withToken($token)
        ->postJson('/api/v1/branches', ['name' => 'Reusable Branch'])
        ->assertCreated()
        ->assertJsonPath('data.name', 'Reusable Branch');

    expect(Branch::withTrashed()->where('name', 'Reusable Branch')->count())->toBe(2)
        ->and(Branch::query()->where('name', 'Reusable Branch')->count())->toBe(1)
        ->and(Branch::withTrashed()->findOrFail($deleted->id)->trashed())->toBeTrue();
});

it('hides soft-deleted branches from listing and detail lookup', function () {
    $actor = d21SuperAdmin();
    $visible = Branch::factory()->create(['name' => 'Visible Branch']);
    $deleted = Branch::factory()->create(['name' => 'Hidden Branch']);
    $deleted->delete();

    $response = $this->withToken(d21Token($actor))
        ->getJson('/api/v1/branches')
        ->assertOk();

    $ids = collect($response->json('data'))->pluck('id');

    expect($ids)->toContain($visible->id)
        ->and($ids)->not->toContain($deleted->id);

    $this->withToken(d21Token($actor))
        ->getJson("/api/v1/branches/{$deleted->id}")
        ->assertNotFound()
        ->assertJsonPath('error.code', 'NOT_FOUND');
});

it('audits branch create, update, and soft delete with old and new values', function () {
    $actor = d21SuperAdmin();
    $token = d21Token($actor);

    $created = $this->withToken($token)
        ->postJson('/api/v1/branches', ['name' => 'Audited Branch'])
        ->assertCreated();

    $branchId = $created->json('data.id');

    $createLog = AuditLog::query()->where('record_id', $branchId)->where('action', 'created')->firstOrFail();

    expect($createLog->user_id)->toBe($actor->id)
        ->and($createLog->actor_role)->toBe(Role::SUPER_ADMIN)
        ->and($createLog->entity_name)->toBe('branches')
        ->and($createLog->old_values)->toBeNull()
        ->and($createLog->new_values)->toEqual([
            'name' => 'Audited Branch',
            'is_active' => true,
        ]);

    $this->withToken($token)
        ->patchJson("/api/v1/branches/{$branchId}", [
            'name' => 'Audited Branch Updated',
            'is_active' => false,
        ])
        ->assertOk();

    $updateLog = AuditLog::query()->where('record_id', $branchId)->where('action', 'updated')->firstOrFail();

    expect($updateLog->old_values)->toEqual([
        'name' => 'Audited Branch',
        'is_active' => true,
    ])->and($updateLog->new_values)->toEqual([
        'name' => 'Audited Branch Updated',
        'is_active' => false,
    ]);

    $this->withToken($token)
        ->deleteJson("/api/v1/branches/{$branchId}")
        ->assertOk();

    $deleteLog = AuditLog::query()->where('record_id', $branchId)->where('action', 'deleted')->firstOrFail();

    expect($deleteLog->old_values)->toEqual([
        'name' => 'Audited Branch Updated',
        'is_active' => false,
    ])->and($deleteLog->new_values)->toHaveKey('deleted_at')
        ->and($deleteLog->new_values['deleted_at'])->not->toBeNull();
});

it('does not write an audit row when an update changes nothing', function () {
    $actor = d21SuperAdmin();
    $branch = Branch::factory()->create(['name' => 'Stable Branch', 'is_active' => true]);

    $this->withToken(d21Token($actor))
        ->patchJson("/api/v1/branches/{$branch->id}", [
            'name' => 'Stable Branch',
            'is_active' => true,
        ])
        ->assertOk();

    expect(DB::table('audit_logs')->count())->toBe(0);
});

it('validates branch input', function (array $payload, string $field) {
    $actor = d21SuperAdmin();

    $this->withToken(d21Token($actor))
        ->postJson('/api/v1/branches', $payload)
        ->assertUnprocessable()
        ->assertJsonPath('error.code', 'VALIDATION_ERROR')
        ->assertJsonStructure(['error' => ['details' => [$field]]]);

    expect(Branch::query()->count())->toBe(0)
        ->and(DB::table('audit_logs')->count())->toBe(0);
})->with([
    'missing name' => [[], 'name'],
    'empty name' => [['name' => ''], 'name'],
    'name too long' => [['name' => str_repeat('A', 121)], 'name'],
    'invalid active flag' => [['name' => 'Invalid Flag', 'is_active' => 'not-a-boolean'], 'is_active'],
]);
