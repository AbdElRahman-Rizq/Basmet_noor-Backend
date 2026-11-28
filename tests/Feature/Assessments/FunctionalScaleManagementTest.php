<?php

use App\Models\AuditLog;
use App\Models\FunctionalScale;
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

function t46Token(User $user): string
{
    return $user->createToken('t46-token')->plainTextToken;
}

function t46CoAdmin(string $suffix = 'default'): User
{
    return fixtureUser(fixtureRole(Role::CO_ADMIN, 80), [
        'name' => 'T4.6 Co Admin',
        'email' => "t46.coadmin.{$suffix}@example.test",
        'mobile' => '+9665000082'.str_pad((string) (abs(crc32($suffix)) % 100), 2, '0', STR_PAD_LEFT),
    ]);
}

function t46SuperAdmin(): User
{
    return fixtureUser(fixtureRole(Role::SUPER_ADMIN, 100), [
        'name' => 'T4.6 Super Admin',
        'email' => 't46.super@example.test',
        'mobile' => '+966500008299',
    ]);
}

function t46Scale(array $overrides = []): FunctionalScale
{
    return FunctionalScale::create(array_merge([
        'name' => 'Scale '.Str::random(6),
        'description' => 'Default test scale.',
        'display_order' => 1,
        'is_active' => true,
    ], $overrides));
}

function t46DenyPermission(User $user, string $permissionName): void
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

it('allows co admin with assessments.manage_scales to list, create, show, and update scales', function () {
    $actor = t46CoAdmin();
    $token = t46Token($actor);

    $created = $this->withToken($token)
        ->postJson('/api/v1/functional-scales', [
            'name' => 'Fine Motor',
            'description' => 'Measures fine motor coordination.',
            'display_order' => 1,
            'is_active' => true,
        ])
        ->assertCreated()
        ->assertJsonPath('success', true)
        ->assertJsonPath('message', 'Functional scale created successfully')
        ->assertJsonPath('data.name', 'Fine Motor')
        ->assertJsonPath('data.description', 'Measures fine motor coordination.')
        ->assertJsonPath('data.display_order', 1)
        ->assertJsonPath('data.is_active', true);

    $scaleId = $created->json('data.id');

    $this->withToken($token)
        ->getJson('/api/v1/functional-scales')
        ->assertOk()
        ->assertJsonPath('meta.per_page', 15)
        ->assertJsonPath('meta.total', 1)
        ->assertJsonPath('data.0.id', $scaleId);

    $this->withToken($token)
        ->getJson('/api/v1/functional-scales/'.$scaleId)
        ->assertOk()
        ->assertJsonPath('data.id', $scaleId);

    $this->withToken($token)
        ->patchJson('/api/v1/functional-scales/'.$scaleId, [
            'name' => 'Fine Motor',
            'description' => 'Updated description.',
            'display_order' => 2,
        ])
        ->assertOk()
        ->assertJsonPath('data.description', 'Updated description.')
        ->assertJsonPath('data.display_order', 2);

    $logs = AuditLog::query()->where('entity_name', 'functional_scales')->orderBy('created_at')->get();

    expect($logs)->toHaveCount(2)
        ->and($logs[0]->action)->toBe('created')
        ->and($logs[1]->action)->toBe('updated');
});

it('allows super admin to manage functional scales via bypass', function () {
    $token = t46Token(t46SuperAdmin());

    $created = $this->withToken($token)
        ->postJson('/api/v1/functional-scales', [
            'name' => 'Social Interaction',
            'description' => null,
            'display_order' => 0,
        ])
        ->assertCreated()
        ->assertJsonPath('data.description', null)
        ->assertJsonPath('data.is_active', true);

    $id = $created->json('data.id');

    $this->withToken($token)->getJson('/api/v1/functional-scales')->assertOk();
    $this->withToken($token)->getJson('/api/v1/functional-scales/'.$id)->assertOk();
    $this->withToken($token)->patchJson('/api/v1/functional-scales/'.$id, ['display_order' => 3])->assertOk();
});

it('forbids co admin with individual deny, specialist, parent, and reception', function (string $roleOrMode) {
    $scale = t46Scale();

    $actor = match ($roleOrMode) {
        'co_admin_deny' => (function (): User {
            $u = t46CoAdmin('deny');
            t46DenyPermission($u, 'assessments.manage_scales');

            return $u;
        })(),
        'specialist' => fixtureUser(fixtureRole(Role::SPECIALIST, 40), ['email' => 't46.spec@example.test']),
        'parent' => fixtureUser(fixtureRole('PARENT', 20), ['email' => 't46.parent@example.test']),
        'reception' => fixtureUser(fixtureRole('RECEPTION', 60), ['email' => 't46.recep@example.test']),
    };

    $token = t46Token($actor);

    $this->withToken($token)->getJson('/api/v1/functional-scales')->assertForbidden();
    $this->withToken($token)->postJson('/api/v1/functional-scales', [
        'name' => 'Denied Scale',
        'display_order' => 1,
    ])->assertForbidden();
    $this->withToken($token)->getJson('/api/v1/functional-scales/'.$scale->id)->assertForbidden();
    $this->withToken($token)->patchJson('/api/v1/functional-scales/'.$scale->id, ['display_order' => 5])->assertForbidden();
})->with(['co_admin_deny', 'specialist', 'parent', 'reception']);

it('rejects unauthenticated and inactive users with 401', function () {
    $scale = t46Scale();

    $this->getJson('/api/v1/functional-scales')->assertUnauthorized();
    $this->postJson('/api/v1/functional-scales', [])->assertUnauthorized();
    $this->getJson('/api/v1/functional-scales/'.$scale->id)->assertUnauthorized();
    $this->patchJson('/api/v1/functional-scales/'.$scale->id, [])->assertUnauthorized();

    $user = t46CoAdmin('inactive');
    $token = t46Token($user);
    $user->forceFill(['is_active' => false])->save();

    $this->withToken($token)->getJson('/api/v1/functional-scales')->assertUnauthorized();
    $this->withToken($token)->postJson('/api/v1/functional-scales', [])->assertUnauthorized();
    $this->withToken($token)->getJson('/api/v1/functional-scales/'.$scale->id)->assertUnauthorized();
    $this->withToken($token)->patchJson('/api/v1/functional-scales/'.$scale->id, [])->assertUnauthorized();
});

it('rejects duplicate scale name on create and update with 422', function () {
    $token = t46Token(t46CoAdmin('dup'));

    $first = t46Scale(['name' => 'Communication']);
    $second = t46Scale(['name' => 'Daily Living']);

    $this->withToken($token)
        ->postJson('/api/v1/functional-scales', [
            'name' => 'Communication',
            'display_order' => 1,
        ])
        ->assertUnprocessable()
        ->assertJsonPath('error.code', 'VALIDATION_ERROR')
        ->assertJsonStructure(['error' => ['details' => ['name']]]);

    $this->withToken($token)
        ->patchJson('/api/v1/functional-scales/'.$second->id, [
            'name' => $first->name,
        ])
        ->assertUnprocessable()
        ->assertJsonPath('error.code', 'VALIDATION_ERROR')
        ->assertJsonStructure(['error' => ['details' => ['name']]]);

    // Overlong name and negative display_order -> 422
    $this->withToken($token)
        ->postJson('/api/v1/functional-scales', [
            'name' => str_repeat('a', 121),
            'display_order' => -1,
        ])
        ->assertUnprocessable()
        ->assertJsonStructure(['error' => ['details' => ['name', 'display_order']]]);
});

it('returns 404 for unknown scale id and 405 for delete', function () {
    $token = t46Token(t46CoAdmin('404'));
    $scale = t46Scale();

    $this->withToken($token)
        ->getJson('/api/v1/functional-scales/'.Str::uuid()->toString())
        ->assertNotFound()
        ->assertJsonPath('error.code', 'NOT_FOUND');

    $this->withToken($token)
        ->patchJson('/api/v1/functional-scales/'.Str::uuid()->toString(), ['display_order' => 1])
        ->assertNotFound();

    $this->withToken($token)
        ->deleteJson('/api/v1/functional-scales/'.$scale->id)
        ->assertStatus(405)
        ->assertJsonPath('error.code', 'METHOD_NOT_ALLOWED');
});

it('deactivates a scale with audit and filters by is_active', function () {
    $token = t46Token(t46CoAdmin('filter'));

    $s1 = t46Scale(['name' => 'Scale A', 'is_active' => true, 'display_order' => 1]);
    $s2 = t46Scale(['name' => 'Scale B', 'is_active' => true, 'display_order' => 2]);

    $this->withToken($token)
        ->patchJson('/api/v1/functional-scales/'.$s1->id, ['is_active' => false])
        ->assertOk()
        ->assertJsonPath('data.is_active', false);

    // No-op PATCH writes no extra audit row
    $this->withToken($token)
        ->patchJson('/api/v1/functional-scales/'.$s1->id, ['is_active' => false])
        ->assertOk();

    $logs = AuditLog::query()
        ->where('entity_name', 'functional_scales')
        ->where('record_id', $s1->id)
        ->get();

    expect($logs)->toHaveCount(1)
        ->and($logs[0]->action)->toBe('deactivated');

    $inactive = $this->withToken($token)
        ->getJson('/api/v1/functional-scales?is_active=false')
        ->assertOk()
        ->assertJsonPath('meta.total', 1);

    expect($inactive->json('data.0.id'))->toBe($s1->id);

    $active = $this->withToken($token)
        ->getJson('/api/v1/functional-scales?is_active=true')
        ->assertOk()
        ->assertJsonPath('meta.total', 1);

    expect($active->json('data.0.id'))->toBe($s2->id);

    $this->withToken($token)
        ->getJson('/api/v1/functional-scales?unknown=1')
        ->assertUnprocessable()
        ->assertJsonPath('error.code', 'VALIDATION_ERROR');
});
