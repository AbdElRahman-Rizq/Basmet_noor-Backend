<?php

use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\CaseFile;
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

beforeEach(function () {
    $this->seed(RoleSeeder::class);
    $this->seed(PermissionSeeder::class);
    $this->seed(RolePermissionSeeder::class);
});

function d312Token(User $user): string
{
    return $user->createToken('d312-token')->plainTextToken;
}

function d312CoAdmin(string $suffix = 'default'): User
{
    return fixtureUser(fixtureRole(Role::CO_ADMIN, 80), [
        'name' => 'D3.12 Co Admin',
        'email' => "d312.{$suffix}@example.test",
        'mobile' => '+9665000033'.str_pad((string) (abs(crc32($suffix)) % 100), 2, '0', STR_PAD_LEFT),
    ]);
}

function d312SuperAdmin(): User
{
    return fixtureUser(fixtureRole(Role::SUPER_ADMIN, 100), [
        'name' => 'D3.12 Super Admin',
        'email' => 'd312.super@example.test',
        'mobile' => '+966500003399',
    ]);
}

it('creates an unassigned case for a co admin and audits it once', function () {
    $actor = d312CoAdmin();
    $token = d312Token($actor);
    $child = fixtureChild();
    $branch = Branch::factory()->create();

    $this->withToken($token)
        ->postJson('/api/v1/cases', [
            'child_id' => $child->id,
            'branch_id' => $branch->id,
        ])
        ->assertCreated()
        ->assertJsonPath('success', true)
        ->assertJsonPath('message', 'Case created successfully')
        ->assertJsonPath('data.child_id', $child->id)
        ->assertJsonPath('data.branch_id', $branch->id)
        ->assertJsonPath('data.specialist_id', null)
        ->assertJsonPath('data.assigned_at', null)
        ->assertJsonPath('data.assigned_by_user_id', null)
        ->assertJsonPath('data.status', null)
        ->assertJsonPath('meta', null);

    $case = CaseFile::query()->sole();

    expect($case->specialist_id)->toBeNull()
        ->and($case->assigned_at)->toBeNull()
        ->and($case->assigned_by_user_id)->toBeNull()
        ->and($case->status)->toBeNull();

    $log = AuditLog::query()->sole();

    expect($log->action)->toBe('created')
        ->and($log->entity_name)->toBe('cases')
        ->and($log->record_id)->toBe($case->id)
        ->and($log->user_id)->toBe($actor->id)
        ->and($log->new_values)->toEqual([
            'child_id' => $child->id,
            'branch_id' => $branch->id,
            'specialist_id' => null,
            'assigned_at' => null,
            'assigned_by_user_id' => null,
            'status' => null,
        ]);
});

it('lets a super admin create an unassigned case through the bypass', function () {
    $child = fixtureChild();
    $branch = Branch::factory()->create();

    $this->withToken(d312Token(d312SuperAdmin()))
        ->postJson('/api/v1/cases', [
            'child_id' => $child->id,
            'branch_id' => $branch->id,
        ])
        ->assertCreated()
        ->assertJsonPath('data.specialist_id', null);
});

it('forbids roles without cases.create', function (string $roleName, int $level) {
    $actor = fixtureUser(fixtureRole($roleName, $level), [
        'name' => 'D3.12 '.$roleName,
        'email' => 'd312.'.strtolower($roleName).'@example.test',
        'mobile' => '+9665000034'.str_pad((string) $level, 2, '0', STR_PAD_LEFT),
    ]);
    $child = fixtureChild();
    $branch = Branch::factory()->create();

    $this->withToken(d312Token($actor))
        ->postJson('/api/v1/cases', [
            'child_id' => $child->id,
            'branch_id' => $branch->id,
        ])
        ->assertForbidden()
        ->assertJsonPath('error.code', 'FORBIDDEN');

    expect(CaseFile::query()->count())->toBe(0)
        ->and(AuditLog::query()->count())->toBe(0);
})->with([
    'SPECIALIST' => [Role::SPECIALIST, 40],
    'PARENT' => ['PARENT', 20],
    'RECEPTION' => ['RECEPTION', 10],
]);

it('lets an explicit deny override the seeded co admin permission', function () {
    $actor = d312CoAdmin('denied');
    $token = d312Token($actor);
    $child = fixtureChild();
    $branch = Branch::factory()->create();

    $permission = Permission::query()->where('name', 'cases.create')->sole();

    DB::table('user_permissions')->insert([
        'user_id' => $actor->id,
        'permission_id' => $permission->id,
        'is_granted' => false,
        'granted_by_user_id' => null,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $this->withToken($token)
        ->postJson('/api/v1/cases', [
            'child_id' => $child->id,
            'branch_id' => $branch->id,
        ])
        ->assertForbidden()
        ->assertJsonPath('error.code', 'FORBIDDEN');

    expect(CaseFile::query()->count())->toBe(0);
});

it('rejects unauthenticated and inactive actors', function () {
    $child = fixtureChild();
    $branch = Branch::factory()->create();
    $payload = ['child_id' => $child->id, 'branch_id' => $branch->id];

    $this->postJson('/api/v1/cases', $payload)
        ->assertUnauthorized()
        ->assertJsonPath('error.code', 'UNAUTHENTICATED');

    $inactive = d312CoAdmin('inactive');
    $inactive->forceFill(['is_active' => false])->save();

    $this->withToken(d312Token($inactive))
        ->postJson('/api/v1/cases', $payload)
        ->assertUnauthorized()
        ->assertJsonPath('error.code', 'UNAUTHENTICATED');

    expect(CaseFile::query()->count())->toBe(0)
        ->and(AuditLog::query()->count())->toBe(0);
});

it('rejects missing, unknown, and soft-deleted child or branch references', function () {
    $token = d312Token(d312CoAdmin('invalid'));
    $child = fixtureChild();
    $branch = Branch::factory()->create();
    $base = ['child_id' => $child->id, 'branch_id' => $branch->id];

    $deletedChild = fixtureChild();
    $deletedChild->delete();

    $deletedBranch = Branch::factory()->create();
    $deletedBranch->delete();

    $payloads = [
        'missing child_id' => [Arr::except($base, ['child_id']), 'child_id'],
        'missing branch_id' => [Arr::except($base, ['branch_id']), 'branch_id'],
        'unknown child_id' => [['child_id' => (string) Str::uuid()] + $base, 'child_id'],
        'unknown branch_id' => [['branch_id' => (string) Str::uuid()] + $base, 'branch_id'],
        'soft-deleted child_id' => [['child_id' => $deletedChild->id, 'branch_id' => $branch->id], 'child_id'],
        'soft-deleted branch_id' => [['child_id' => $child->id, 'branch_id' => $deletedBranch->id], 'branch_id'],
    ];

    foreach ($payloads as [$payload, $field]) {
        $this->withToken($token)
            ->postJson('/api/v1/cases', $payload)
            ->assertUnprocessable()
            ->assertJsonPath('error.code', 'VALIDATION_ERROR')
            ->assertJsonStructure(['error' => ['details' => [$field]]]);
    }

    expect(CaseFile::query()->count())->toBe(0)
        ->and(AuditLog::query()->count())->toBe(0);
});

it('rejects client supplied assignment and status fields', function (string $field, mixed $value) {
    $token = d312Token(d312CoAdmin('prohibited'));
    $child = fixtureChild();
    $branch = Branch::factory()->create();

    $this->withToken($token)
        ->postJson('/api/v1/cases', [
            'child_id' => $child->id,
            'branch_id' => $branch->id,
            $field => $value,
        ])
        ->assertUnprocessable()
        ->assertJsonPath('error.code', 'VALIDATION_ERROR')
        ->assertJsonStructure(['error' => ['details' => [$field]]]);

    expect(CaseFile::query()->count())->toBe(0)
        ->and(AuditLog::query()->count())->toBe(0);
})->with([
    'id' => ['id', '0198c6a0-0000-7000-8000-000000000001'],
    'specialist_id' => ['specialist_id', '0198c6a0-0000-7000-8000-000000000002'],
    'status' => ['status', 'open'],
    'assigned_at' => ['assigned_at', '2026-11-26T10:00:00+00:00'],
    'assigned_by_user_id' => ['assigned_by_user_id', '0198c6a0-0000-7000-8000-000000000003'],
]);

it('allows two cases for the same child', function () {
    $token = d312Token(d312CoAdmin('multiple'));
    $child = fixtureChild();
    $branch = Branch::factory()->create();
    $payload = ['child_id' => $child->id, 'branch_id' => $branch->id];

    $this->withToken($token)->postJson('/api/v1/cases', $payload)->assertCreated();
    $this->withToken($token)->postJson('/api/v1/cases', $payload)->assertCreated();

    expect(CaseFile::query()->where('child_id', $child->id)->count())->toBe(2)
        ->and(AuditLog::query()->where('entity_name', 'cases')->count())->toBe(2);
});
