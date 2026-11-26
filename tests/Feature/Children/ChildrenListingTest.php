<?php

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

function d310Token(User $user): string
{
    return $user->createToken('d310-token')->plainTextToken;
}

function d310CoAdmin(string $suffix = 'default'): User
{
    return fixtureUser(fixtureRole(Role::CO_ADMIN, 80), [
        'name' => 'D3.10 Co Admin',
        'email' => "d310.{$suffix}@example.test",
        'mobile' => '+9665000031'.str_pad((string) (abs(crc32($suffix)) % 100), 2, '0', STR_PAD_LEFT),
    ]);
}

function d310SuperAdmin(): User
{
    return fixtureUser(fixtureRole(Role::SUPER_ADMIN, 100), [
        'name' => 'D3.10 Super Admin',
        'email' => 'd310.super@example.test',
        'mobile' => '+966500003199',
    ]);
}

it('lists and shows children for a co admin with the seeded permission', function () {
    $actor = d310CoAdmin();
    $token = d310Token($actor);
    $child = fixtureChild();

    $list = $this->withToken($token)
        ->getJson('/api/v1/children')
        ->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonPath('message', 'Children retrieved successfully')
        ->assertJsonPath('data.0.id', $child->id)
        ->assertJsonPath('data.0.child_code', $child->child_code)
        ->assertJsonPath('meta.per_page', 15)
        ->assertJsonPath('meta.total', 1);

    expect(array_keys($list->json('data.0')))->toBe([
        'id',
        'child_code',
        'age',
        'nationality',
        'neighborhood',
        'knowledge_source_id',
        'identity_verified',
        'created_at',
    ])->and($list->json('data.0'))->not->toHaveKeys([
        'child_name', 'parent_name', 'name', 'consents', 'sequence_number',
    ]);

    $show = $this->withToken($token)
        ->getJson('/api/v1/children/'.$child->id)
        ->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonPath('message', 'Child retrieved successfully')
        ->assertJsonPath('data.id', $child->id)
        ->assertJsonPath('data.parent_id', $child->parent_id);

    expect(array_keys($show->json('data')))->toBe([
        'id',
        'child_code',
        'age',
        'nationality',
        'neighborhood',
        'knowledge_source_id',
        'identity_verified',
        'created_at',
        'age_recorded_at',
        'initial_problem',
        'parent_id',
        'updated_at',
    ])->and($show->json('data'))->not->toHaveKeys([
        'child_name', 'parent_name', 'name', 'consents', 'sequence_number',
    ]);
});

it('lets a super admin list and show children through the bypass', function () {
    $token = d310Token(d310SuperAdmin());
    $child = fixtureChild();

    $this->withToken($token)->getJson('/api/v1/children')->assertOk();
    $this->withToken($token)->getJson('/api/v1/children/'.$child->id)->assertOk();
});

it('lets an explicit deny override the seeded co admin permission', function () {
    $actor = d310CoAdmin('denied');
    $token = d310Token($actor);
    $child = fixtureChild();

    $permission = Permission::query()->where('name', 'children.view_all')->sole();

    DB::table('user_permissions')->insert([
        'user_id' => $actor->id,
        'permission_id' => $permission->id,
        'is_granted' => false,
        'granted_by_user_id' => null,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $this->withToken($token)
        ->getJson('/api/v1/children')
        ->assertForbidden()
        ->assertJsonPath('error.code', 'FORBIDDEN');

    $this->withToken($token)
        ->getJson('/api/v1/children/'.$child->id)
        ->assertForbidden()
        ->assertJsonPath('error.code', 'FORBIDDEN');
});

it('forbids roles without children.view_all', function (string $roleName, int $level) {
    $actor = fixtureUser(fixtureRole($roleName, $level), [
        'name' => 'D3.10 '.$roleName,
        'email' => 'd310.'.strtolower($roleName).'@example.test',
        'mobile' => '+9665000032'.str_pad((string) $level, 2, '0', STR_PAD_LEFT),
    ]);
    $token = d310Token($actor);
    $child = fixtureChild();

    $this->withToken($token)->getJson('/api/v1/children')->assertForbidden();
    $this->withToken($token)->getJson('/api/v1/children/'.$child->id)->assertForbidden();
})->with([
    'SPECIALIST' => [Role::SPECIALIST, 40],
    'PARENT' => ['PARENT', 20],
    'RECEPTION' => ['RECEPTION', 10],
]);

it('rejects unauthenticated and inactive actors', function () {
    $child = fixtureChild();

    $this->getJson('/api/v1/children')
        ->assertUnauthorized()
        ->assertJsonPath('error.code', 'UNAUTHENTICATED');

    $this->getJson('/api/v1/children/'.$child->id)
        ->assertUnauthorized()
        ->assertJsonPath('error.code', 'UNAUTHENTICATED');

    $inactive = d310CoAdmin('inactive');
    $inactive->forceFill(['is_active' => false])->save();
    $token = d310Token($inactive);

    $this->withToken($token)->getJson('/api/v1/children')->assertUnauthorized();
    $this->withToken($token)->getJson('/api/v1/children/'.$child->id)->assertUnauthorized();
});

it('returns 404 for unknown and soft-deleted children', function () {
    $token = d310Token(d310CoAdmin('not-found'));

    $this->withToken($token)
        ->getJson('/api/v1/children/'.Str::uuid())
        ->assertNotFound()
        ->assertJsonPath('error.code', 'NOT_FOUND');

    $child = fixtureChild();
    $child->delete();

    $this->withToken($token)
        ->getJson('/api/v1/children/'.$child->id)
        ->assertNotFound()
        ->assertJsonPath('error.code', 'NOT_FOUND');

    $list = $this->withToken($token)
        ->getJson('/api/v1/children')
        ->assertOk();

    expect($list->json('data'))->toBe([])
        ->and($list->json('meta.total'))->toBe(0);
});

it('defaults per_page to 15 and caps it at 50', function () {
    $token = d310Token(d310CoAdmin('pagination'));

    $this->withToken($token)
        ->getJson('/api/v1/children')
        ->assertOk()
        ->assertJsonPath('meta.per_page', 15);

    $this->withToken($token)
        ->getJson('/api/v1/children?per_page=999')
        ->assertOk()
        ->assertJsonPath('meta.per_page', 50);
});
