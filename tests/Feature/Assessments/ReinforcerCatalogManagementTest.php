<?php

use App\Models\AuditLog;
use App\Models\Permission;
use App\Models\ReinforcerCatalog;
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

function t44Token(User $user): string
{
    return $user->createToken('t44-token')->plainTextToken;
}

function t44CoAdmin(string $suffix = 'default'): User
{
    return fixtureUser(fixtureRole(Role::CO_ADMIN, 80), [
        'name' => 'T4.4 Co Admin',
        'email' => "t44.coadmin.{$suffix}@example.test",
        'mobile' => '+9665000083'.str_pad((string) (abs(crc32($suffix)) % 100), 2, '0', STR_PAD_LEFT),
    ]);
}

function t44SuperAdmin(): User
{
    return fixtureUser(fixtureRole(Role::SUPER_ADMIN, 100), [
        'name' => 'T4.4 Super Admin',
        'email' => 't44.super@example.test',
        'mobile' => '+966500008399',
    ]);
}

function t44Reinforcer(array $overrides = []): ReinforcerCatalog
{
    return ReinforcerCatalog::create(array_merge([
        'category' => 'material',
        'name' => 'Item '.Str::random(6),
        'display_order' => 1,
        'is_active' => true,
    ], $overrides));
}

function t44DenyPermission(User $user, string $permissionName): void
{
    $permission = Permission::query()->where('name', $permissionName)->sole();

    DB::table('user_permissions')->insert([
        'user_id' => $user->id,
        'permission_id' => $permission->id,
        'is_granted' => false,
        'granted_by_user_id' => null,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
}

it('allows co admin with assessments.manage_reinforcers to list, create, show, and update reinforcers', function () {
    $actor = t44CoAdmin();
    $token = t44Token($actor);

    $created = $this->withToken($token)
        ->postJson('/api/v1/reinforcers', [
            'category' => 'social',
            'name' => 'Verbal Praise',
            'display_order' => 1,
            'is_active' => true,
        ])
        ->assertCreated()
        ->assertJsonPath('success', true)
        ->assertJsonPath('message', 'Reinforcer created successfully')
        ->assertJsonPath('data.category', 'social')
        ->assertJsonPath('data.name', 'Verbal Praise')
        ->assertJsonPath('data.display_order', 1)
        ->assertJsonPath('data.is_active', true);

    $reinforcerId = $created->json('data.id');

    $this->withToken($token)
        ->getJson('/api/v1/reinforcers')
        ->assertOk()
        ->assertJsonPath('meta.per_page', 15)
        ->assertJsonPath('meta.total', 1)
        ->assertJsonPath('data.0.id', $reinforcerId);

    $this->withToken($token)
        ->getJson('/api/v1/reinforcers/'.$reinforcerId)
        ->assertOk()
        ->assertJsonPath('data.id', $reinforcerId);

    $this->withToken($token)
        ->patchJson('/api/v1/reinforcers/'.$reinforcerId, [
            'name' => 'High Five & Praise',
            'display_order' => 2,
        ])
        ->assertOk()
        ->assertJsonPath('data.name', 'High Five & Praise')
        ->assertJsonPath('data.display_order', 2);

    $logs = AuditLog::query()->where('entity_name', 'reinforcer_catalog')->orderBy('created_at')->get();

    expect($logs)->toHaveCount(2)
        ->and($logs[0]->action)->toBe('created')
        ->and($logs[1]->action)->toBe('updated');
});

it('allows super admin to manage reinforcers via bypass', function () {
    $token = t44Token(t44SuperAdmin());

    $created = $this->withToken($token)
        ->postJson('/api/v1/reinforcers', [
            'category' => 'activity',
            'name' => 'Extra Playtime',
            'display_order' => 0,
        ])
        ->assertCreated()
        ->assertJsonPath('data.is_active', true);

    $id = $created->json('data.id');

    $this->withToken($token)->getJson('/api/v1/reinforcers')->assertOk();
    $this->withToken($token)->getJson('/api/v1/reinforcers/'.$id)->assertOk();
    $this->withToken($token)->patchJson('/api/v1/reinforcers/'.$id, ['display_order' => 3])->assertOk();
});

it('forbids co admin with individual deny, specialist, parent, and reception', function (string $roleOrMode) {
    $reinforcer = t44Reinforcer();

    $actor = match ($roleOrMode) {
        'co_admin_deny' => (function (): User {
            $u = t44CoAdmin('deny');
            t44DenyPermission($u, 'assessments.manage_reinforcers');

            return $u;
        })(),
        'specialist' => fixtureUser(fixtureRole(Role::SPECIALIST, 40), ['email' => 't44.spec@example.test']),
        'parent' => fixtureUser(fixtureRole('PARENT', 20), ['email' => 't44.parent@example.test']),
        'reception' => fixtureUser(fixtureRole('RECEPTION', 60), ['email' => 't44.recep@example.test']),
    };

    $token = t44Token($actor);

    $this->withToken($token)->getJson('/api/v1/reinforcers')->assertForbidden();
    $this->withToken($token)->postJson('/api/v1/reinforcers', [
        'category' => 'food',
        'name' => 'Apple Slice',
        'display_order' => 1,
    ])->assertForbidden();
    $this->withToken($token)->getJson('/api/v1/reinforcers/'.$reinforcer->id)->assertForbidden();
    $this->withToken($token)->patchJson('/api/v1/reinforcers/'.$reinforcer->id, ['display_order' => 5])->assertForbidden();
})->with(['co_admin_deny', 'specialist', 'parent', 'reception']);

it('rejects unauthenticated and inactive users with 401', function () {
    $reinforcer = t44Reinforcer();

    $this->getJson('/api/v1/reinforcers')->assertUnauthorized();
    $this->postJson('/api/v1/reinforcers', [])->assertUnauthorized();
    $this->getJson('/api/v1/reinforcers/'.$reinforcer->id)->assertUnauthorized();
    $this->patchJson('/api/v1/reinforcers/'.$reinforcer->id, [])->assertUnauthorized();

    $user = t44CoAdmin('inactive');
    $token = t44Token($user);
    $user->forceFill(['is_active' => false])->save();

    $this->withToken($token)->getJson('/api/v1/reinforcers')->assertUnauthorized();
    $this->withToken($token)->postJson('/api/v1/reinforcers', [])->assertUnauthorized();
    $this->withToken($token)->getJson('/api/v1/reinforcers/'.$reinforcer->id)->assertUnauthorized();
    $this->withToken($token)->patchJson('/api/v1/reinforcers/'.$reinforcer->id, [])->assertUnauthorized();
});

it('rejects invalid category and duplicate (category, name) with 422 while allowing same name in another category', function () {
    $token = t44Token(t44CoAdmin('dup'));

    $this->withToken($token)
        ->postJson('/api/v1/reinforcers', [
            'category' => 'digital',
            'name' => 'Tablet',
            'display_order' => 1,
        ])
        ->assertUnprocessable()
        ->assertJsonPath('error.code', 'VALIDATION_ERROR')
        ->assertJsonStructure(['error' => ['details' => ['category']]]);

    $first = t44Reinforcer(['category' => 'material', 'name' => 'Stickers']);
    $second = t44Reinforcer(['category' => 'activity', 'name' => 'Stickers']);

    // Same (category, name) on create -> 422
    $this->withToken($token)
        ->postJson('/api/v1/reinforcers', [
            'category' => 'material',
            'name' => 'Stickers',
            'display_order' => 2,
        ])
        ->assertUnprocessable()
        ->assertJsonStructure(['error' => ['details' => ['name']]]);

    // Updating category to collide with existing (category, name) -> 422
    $this->withToken($token)
        ->patchJson('/api/v1/reinforcers/'.$second->id, [
            'category' => $first->category,
        ])
        ->assertUnprocessable()
        ->assertJsonStructure(['error' => ['details' => ['name']]]);

    // Same name in a different valid category succeeds -> 201
    $this->withToken($token)
        ->postJson('/api/v1/reinforcers', [
            'category' => 'social',
            'name' => 'Stickers',
            'display_order' => 3,
        ])
        ->assertCreated();
});

it('returns 404 for unknown reinforcer id and 405 for delete', function () {
    $token = t44Token(t44CoAdmin('404'));
    $reinforcer = t44Reinforcer();

    $this->withToken($token)
        ->getJson('/api/v1/reinforcers/'.Str::uuid()->toString())
        ->assertNotFound()
        ->assertJsonPath('error.code', 'NOT_FOUND');

    $this->withToken($token)
        ->patchJson('/api/v1/reinforcers/'.Str::uuid()->toString(), ['display_order' => 1])
        ->assertNotFound();

    $this->withToken($token)
        ->deleteJson('/api/v1/reinforcers/'.$reinforcer->id)
        ->assertStatus(405)
        ->assertJsonPath('error.code', 'METHOD_NOT_ALLOWED');
});

it('deactivates a reinforcer with audit and filters by category and is_active', function () {
    $token = t44Token(t44CoAdmin('filter'));

    $r1 = t44Reinforcer(['category' => 'food', 'name' => 'Raisins', 'is_active' => true, 'display_order' => 1]);
    $r2 = t44Reinforcer(['category' => 'material', 'name' => 'Blocks', 'is_active' => true, 'display_order' => 2]);

    $this->withToken($token)
        ->patchJson('/api/v1/reinforcers/'.$r1->id, ['is_active' => false])
        ->assertOk()
        ->assertJsonPath('data.is_active', false);

    // No-op PATCH writes no extra audit row
    $this->withToken($token)
        ->patchJson('/api/v1/reinforcers/'.$r1->id, ['is_active' => false])
        ->assertOk();

    $logs = AuditLog::query()
        ->where('entity_name', 'reinforcer_catalog')
        ->where('record_id', $r1->id)
        ->get();

    expect($logs)->toHaveCount(1)
        ->and($logs[0]->action)->toBe('deactivated');

    $inactiveFood = $this->withToken($token)
        ->getJson('/api/v1/reinforcers?category=food&is_active=false')
        ->assertOk()
        ->assertJsonPath('meta.total', 1);

    expect($inactiveFood->json('data.0.id'))->toBe($r1->id);

    $activeMaterial = $this->withToken($token)
        ->getJson('/api/v1/reinforcers?category=material&is_active=true')
        ->assertOk()
        ->assertJsonPath('meta.total', 1);

    expect($activeMaterial->json('data.0.id'))->toBe($r2->id);

    $this->withToken($token)
        ->getJson('/api/v1/reinforcers?unknown=1')
        ->assertUnprocessable()
        ->assertJsonPath('error.code', 'VALIDATION_ERROR');
});
