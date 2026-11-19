<?php

use App\Models\AuditLog;
use App\Models\KnowledgeSource;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

uses(RefreshDatabase::class);

function d22Token(User $user): string
{
    return $user->createToken('d22-token')->plainTextToken;
}

function d22Grant(User $user, string $permissionName): void
{
    $permission = Permission::firstOrCreate(
        ['name' => $permissionName],
        ['module' => 'lookups'],
    );

    DB::table('role_permissions')->insertOrIgnore([
        'role_id' => $user->role_id,
        'permission_id' => $permission->id,
    ]);
}

function d22SuperAdmin(): User
{
    return fixtureUser(fixtureRole(Role::SUPER_ADMIN, 100), [
        'name' => 'D2.2 Super Admin',
        'email' => 'd22.super@example.test',
        'mobile' => '+966500000221',
    ]);
}

function d22CoAdmin(bool $withPermissions = true): User
{
    $role = fixtureRole(Role::CO_ADMIN, 80);
    $user = fixtureUser($role, [
        'name' => 'D2.2 Co Admin',
        'email' => 'd22.coadmin'.($withPermissions ? '.granted' : '.plain').'@example.test',
        'mobile' => $withPermissions ? '+966500000222' : '+966500000223',
    ]);

    if ($withPermissions) {
        d22Grant($user, 'lookups.view');
        d22Grant($user, 'lookups.manage');
    }

    return $user;
}

it('lets an authorized user create, list, show, update, activate, and deactivate a knowledge source', function () {
    $actor = d22SuperAdmin();
    $token = d22Token($actor);

    $created = $this->withToken($token)
        ->postJson('/api/v1/knowledge-sources', ['name' => 'Clinic Website'])
        ->assertCreated()
        ->assertJsonPath('success', true)
        ->assertJsonPath('message', 'Knowledge source created successfully')
        ->assertJsonPath('data.name', 'Clinic Website')
        ->assertJsonPath('data.is_active', true)
        ->assertJsonPath('meta', null);

    $sourceId = $created->json('data.id');

    $this->withToken($token)
        ->getJson('/api/v1/knowledge-sources')
        ->assertOk()
        ->assertJsonPath('data.0.id', $sourceId)
        ->assertJsonPath('data.0.name', 'Clinic Website');

    $this->withToken($token)
        ->getJson("/api/v1/knowledge-sources/{$sourceId}")
        ->assertOk()
        ->assertJsonPath('data.id', $sourceId);

    $this->withToken($token)
        ->patchJson("/api/v1/knowledge-sources/{$sourceId}", ['is_active' => false])
        ->assertOk()
        ->assertJsonPath('message', 'Knowledge source updated successfully')
        ->assertJsonPath('data.is_active', false);

    $this->withToken($token)
        ->patchJson("/api/v1/knowledge-sources/{$sourceId}", ['is_active' => true])
        ->assertOk()
        ->assertJsonPath('data.is_active', true);

    $this->withToken($token)
        ->patchJson("/api/v1/knowledge-sources/{$sourceId}", ['name' => 'Clinic Website Renamed'])
        ->assertOk()
        ->assertJsonPath('data.name', 'Clinic Website Renamed');
});

it('lets a co admin manage lookups when the permissions are granted', function () {
    $actor = d22CoAdmin();

    $this->withToken(d22Token($actor))
        ->postJson('/api/v1/knowledge-sources', ['name' => 'Co Admin Source'])
        ->assertCreated()
        ->assertJsonPath('data.name', 'Co Admin Source');
});

it('rejects an actor without the lookup permissions', function () {
    $actor = d22CoAdmin(withPermissions: false);
    $source = KnowledgeSource::factory()->create();
    $token = d22Token($actor);

    $this->withToken($token)
        ->getJson('/api/v1/knowledge-sources')
        ->assertForbidden()
        ->assertJsonPath('error.code', 'FORBIDDEN');

    $this->withToken($token)
        ->postJson('/api/v1/knowledge-sources', ['name' => 'Forbidden Source'])
        ->assertForbidden();

    $this->withToken($token)
        ->getJson("/api/v1/knowledge-sources/{$source->id}")
        ->assertForbidden();

    $this->withToken($token)
        ->patchJson("/api/v1/knowledge-sources/{$source->id}", ['name' => 'Hijacked'])
        ->assertForbidden();

    expect(KnowledgeSource::query()->where('name', 'Forbidden Source')->exists())->toBeFalse()
        ->and($source->fresh()->name)->not->toBe('Hijacked')
        ->and(DB::table('audit_logs')->count())->toBe(0);
});

it('rejects unauthenticated requests with the standard envelope', function () {
    $source = KnowledgeSource::factory()->create();

    foreach ([
        fn () => $this->getJson('/api/v1/knowledge-sources'),
        fn () => $this->postJson('/api/v1/knowledge-sources', ['name' => 'Anonymous']),
        fn () => $this->getJson("/api/v1/knowledge-sources/{$source->id}"),
        fn () => $this->patchJson("/api/v1/knowledge-sources/{$source->id}", ['name' => 'Anonymous']),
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

it('rejects duplicate knowledge source names on create and update', function () {
    $actor = d22SuperAdmin();
    $token = d22Token($actor);

    KnowledgeSource::factory()->create(['name' => 'Duplicate Source']);
    $target = KnowledgeSource::factory()->create(['name' => 'Target Source']);

    $this->withToken($token)
        ->postJson('/api/v1/knowledge-sources', ['name' => 'Duplicate Source'])
        ->assertUnprocessable()
        ->assertJsonPath('error.code', 'VALIDATION_ERROR')
        ->assertJsonStructure(['error' => ['details' => ['name']]]);

    $this->withToken($token)
        ->patchJson("/api/v1/knowledge-sources/{$target->id}", ['name' => 'Duplicate Source'])
        ->assertUnprocessable()
        ->assertJsonStructure(['error' => ['details' => ['name']]]);

    expect(KnowledgeSource::query()->where('name', 'Duplicate Source')->count())->toBe(1)
        ->and($target->fresh()->name)->toBe('Target Source')
        ->and(DB::table('audit_logs')->count())->toBe(0);
});

it('does not expose a delete endpoint or physically delete a source', function () {
    $actor = d22SuperAdmin();
    $source = KnowledgeSource::factory()->create();

    $hasDeleteRoute = collect(Route::getRoutes()->getRoutes())->contains(
        fn ($route): bool => $route->uri() === 'api/v1/knowledge-sources/{knowledgeSource}'
            && in_array('DELETE', $route->methods(), true),
    );

    expect($hasDeleteRoute)->toBeFalse();

    $this->withToken(d22Token($actor))
        ->deleteJson("/api/v1/knowledge-sources/{$source->id}")
        ->assertStatus(405)
        ->assertJsonPath('error.code', 'METHOD_NOT_ALLOWED');

    expect(KnowledgeSource::query()->whereKey($source->id)->exists())->toBeTrue();
});

it('keeps child references intact when a source is deactivated or renamed', function () {
    $actor = d22SuperAdmin();
    $token = d22Token($actor);

    $source = KnowledgeSource::factory()->create(['name' => 'Referenced Source']);
    $child = fixtureChild(['knowledge_source_id' => $source->id]);

    $this->withToken($token)
        ->patchJson("/api/v1/knowledge-sources/{$source->id}", ['is_active' => false])
        ->assertOk();

    $child->refresh();

    expect($child->knowledge_source_id)->toBe($source->id)
        ->and($child->knowledgeSource?->id)->toBe($source->id)
        ->and($child->knowledgeSource?->is_active)->toBeFalse();

    $this->withToken($token)
        ->patchJson("/api/v1/knowledge-sources/{$source->id}", ['name' => 'Referenced Source Renamed'])
        ->assertOk();

    expect($child->fresh()->knowledge_source_id)->toBe($source->id)
        ->and($child->fresh()->knowledgeSource?->name)->toBe('Referenced Source Renamed');
});

it('audits knowledge source create and update with old and new values', function () {
    $actor = d22SuperAdmin();
    $token = d22Token($actor);

    $created = $this->withToken($token)
        ->postJson('/api/v1/knowledge-sources', ['name' => 'Audited Source'])
        ->assertCreated();

    $sourceId = $created->json('data.id');

    $createLog = AuditLog::query()->where('record_id', $sourceId)->where('action', 'created')->firstOrFail();

    expect($createLog->user_id)->toBe($actor->id)
        ->and($createLog->actor_role)->toBe(Role::SUPER_ADMIN)
        ->and($createLog->entity_name)->toBe('knowledge_sources')
        ->and($createLog->old_values)->toBeNull()
        ->and($createLog->new_values)->toEqual([
            'name' => 'Audited Source',
            'is_active' => true,
        ]);

    $this->withToken($token)
        ->patchJson("/api/v1/knowledge-sources/{$sourceId}", ['is_active' => false])
        ->assertOk();

    $updateLog = AuditLog::query()->where('record_id', $sourceId)->where('action', 'updated')->firstOrFail();

    expect($updateLog->old_values)->toEqual(['is_active' => true])
        ->and($updateLog->new_values)->toEqual(['is_active' => false]);
});

it('does not write an audit row when an update changes nothing', function () {
    $actor = d22SuperAdmin();
    $source = KnowledgeSource::factory()->create(['name' => 'Stable Source', 'is_active' => true]);

    $this->withToken(d22Token($actor))
        ->patchJson("/api/v1/knowledge-sources/{$source->id}", [
            'name' => 'Stable Source',
            'is_active' => true,
        ])
        ->assertOk();

    expect(DB::table('audit_logs')->count())->toBe(0);
});

it('validates knowledge source input', function (array $payload, string $field) {
    $actor = d22SuperAdmin();

    $this->withToken(d22Token($actor))
        ->postJson('/api/v1/knowledge-sources', $payload)
        ->assertUnprocessable()
        ->assertJsonPath('error.code', 'VALIDATION_ERROR')
        ->assertJsonStructure(['error' => ['details' => [$field]]]);

    expect(KnowledgeSource::query()->count())->toBe(0)
        ->and(DB::table('audit_logs')->count())->toBe(0);
})->with([
    'missing name' => [[], 'name'],
    'empty name' => [['name' => ''], 'name'],
    'name too long' => [['name' => str_repeat('A', 121)], 'name'],
    'invalid active flag' => [['name' => 'Invalid Flag', 'is_active' => 'not-a-boolean'], 'is_active'],
]);
