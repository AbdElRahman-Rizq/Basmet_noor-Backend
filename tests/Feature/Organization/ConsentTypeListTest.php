<?php

use App\Models\ConsentType;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

uses(RefreshDatabase::class);

function ctToken(User $user): string
{
    return $user->createToken('ct-token')->plainTextToken;
}

function ctGrant(User $user, string $permissionName): void
{
    $permission = Permission::firstOrCreate(
        ['name' => $permissionName],
        ['module' => 'consents'],
    );

    DB::table('role_permissions')->insertOrIgnore([
        'role_id' => $user->role_id,
        'permission_id' => $permission->id,
    ]);
}

function ctSuperAdmin(): User
{
    return fixtureUser(fixtureRole(Role::SUPER_ADMIN, 100), [
        'name' => 'CT Super Admin',
        'email' => 'ct.super@example.test',
        'mobile' => '+966500000231',
    ]);
}

function ctCoAdmin(bool $withPermissions = true): User
{
    $role = fixtureRole(Role::CO_ADMIN, 80);
    $user = fixtureUser($role, [
        'name' => 'CT Co Admin',
        'email' => 'ct.coadmin'.($withPermissions ? '.granted' : '.plain').'@example.test',
        'mobile' => $withPermissions ? '+966500000232' : '+966500000233',
    ]);

    if ($withPermissions) {
        ctGrant($user, 'consents.view');
    }

    return $user;
}

it('lists active consent types ordered by display order with the full payload', function () {
    $actor = ctSuperAdmin();
    $token = ctToken($actor);

    $second = ConsentType::factory()->create([
        'name' => 'Second Type',
        'is_required' => true,
        'display_order' => 2,
    ]);
    $first = ConsentType::factory()->create([
        'name' => 'First Type',
        'is_required' => true,
        'display_order' => 1,
    ]);
    $optional = ConsentType::factory()->optional()->create([
        'name' => 'Optional Type',
        'display_order' => 3,
    ]);
    $inactive = ConsentType::factory()->create([
        'name' => 'Inactive Type',
        'is_active' => false,
        'display_order' => 0,
    ]);

    $response = $this->withToken($token)
        ->getJson('/api/v1/consent-types')
        ->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonPath('message', 'Consent types retrieved successfully')
        ->assertJsonPath('meta', null)
        ->assertJsonPath('data.0.id', $first->id)
        ->assertJsonPath('data.0.name', 'First Type')
        ->assertJsonPath('data.0.is_required', true)
        ->assertJsonPath('data.0.display_order', 1)
        ->assertJsonPath('data.0.is_active', true)
        ->assertJsonPath('data.1.id', $second->id)
        ->assertJsonPath('data.2.id', $optional->id)
        ->assertJsonPath('data.2.is_required', false)
        ->assertJsonCount(3, 'data');

    expect(collect($response->json('data'))->pluck('id'))
        ->not->toContain($inactive->id);
});

it('lets a co admin with consents.view list consent types', function () {
    $actor = ctCoAdmin();
    ConsentType::factory()->create();

    $this->withToken(ctToken($actor))
        ->getJson('/api/v1/consent-types')
        ->assertOk()
        ->assertJsonCount(1, 'data');
});

it('rejects an actor without consents.view', function () {
    $actor = ctCoAdmin(withPermissions: false);
    ConsentType::factory()->create();

    $this->withToken(ctToken($actor))
        ->getJson('/api/v1/consent-types')
        ->assertForbidden()
        ->assertJsonPath('error.code', 'FORBIDDEN');
});

it('rejects unauthenticated requests with the standard envelope', function () {
    $this->getJson('/api/v1/consent-types')
        ->assertUnauthorized()
        ->assertExactJson([
            'success' => false,
            'message' => 'Authentication required.',
            'error' => [
                'code' => 'UNAUTHENTICATED',
                'details' => [],
            ],
        ]);
});

it('exposes no create, update, or delete endpoint for consent types', function () {
    $actor = ctSuperAdmin();
    $token = ctToken($actor);
    $type = ConsentType::factory()->create();

    $writeRoutes = collect(Route::getRoutes()->getRoutes())->filter(
        fn ($route): bool => $route->uri() === 'api/v1/consent-types'
            || $route->uri() === 'api/v1/consent-types/{consentType}',
    )->flatMap(fn ($route) => $route->methods())->filter(
        fn (string $method): bool => in_array($method, ['POST', 'PATCH', 'PUT', 'DELETE'], true),
    );

    expect($writeRoutes)->toBeEmpty();

    // POST matches the existing /consent-types URI with a wrong method (405);
    // PATCH/DELETE on /{id} match no route at all, so they are 404s.
    $this->withToken($token)
        ->postJson('/api/v1/consent-types', ['name' => 'New Type'])
        ->assertStatus(405)
        ->assertJsonPath('error.code', 'METHOD_NOT_ALLOWED');

    $this->withToken($token)
        ->patchJson("/api/v1/consent-types/{$type->id}", ['name' => 'Renamed'])
        ->assertStatus(404)
        ->assertJsonPath('success', false);

    $this->withToken($token)
        ->deleteJson("/api/v1/consent-types/{$type->id}")
        ->assertStatus(404)
        ->assertJsonPath('success', false);

    expect(ConsentType::query()->where('name', 'New Type')->exists())->toBeFalse()
        ->and($type->fresh()->name)->not->toBe('Renamed')
        ->and(ConsentType::query()->whereKey($type->id)->exists())->toBeTrue();
});
