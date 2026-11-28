<?php

use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(RoleSeeder::class);
    $this->seed(PermissionSeeder::class);
    $this->seed(RolePermissionSeeder::class);
});

function d32Token(User $user): string
{
    return $user->createToken('d32-token')->plainTextToken;
}

function d32CoAdmin(string $suffix = 'default'): User
{
    return fixtureUser(fixtureRole(Role::CO_ADMIN, 80), [
        'name' => 'D3.12 Co Admin',
        'email' => "d32.{$suffix}@example.test",
        'mobile' => '+9665000061'.str_pad((string) (abs(crc32($suffix)) % 100), 2, '0', STR_PAD_LEFT),
    ]);
}

function d32SuperAdmin(): User
{
    return fixtureUser(fixtureRole(Role::SUPER_ADMIN, 100), [
        'name' => 'D3.12 Super Admin',
        'email' => 'd32.super@example.test',
        'mobile' => '+966500006199',
    ]);
}

it('updates only the branch and writes one case.updated audit row', function () {
    $actor = d32CoAdmin();
    $case = fixtureCase();
    $oldBranchId = $case->branch_id;
    $newBranch = Branch::factory()->create();

    $this->withToken(d32Token($actor))
        ->patchJson('/api/v1/cases/'.$case->id, ['branch_id' => $newBranch->id])
        ->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonPath('message', 'Case updated successfully')
        ->assertJsonPath('data.id', $case->id)
        ->assertJsonPath('data.branch_id', $newBranch->id)
        ->assertJsonPath('data.child_id', $case->child_id)
        ->assertJsonPath('data.specialist_id', null);

    expect($case->fresh()->branch_id)->toBe($newBranch->id);

    $log = AuditLog::query()->where('record_id', $case->id)->sole();

    expect($log->action)->toBe('case.updated')
        ->and($log->entity_name)->toBe('cases')
        ->and($log->user_id)->toBe($actor->id)
        ->and($log->actor_role)->toBe(Role::CO_ADMIN)
        ->and($log->old_values)->toEqual(['branch_id' => $oldBranchId])
        ->and($log->new_values)->toEqual(['branch_id' => $newBranch->id]);
});

it('lets a super admin update a case branch through the bypass', function () {
    $case = fixtureCase();
    $newBranch = Branch::factory()->create();

    $this->withToken(d32Token(d32SuperAdmin()))
        ->patchJson('/api/v1/cases/'.$case->id, ['branch_id' => $newBranch->id])
        ->assertOk()
        ->assertJsonPath('data.branch_id', $newBranch->id);
});

it('returns 200 without an audit row when the update changes nothing', function () {
    $actor = d32CoAdmin('stable');
    $case = fixtureCase();
    $updatedAt = $case->updated_at->toIso8601String();

    $this->withToken(d32Token($actor))
        ->patchJson('/api/v1/cases/'.$case->id, ['branch_id' => $case->branch_id])
        ->assertOk()
        ->assertJsonPath('data.branch_id', $case->branch_id);

    expect($case->fresh()->updated_at->toIso8601String())->toBe($updatedAt)
        ->and(DB::table('audit_logs')->count())->toBe(0);
});

it('accepts an empty patch as a no-op', function () {
    $actor = d32CoAdmin('empty');
    $case = fixtureCase();

    $this->withToken(d32Token($actor))
        ->patchJson('/api/v1/cases/'.$case->id, [])
        ->assertOk()
        ->assertJsonPath('data.id', $case->id);

    expect(DB::table('audit_logs')->count())->toBe(0);
});

it('lets an explicit deny override the seeded cases.update permission', function () {
    $actor = d32CoAdmin('denied');
    $case = fixtureCase();
    $newBranch = Branch::factory()->create();

    $permission = Permission::query()->where('name', 'cases.update')->sole();

    DB::table('user_permissions')->insert([
        'user_id' => $actor->id,
        'permission_id' => $permission->id,
        'is_granted' => false,
        'granted_by_user_id' => null,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $this->withToken(d32Token($actor))
        ->patchJson('/api/v1/cases/'.$case->id, ['branch_id' => $newBranch->id])
        ->assertForbidden()
        ->assertJsonPath('error.code', 'FORBIDDEN');

    expect($case->fresh()->branch_id)->not->toBe($newBranch->id)
        ->and(DB::table('audit_logs')->count())->toBe(0);
});

it('forbids roles without cases.update from updating a case', function (string $roleName, int $level) {
    $actor = fixtureUser(fixtureRole($roleName, $level), [
        'name' => 'D3.12 '.$roleName,
        'email' => 'd32.role.'.strtolower($roleName).'@example.test',
        'mobile' => '+9665000062'.str_pad((string) $level, 2, '0', STR_PAD_LEFT),
    ]);
    $case = fixtureCase();
    $newBranch = Branch::factory()->create();

    $this->withToken(d32Token($actor))
        ->patchJson('/api/v1/cases/'.$case->id, ['branch_id' => $newBranch->id])
        ->assertForbidden()
        ->assertJsonPath('error.code', 'FORBIDDEN');

    expect($case->fresh()->branch_id)->not->toBe($newBranch->id)
        ->and(DB::table('audit_logs')->count())->toBe(0);
})->with([
    'SPECIALIST' => [Role::SPECIALIST, 40],
    'PARENT' => ['PARENT', 20],
    'RECEPTION' => ['RECEPTION', 10],
]);

it('rejects unauthenticated and inactive actors', function () {
    $case = fixtureCase();
    $newBranch = Branch::factory()->create();

    $this->patchJson('/api/v1/cases/'.$case->id, ['branch_id' => $newBranch->id])
        ->assertUnauthorized()
        ->assertJsonPath('error.code', 'UNAUTHENTICATED');

    $inactive = d32CoAdmin('inactive');
    $token = d32Token($inactive);
    $inactive->forceFill(['is_active' => false])->save();

    $this->withToken($token)
        ->patchJson('/api/v1/cases/'.$case->id, ['branch_id' => $newBranch->id])
        ->assertUnauthorized()
        ->assertJsonPath('error.code', 'UNAUTHENTICATED');
});

it('returns 404 for unknown and soft-deleted cases', function () {
    $token = d32Token(d32CoAdmin('not-found'));
    $newBranch = Branch::factory()->create();

    $this->withToken($token)
        ->patchJson('/api/v1/cases/'.Str::uuid(), ['branch_id' => $newBranch->id])
        ->assertNotFound()
        ->assertJsonPath('error.code', 'NOT_FOUND');

    $deleted = fixtureCase();
    $deleted->delete();

    $this->withToken($token)
        ->patchJson('/api/v1/cases/'.$deleted->id, ['branch_id' => $newBranch->id])
        ->assertNotFound()
        ->assertJsonPath('error.code', 'NOT_FOUND');
});

it('rejects invalid and server-controlled fields without changing the case', function (array $payload, string $field) {
    $actor = d32CoAdmin('invalid');
    $case = fixtureCase();
    $original = $case->only(['child_id', 'branch_id', 'specialist_id', 'status']);

    $response = $this->withToken(d32Token($actor))
        ->patchJson('/api/v1/cases/'.$case->id, $payload)
        ->assertUnprocessable()
        ->assertJsonPath('error.code', 'VALIDATION_ERROR')
        ->assertJsonStructure(['error' => ['details' => [$field]]]);

    expect($case->fresh()->only(['child_id', 'branch_id', 'specialist_id', 'status']))->toEqual($original)
        ->and(DB::table('audit_logs')->count())->toBe(0)
        ->and($response->json('success'))->toBeFalse();
})->with([
    'empty branch_id' => [['branch_id' => ''], 'branch_id'],
    'non-uuid branch_id' => [['branch_id' => 'not-a-uuid'], 'branch_id'],
    'unknown branch_id' => [['branch_id' => '00000000-0000-4000-8000-000000000000'], 'branch_id'],
    'child_id' => [['child_id' => '00000000-0000-4000-8000-000000000001'], 'child_id'],
    'specialist_id' => [['specialist_id' => '00000000-0000-4000-8000-000000000002'], 'specialist_id'],
    'status' => [['status' => 'active'], 'status'],
    'assigned_at' => [['assigned_at' => '2026-01-01T00:00:00+00:00'], 'assigned_at'],
    'assigned_by_user_id' => [['assigned_by_user_id' => '00000000-0000-4000-8000-000000000003'], 'assigned_by_user_id'],
]);

it('rejects a soft-deleted branch', function () {
    $actor = d32CoAdmin('deleted-branch');
    $case = fixtureCase();
    $deletedBranch = Branch::factory()->create();
    $deletedBranch->delete();

    $this->withToken(d32Token($actor))
        ->patchJson('/api/v1/cases/'.$case->id, ['branch_id' => $deletedBranch->id])
        ->assertUnprocessable()
        ->assertJsonPath('error.code', 'VALIDATION_ERROR')
        ->assertJsonStructure(['error' => ['details' => ['branch_id']]]);

    expect($case->fresh()->branch_id)->not->toBe($deletedBranch->id)
        ->and(DB::table('audit_logs')->count())->toBe(0);
});
