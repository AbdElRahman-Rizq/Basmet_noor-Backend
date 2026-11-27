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
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(RoleSeeder::class);
    $this->seed(PermissionSeeder::class);
    $this->seed(RolePermissionSeeder::class);
});

function d213Token(User $user): string
{
    return $user->createToken('d213-token')->plainTextToken;
}

function d213CoAdmin(string $suffix = 'default'): User
{
    return fixtureUser(fixtureRole(Role::CO_ADMIN, 80), [
        'name' => 'D2.10 Co Admin',
        'email' => "d213.{$suffix}@example.test",
        'mobile' => '+9665000042'.str_pad((string) (abs(crc32($suffix)) % 100), 2, '0', STR_PAD_LEFT),
    ]);
}

function d213SuperAdmin(): User
{
    return fixtureUser(fixtureRole(Role::SUPER_ADMIN, 100), [
        'name' => 'D2.10 Super Admin',
        'email' => 'd213.super@example.test',
        'mobile' => '+966500004299',
    ]);
}

function d213AssignUrl(CaseFile $case): string
{
    return '/api/v1/cases/'.$case->id.'/assign-specialist';
}

it('assigns a specialist for a co admin and audits one case.assigned row', function () {
    $actor = d213CoAdmin();
    $case = fixtureCase();
    $specialist = fixtureSpecialist();

    $this->withToken(d213Token($actor))
        ->postJson(d213AssignUrl($case), ['specialist_id' => $specialist->id])
        ->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonPath('message', 'Specialist assigned successfully')
        ->assertJsonPath('data.id', $case->id)
        ->assertJsonPath('data.specialist_id', $specialist->id)
        ->assertJsonPath('data.assigned_by_user_id', $actor->id)
        ->assertJsonPath('meta', null)
        ->assertJsonPath('data.assigned_at', fn ($value) => is_string($value) && $value !== '');

    $case->refresh();

    expect($case->specialist_id)->toBe($specialist->id)
        ->and($case->assigned_by_user_id)->toBe($actor->id)
        ->and($case->assigned_at)->not->toBeNull()
        ->and($case->status)->toBeNull();

    $logs = AuditLog::query()->get();

    expect($logs)->toHaveCount(1);

    $log = $logs->first();

    expect($log->action)->toBe('case.assigned')
        ->and($log->entity_name)->toBe('cases')
        ->and($log->record_id)->toBe($case->id)
        ->and($log->user_id)->toBe($actor->id)
        ->and($log->actor_role)->toBe(Role::CO_ADMIN)
        ->and($log->old_values)->toEqual([
            'specialist_id' => null,
            'assigned_at' => null,
            'assigned_by_user_id' => null,
        ])
        ->and($log->new_values)->toEqual([
            'specialist_id' => $specialist->id,
            'assigned_at' => $case->assigned_at->toIso8601String(),
            'assigned_by_user_id' => $actor->id,
        ])
        ->and(array_keys($log->new_values))->toEqualCanonicalizing([
            'specialist_id',
            'assigned_at',
            'assigned_by_user_id',
        ]);
});

it('lets a super admin assign through the bypass', function () {
    $case = fixtureCase();
    $specialist = fixtureSpecialist();

    $this->withToken(d213Token(d213SuperAdmin()))
        ->postJson(d213AssignUrl($case), ['specialist_id' => $specialist->id])
        ->assertOk()
        ->assertJsonPath('data.specialist_id', $specialist->id);
});

it('forbids roles without cases.assign_specialist', function (string $roleName, int $level) {
    $actor = fixtureUser(fixtureRole($roleName, $level), [
        'name' => 'D2.10 '.$roleName,
        'email' => 'd213.'.strtolower($roleName).'@example.test',
        'mobile' => '+9665000043'.str_pad((string) $level, 2, '0', STR_PAD_LEFT),
    ]);
    $case = fixtureCase();
    $specialist = fixtureSpecialist();

    $this->withToken(d213Token($actor))
        ->postJson(d213AssignUrl($case), ['specialist_id' => $specialist->id])
        ->assertForbidden()
        ->assertJsonPath('error.code', 'FORBIDDEN');

    expect($case->fresh()->specialist_id)->toBeNull()
        ->and(AuditLog::query()->count())->toBe(0);
})->with([
    'SPECIALIST' => [Role::SPECIALIST, 40],
    'PARENT' => ['PARENT', 20],
    'RECEPTION' => ['RECEPTION', 10],
]);

it('lets an explicit deny override the seeded co admin permission', function () {
    $actor = d213CoAdmin('denied');
    $case = fixtureCase();
    $specialist = fixtureSpecialist();

    $permission = Permission::query()->where('name', 'cases.assign_specialist')->sole();

    DB::table('user_permissions')->insert([
        'user_id' => $actor->id,
        'permission_id' => $permission->id,
        'is_granted' => false,
        'granted_by_user_id' => null,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $this->withToken(d213Token($actor))
        ->postJson(d213AssignUrl($case), ['specialist_id' => $specialist->id])
        ->assertForbidden()
        ->assertJsonPath('error.code', 'FORBIDDEN');

    expect($case->fresh()->specialist_id)->toBeNull()
        ->and(AuditLog::query()->count())->toBe(0);
});

it('rejects unauthenticated and inactive actors', function () {
    $case = fixtureCase();
    $specialist = fixtureSpecialist();
    $payload = ['specialist_id' => $specialist->id];

    $this->postJson(d213AssignUrl($case), $payload)
        ->assertUnauthorized()
        ->assertJsonPath('error.code', 'UNAUTHENTICATED');

    $inactive = d213CoAdmin('inactive');
    $token = d213Token($inactive);
    $inactive->forceFill(['is_active' => false])->save();

    $this->withToken($token)
        ->postJson(d213AssignUrl($case), $payload)
        ->assertUnauthorized()
        ->assertJsonPath('error.code', 'UNAUTHENTICATED');

    expect($case->fresh()->specialist_id)->toBeNull()
        ->and(AuditLog::query()->count())->toBe(0);
});

it('returns 404 for unknown and soft-deleted cases', function () {
    $token = d213Token(d213CoAdmin('notfound'));
    $specialist = fixtureSpecialist();

    $this->withToken($token)
        ->postJson('/api/v1/cases/'.Str::uuid().'/assign-specialist', ['specialist_id' => $specialist->id])
        ->assertNotFound()
        ->assertJsonPath('error.code', 'NOT_FOUND');

    $deleted = fixtureCase();
    $deleted->delete();

    $this->withToken($token)
        ->postJson(d213AssignUrl($deleted), ['specialist_id' => $specialist->id])
        ->assertNotFound()
        ->assertJsonPath('error.code', 'NOT_FOUND');

    expect(AuditLog::query()->count())->toBe(0);
});

it('rejects ineligible specialist targets', function (string $scenario) {
    $actor = d213CoAdmin('ineligible-'.$scenario);
    $case = fixtureCase();

    $target = match ($scenario) {
        'unknown' => (string) Str::uuid(),
        'soft-deleted' => tap(fixtureSpecialist(), fn ($specialist) => $specialist->delete())->id,
        'non-specialist-role' => fixtureSpecialist(
            fixtureUser(fixtureRole(Role::CO_ADMIN, 80)),
        )->id,
        'inactive-user' => (function (): string {
            $user = fixtureUser(fixtureRole(Role::SPECIALIST, 40));
            $user->forceFill(['is_active' => false])->save();

            return fixtureSpecialist($user)->id;
        })(),
    };

    $response = $this->withToken(d213Token($actor))
        ->postJson(d213AssignUrl($case), ['specialist_id' => $target])
        ->assertUnprocessable();

    if (in_array($scenario, ['unknown', 'soft-deleted'], true)) {
        $response->assertJsonPath('error.code', 'VALIDATION_ERROR')
            ->assertJsonStructure(['error' => ['details' => ['specialist_id']]]);
    } else {
        $response->assertJsonPath('error.code', 'SPECIALIST_NOT_ELIGIBLE');
    }

    expect($case->fresh()->specialist_id)->toBeNull()
        ->and(AuditLog::query()->count())->toBe(0);
})->with(['unknown', 'soft-deleted', 'non-specialist-role', 'inactive-user']);

it('rejects assignment when the case already has a specialist without changing anything', function () {
    $actor = d213CoAdmin('already');
    $current = fixtureSpecialist();
    $target = fixtureSpecialist();

    $case = CaseFile::factory()->assignedTo($current, $actor)->create([
        'child_id' => fixtureChild()->id,
        'branch_id' => Branch::factory()->create()->id,
    ]);

    $before = $case->fresh();
    $beforeSnapshot = [$before->specialist_id, $before->assigned_at?->toIso8601String(), $before->assigned_by_user_id];

    $this->withToken(d213Token($actor))
        ->postJson(d213AssignUrl($case), ['specialist_id' => $target->id])
        ->assertUnprocessable()
        ->assertJsonPath('error.code', 'CASE_ALREADY_ASSIGNED');

    $after = $case->fresh();

    expect([$after->specialist_id, $after->assigned_at?->toIso8601String(), $after->assigned_by_user_id])
        ->toBe($beforeSnapshot)
        ->and(AuditLog::query()->count())->toBe(0);
});

it('rejects client supplied assignment metadata', function (string $field, mixed $value) {
    $actor = d213CoAdmin('prohibited-'.$field);
    $case = fixtureCase();
    $specialist = fixtureSpecialist();

    $this->withToken(d213Token($actor))
        ->postJson(d213AssignUrl($case), [
            'specialist_id' => $specialist->id,
            $field => $value,
        ])
        ->assertUnprocessable()
        ->assertJsonPath('error.code', 'VALIDATION_ERROR')
        ->assertJsonStructure(['error' => ['details' => [$field]]]);

    expect($case->fresh()->specialist_id)->toBeNull()
        ->and(AuditLog::query()->count())->toBe(0);
})->with([
    'assigned_at' => ['assigned_at', '2026-11-27T10:00:00+00:00'],
    'assigned_by_user_id' => ['assigned_by_user_id', '0198c6a0-0000-7000-8000-000000000009'],
]);

it('requires a valid specialist_id', function (mixed $value) {
    $case = fixtureCase();

    $this->withToken(d213Token(d213CoAdmin('missing')))
        ->postJson(d213AssignUrl($case), $value === null ? [] : ['specialist_id' => $value])
        ->assertUnprocessable()
        ->assertJsonPath('error.code', 'VALIDATION_ERROR')
        ->assertJsonStructure(['error' => ['details' => ['specialist_id']]]);

    expect($case->fresh()->specialist_id)->toBeNull()
        ->and(AuditLog::query()->count())->toBe(0);
})->with([
    'missing' => [null],
    'not a uuid' => ['not-a-uuid'],
]);
