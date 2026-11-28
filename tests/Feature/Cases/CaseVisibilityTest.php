<?php

use App\Models\CaseFile;
use App\Models\Permission;
use App\Models\Role;
use App\Models\Specialist;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(RoleSeeder::class);
    $this->seed(PermissionSeeder::class);
    $this->seed(RolePermissionSeeder::class);
});

function d315Token(User $user): string
{
    return $user->createToken('d315-token')->plainTextToken;
}

/**
 * @return array{0: User, 1: Specialist}
 */
function d315SpecialistUser(string $suffix = 'default'): array
{
    $user = fixtureUser(fixtureRole(Role::SPECIALIST, 40), [
        'name' => 'D3.15 Specialist',
        'email' => "d315.{$suffix}@example.test",
        'mobile' => '+9665000071'.str_pad((string) (abs(crc32($suffix)) % 100), 2, '0', STR_PAD_LEFT),
    ]);

    return [$user, fixtureSpecialist($user)];
}

function d315CoAdmin(string $suffix = 'default'): User
{
    return fixtureUser(fixtureRole(Role::CO_ADMIN, 80), [
        'name' => 'D3.15 Co Admin',
        'email' => "d315.admin.{$suffix}@example.test",
        'mobile' => '+9665000072'.str_pad((string) (abs(crc32($suffix)) % 100), 2, '0', STR_PAD_LEFT),
    ]);
}

/**
 * @return array<int, string>
 */
function d315Ids(TestResponse $response): array
{
    return array_column($response->json('data'), 'id');
}

it('shows a specialist only the cases assigned to them', function () {
    [$user, $specialist] = d315SpecialistUser('own');
    $assigner = d315CoAdmin('assigner');

    $own = CaseFile::factory()->assignedTo($specialist, $assigner)->create();
    $foreign = CaseFile::factory()->assignedTo(fixtureSpecialist(), $assigner)->create();
    $unassigned = fixtureCase();

    $list = $this->withToken(d315Token($user))
        ->getJson('/api/v1/cases')
        ->assertOk()
        ->assertJsonPath('meta.total', 1);

    expect(d315Ids($list))->toBe([$own->id]);

    $this->withToken(d315Token($user))
        ->getJson('/api/v1/cases/'.$own->id)
        ->assertOk()
        ->assertJsonPath('data.id', $own->id);

    $this->withToken(d315Token($user))
        ->getJson('/api/v1/cases/'.$foreign->id)
        ->assertNotFound()
        ->assertJsonPath('error.code', 'NOT_FOUND');

    $this->withToken(d315Token($user))
        ->getJson('/api/v1/cases/'.$unassigned->id)
        ->assertNotFound()
        ->assertJsonPath('error.code', 'NOT_FOUND');

    // The scope is explicit, never global: unrelated queries still see every row.
    expect(CaseFile::query()->count())->toBe(3);
});

it('does not let list filters escape the specialist scope', function () {
    [$user, $specialist] = d315SpecialistUser('filters');
    $assigner = d315CoAdmin('filters-assigner');
    $foreignSpecialist = fixtureSpecialist();

    $own = CaseFile::factory()->assignedTo($specialist, $assigner)->create();
    $foreign = CaseFile::factory()->assignedTo($foreignSpecialist, $assigner)->create();
    fixtureCase();

    $token = d315Token($user);

    expect(d315Ids($this->withToken($token)->getJson('/api/v1/cases?specialist_id='.$foreignSpecialist->id)->assertOk()))
        ->toBe([]);

    expect(d315Ids($this->withToken($token)->getJson('/api/v1/cases?unassigned=true')->assertOk()))
        ->toBe([]);

    expect(d315Ids($this->withToken($token)->getJson('/api/v1/cases?specialist_id='.$specialist->id)->assertOk()))
        ->toBe([$own->id]);

    expect($foreign->fresh())->not->toBeNull();
});

it('returns an empty list and 404s for a specialist account without a profile', function () {
    $user = fixtureUser(fixtureRole(Role::SPECIALIST, 40), [
        'name' => 'D3.15 Profileless Specialist',
        'email' => 'd315.profileless@example.test',
        'mobile' => '+966500007299',
    ]);
    $case = fixtureCase();

    $list = $this->withToken(d315Token($user))
        ->getJson('/api/v1/cases')
        ->assertOk()
        ->assertJsonPath('meta.total', 0);

    expect($list->json('data'))->toBe([]);

    $this->withToken(d315Token($user))
        ->getJson('/api/v1/cases/'.$case->id)
        ->assertNotFound()
        ->assertJsonPath('error.code', 'NOT_FOUND');
});

it('still lets view_all administrators see every case', function () {
    [, $specialist] = d315SpecialistUser('admin-scope');
    $admin = d315CoAdmin('scope');
    $assigned = CaseFile::factory()->assignedTo($specialist, $admin)->create();
    $unassigned = fixtureCase();

    $list = $this->withToken(d315Token($admin))
        ->getJson('/api/v1/cases')
        ->assertOk();

    expect(d315Ids($list))->toEqualCanonicalizing([$assigned->id, $unassigned->id]);

    $this->withToken(d315Token($admin))
        ->getJson('/api/v1/cases/'.$assigned->id)
        ->assertOk();

    $this->withToken(d315Token($admin))
        ->getJson('/api/v1/cases/'.$unassigned->id)
        ->assertOk();
});

it('returns 404 for a soft-deleted case even when it was assigned to the specialist', function () {
    [$user, $specialist] = d315SpecialistUser('deleted');
    $assigner = d315CoAdmin('deleted-assigner');
    $case = CaseFile::factory()->assignedTo($specialist, $assigner)->create();
    $case->delete();

    $token = d315Token($user);

    $list = $this->withToken($token)->getJson('/api/v1/cases')->assertOk();
    expect($list->json('data'))->toBe([])
        ->and($list->json('meta.total'))->toBe(0);

    $this->withToken($token)
        ->getJson('/api/v1/cases/'.$case->id)
        ->assertNotFound()
        ->assertJsonPath('error.code', 'NOT_FOUND');
});

it('rejects a specialist whose view_assigned permission is explicitly denied', function () {
    [$user, $specialist] = d315SpecialistUser('denied');
    $assigner = d315CoAdmin('denied-assigner');
    $case = CaseFile::factory()->assignedTo($specialist, $assigner)->create();

    $permission = Permission::query()->where('name', 'cases.view_assigned')->sole();

    DB::table('user_permissions')->insert([
        'user_id' => $user->id,
        'permission_id' => $permission->id,
        'is_granted' => false,
        'granted_by_user_id' => null,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $this->withToken(d315Token($user))
        ->getJson('/api/v1/cases')
        ->assertForbidden()
        ->assertJsonPath('error.code', 'FORBIDDEN');

    $this->withToken(d315Token($user))
        ->getJson('/api/v1/cases/'.$case->id)
        ->assertForbidden()
        ->assertJsonPath('error.code', 'FORBIDDEN');
});

it('rejects unauthenticated and inactive specialists', function () {
    [$user, $specialist] = d315SpecialistUser('inactive');
    $assigner = d315CoAdmin('inactive-assigner');
    $case = CaseFile::factory()->assignedTo($specialist, $assigner)->create();

    $this->getJson('/api/v1/cases')
        ->assertUnauthorized()
        ->assertJsonPath('error.code', 'UNAUTHENTICATED');

    $this->getJson('/api/v1/cases/'.$case->id)
        ->assertUnauthorized()
        ->assertJsonPath('error.code', 'UNAUTHENTICATED');

    $token = d315Token($user);
    $user->forceFill(['is_active' => false])->save();

    $this->withToken($token)->getJson('/api/v1/cases')->assertUnauthorized();
    $this->withToken($token)->getJson('/api/v1/cases/'.$case->id)->assertUnauthorized();
});
