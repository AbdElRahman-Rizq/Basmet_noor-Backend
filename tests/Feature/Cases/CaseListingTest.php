<?php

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
use Illuminate\Testing\TestResponse;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(RoleSeeder::class);
    $this->seed(PermissionSeeder::class);
    $this->seed(RolePermissionSeeder::class);
});

function d31Token(User $user): string
{
    return $user->createToken('d31-token')->plainTextToken;
}

function d31CoAdmin(string $suffix = 'default'): User
{
    return fixtureUser(fixtureRole(Role::CO_ADMIN, 80), [
        'name' => 'D3.12 Co Admin',
        'email' => "d31.{$suffix}@example.test",
        'mobile' => '+9665000051'.str_pad((string) (abs(crc32($suffix)) % 100), 2, '0', STR_PAD_LEFT),
    ]);
}

function d31SuperAdmin(): User
{
    return fixtureUser(fixtureRole(Role::SUPER_ADMIN, 100), [
        'name' => 'D3.12 Super Admin',
        'email' => 'd31.super@example.test',
        'mobile' => '+966500005199',
    ]);
}

/**
 * @return array<int, string>
 */
function d31Ids(TestResponse $response): array
{
    return array_column($response->json('data'), 'id');
}

it('lists and shows cases for a co admin with an exact allowlist', function () {
    $actor = d31CoAdmin();
    $token = d31Token($actor);
    $case = fixtureCase();

    $list = $this->withToken($token)
        ->getJson('/api/v1/cases')
        ->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonPath('message', 'Cases retrieved successfully')
        ->assertJsonPath('data.0.id', $case->id)
        ->assertJsonPath('meta.per_page', 15)
        ->assertJsonPath('meta.total', 1);

    expect(array_keys($list->json('data.0')))->toBe([
        'id',
        'child_id',
        'branch_id',
        'specialist_id',
        'assigned_at',
        'assigned_by_user_id',
        'status',
        'created_at',
        'updated_at',
    ])->and($list->json('data.0'))->not->toHaveKeys([
        'child_name', 'parent_name', 'name', 'full_name',
    ]);

    $show = $this->withToken($token)
        ->getJson('/api/v1/cases/'.$case->id)
        ->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonPath('message', 'Case retrieved successfully')
        ->assertJsonPath('data.id', $case->id)
        ->assertJsonPath('data.child_id', $case->child_id);

    expect(array_keys($show->json('data')))->toBe([
        'id',
        'child_id',
        'branch_id',
        'specialist_id',
        'assigned_at',
        'assigned_by_user_id',
        'status',
        'created_at',
        'updated_at',
    ]);

    expect($list->getContent())
        ->not->toContain('"child_name"')
        ->not->toContain('"parent_name"')
        ->not->toContain('"full_name"')
        ->not->toContain('"name"');
});

it('lets a super admin list and show cases through the bypass', function () {
    $token = d31Token(d31SuperAdmin());
    $case = fixtureCase();

    $this->withToken($token)->getJson('/api/v1/cases')->assertOk();
    $this->withToken($token)->getJson('/api/v1/cases/'.$case->id)->assertOk();
});

it('lets an explicit deny override the seeded co admin permission', function () {
    $actor = d31CoAdmin('denied');
    $token = d31Token($actor);
    $case = fixtureCase();

    $permission = Permission::query()->where('name', 'cases.view_all')->sole();

    DB::table('user_permissions')->insert([
        'user_id' => $actor->id,
        'permission_id' => $permission->id,
        'is_granted' => false,
        'granted_by_user_id' => null,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $this->withToken($token)
        ->getJson('/api/v1/cases')
        ->assertForbidden()
        ->assertJsonPath('error.code', 'FORBIDDEN');

    $this->withToken($token)
        ->getJson('/api/v1/cases/'.$case->id)
        ->assertForbidden()
        ->assertJsonPath('error.code', 'FORBIDDEN');
});

it('forbids roles without cases.view_all from listing cases', function (string $roleName, int $level) {
    $actor = fixtureUser(fixtureRole($roleName, $level), [
        'name' => 'D3.12 '.$roleName,
        'email' => 'd31.list.'.strtolower($roleName).'@example.test',
        'mobile' => '+9665000052'.str_pad((string) $level, 2, '0', STR_PAD_LEFT),
    ]);
    fixtureCase();

    $this->withToken(d31Token($actor))
        ->getJson('/api/v1/cases')
        ->assertForbidden()
        ->assertJsonPath('error.code', 'FORBIDDEN');
})->with([
    'SPECIALIST' => [Role::SPECIALIST, 40],
    'PARENT' => ['PARENT', 20],
    'RECEPTION' => ['RECEPTION', 10],
]);

it('forbids roles without cases.view_all from showing a case', function (string $roleName, int $level) {
    $actor = fixtureUser(fixtureRole($roleName, $level), [
        'name' => 'D3.12 '.$roleName,
        'email' => 'd31.show.'.strtolower($roleName).'@example.test',
        'mobile' => '+9665000053'.str_pad((string) $level, 2, '0', STR_PAD_LEFT),
    ]);
    $case = fixtureCase();

    $this->withToken(d31Token($actor))
        ->getJson('/api/v1/cases/'.$case->id)
        ->assertForbidden()
        ->assertJsonPath('error.code', 'FORBIDDEN');
})->with([
    'SPECIALIST' => [Role::SPECIALIST, 40],
    'PARENT' => ['PARENT', 20],
    'RECEPTION' => ['RECEPTION', 10],
]);

it('rejects unauthenticated and inactive actors', function () {
    $case = fixtureCase();

    $this->getJson('/api/v1/cases')
        ->assertUnauthorized()
        ->assertJsonPath('error.code', 'UNAUTHENTICATED');

    $this->getJson('/api/v1/cases/'.$case->id)
        ->assertUnauthorized()
        ->assertJsonPath('error.code', 'UNAUTHENTICATED');

    $inactive = d31CoAdmin('inactive');
    $token = d31Token($inactive);
    $inactive->forceFill(['is_active' => false])->save();

    $this->withToken($token)->getJson('/api/v1/cases')->assertUnauthorized();
    $this->withToken($token)->getJson('/api/v1/cases/'.$case->id)->assertUnauthorized();
});

it('returns 404 for unknown and soft-deleted cases and hides them from the list', function () {
    $token = d31Token(d31CoAdmin('not-found'));

    $this->withToken($token)
        ->getJson('/api/v1/cases/'.Str::uuid())
        ->assertNotFound()
        ->assertJsonPath('error.code', 'NOT_FOUND');

    $deleted = fixtureCase();
    $deleted->delete();

    $this->withToken($token)
        ->getJson('/api/v1/cases/'.$deleted->id)
        ->assertNotFound()
        ->assertJsonPath('error.code', 'NOT_FOUND');

    $list = $this->withToken($token)
        ->getJson('/api/v1/cases')
        ->assertOk();

    expect($list->json('data'))->toBe([])
        ->and($list->json('meta.total'))->toBe(0);
});

it('applies each exact-match filter', function () {
    $actor = d31CoAdmin('filters');
    $token = d31Token($actor);
    $childA = fixtureChild();
    $childB = fixtureChild();
    $branchA = Branch::factory()->create();
    $branchB = Branch::factory()->create();
    $specialistA = fixtureSpecialist();
    $specialistB = fixtureSpecialist();

    $caseA1 = CaseFile::factory()->assignedTo($specialistA, $actor)->create([
        'child_id' => $childA->id,
        'branch_id' => $branchA->id,
    ]);
    $caseA2 = CaseFile::factory()->create([
        'child_id' => $childA->id,
        'branch_id' => $branchB->id,
    ]);
    $caseB1 = CaseFile::factory()->assignedTo($specialistB, $actor)->create([
        'child_id' => $childB->id,
        'branch_id' => $branchA->id,
    ]);
    $caseB2 = CaseFile::factory()->create([
        'child_id' => $childB->id,
        'branch_id' => $branchB->id,
    ]);

    $byChild = $this->withToken($token)
        ->getJson('/api/v1/cases?child_id='.$childA->id)
        ->assertOk();
    expect(d31Ids($byChild))->toEqualCanonicalizing([$caseA1->id, $caseA2->id]);

    $byBranch = $this->withToken($token)
        ->getJson('/api/v1/cases?branch_id='.$branchA->id)
        ->assertOk();
    expect(d31Ids($byBranch))->toEqualCanonicalizing([$caseA1->id, $caseB1->id]);

    $bySpecialist = $this->withToken($token)
        ->getJson('/api/v1/cases?specialist_id='.$specialistA->id)
        ->assertOk();
    expect(d31Ids($bySpecialist))->toEqualCanonicalizing([$caseA1->id]);

    $unassigned = $this->withToken($token)
        ->getJson('/api/v1/cases?unassigned=true')
        ->assertOk();
    expect(d31Ids($unassigned))->toEqualCanonicalizing([$caseA2->id, $caseB2->id]);
});

it('rejects unknown filter keys', function () {
    $this->withToken(d31Token(d31CoAdmin('unknown-filter')))
        ->getJson('/api/v1/cases?bogus=1')
        ->assertUnprocessable()
        ->assertJsonPath('error.code', 'VALIDATION_ERROR')
        ->assertJsonStructure(['error' => ['details' => ['bogus']]]);
});

it('defaults per_page to 15 and caps it at 50', function () {
    $token = d31Token(d31CoAdmin('pagination'));

    $this->withToken($token)
        ->getJson('/api/v1/cases')
        ->assertOk()
        ->assertJsonPath('meta.per_page', 15);

    $this->withToken($token)
        ->getJson('/api/v1/cases?per_page=999')
        ->assertOk()
        ->assertJsonPath('meta.per_page', 50);
});
