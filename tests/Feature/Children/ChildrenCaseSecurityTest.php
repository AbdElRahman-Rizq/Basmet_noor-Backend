<?php

/**
 * T-3.15 — Consolidated authorization matrix: children/cases endpoints × roles.
 *
 * Covers every endpoint × role cell defined in the task spec:
 *   POST   /api/v1/children
 *   GET    /api/v1/children
 *   GET    /api/v1/children/{child}
 *   POST   /api/v1/cases
 *   GET    /api/v1/cases
 *   GET    /api/v1/cases/{case}
 *   PATCH  /api/v1/cases/{case}
 *   POST   /api/v1/cases/{case}/assign-specialist
 *
 * Subjects:
 *   SUPER_ADMIN               — bypass; all 201/200
 *   CO_ADMIN                  — full seeded permissions; all 201/200
 *   CO_ADMIN + individual deny — explicit deny on each permission → 403
 *   SPECIALIST (assigned)     — sees own case list (200) and own case detail (200)
 *   SPECIALIST (foreign)      — sees empty list (200), 404 on other's case
 *   SPECIALIST (unassigned)   — sees empty list (200), 404 on any case
 *   PARENT                    — no children.view_all / cases.* → 403
 *   RECEPTION                 — no permissions at all   → 403
 *   inactive user             — token exists but is_active=false → 401
 *   unauthenticated           — no token → 401
 *
 * Rules enforced:
 *   - No name fields (child_name, parent_name, name, full_name) in any response.
 *   - Specialist list/show expose assigned cases only.
 *   - Exact status code per matrix cell.
 */

use App\Models\Branch;
use App\Models\CaseFile;
use App\Models\Child;
use App\Models\ConsentType;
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

// ---------------------------------------------------------------------------
// Shared setup
// ---------------------------------------------------------------------------

beforeEach(function () {
    $this->seed(RoleSeeder::class);
    $this->seed(PermissionSeeder::class);
    $this->seed(RolePermissionSeeder::class);
});

// ---------------------------------------------------------------------------
// Helpers
// ---------------------------------------------------------------------------

function secToken(User $user): string
{
    return $user->createToken('sec-test')->plainTextToken;
}

function secSuperAdmin(): User
{
    return fixtureUser(fixtureRole(Role::SUPER_ADMIN, 100), [
        'email' => 'sec.super@example.test',
        'mobile' => '+966500009001',
    ]);
}

function secCoAdmin(): User
{
    return fixtureUser(fixtureRole(Role::CO_ADMIN, 80), [
        'email' => 'sec.coadmin@example.test',
        'mobile' => '+966500009002',
    ]);
}

function secCoAdminWithDeny(string $permissionName): User
{
    $user = fixtureUser(fixtureRole(Role::CO_ADMIN, 80), [
        'email' => 'sec.coadmin.deny.'.str_replace('.', '-', $permissionName).'@example.test',
        'mobile' => '+9665000090'.str_pad((string) (abs(crc32($permissionName)) % 90 + 1), 2, '0', STR_PAD_LEFT),
    ]);

    $permission = Permission::query()->where('name', $permissionName)->sole();

    DB::table('user_permissions')->insert([
        'user_id' => $user->id,
        'permission_id' => $permission->id,
        'is_granted' => false,
        'granted_by_user_id' => null,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    return $user;
}

/**
 * Returns [User $user, Specialist $specialist] for an assigned specialist.
 */
function secSpecialistUser(string $suffix): array
{
    $user = fixtureUser(fixtureRole(Role::SPECIALIST, 40), [
        'email' => "sec.spec.{$suffix}@example.test",
        'mobile' => '+9665000090'.str_pad((string) (abs(crc32($suffix)) % 90 + 10), 2, '0', STR_PAD_LEFT),
    ]);

    return [$user, fixtureSpecialist($user)];
}

function secParentUser(): User
{
    return fixtureUser(fixtureRole('PARENT', 20), [
        'email' => 'sec.parent@example.test',
        'mobile' => '+966500009080',
    ]);
}

function secReceptionUser(): User
{
    return fixtureUser(fixtureRole('RECEPTION', 60), [
        'email' => 'sec.reception@example.test',
        'mobile' => '+966500009090',
    ]);
}

/** Minimal valid POST /children payload (no consent types required for auth tests). */
function secChildPayload(): array
{
    // We need at least one consent type active for the registration to pass.
    $consentType = ConsentType::create([
        'name' => 'Sec Test Consent',
        'description' => 'Security test consent type',
        'is_required' => true,
        'display_order' => 1,
        'is_active' => true,
    ]);

    return [
        'child_name' => 'Ahmad Ali',
        'parent_name' => 'Ali Salem',
        'age' => 5,
        'age_recorded_at' => now()->toDateString(),
        'nationality' => 'Saudi',
        'neighborhood' => 'Al Malaz',
        'initial_problem' => 'Autism spectrum',
        'knowledge_source_id' => null,
        'identity_verified' => true,
        'consents' => [[
            'consent_type_id' => $consentType->id,
            'consent_version' => 'v1',
            'consent_text_snapshot' => 'Center-approved consent text placeholder for security tests.',
            'accepted_at' => now()->subDay()->toIso8601String(),
        ]],
    ];
}

/** Minimal valid POST /cases payload. */
function secCasePayload(Child $child, Branch $branch): array
{
    return [
        'child_id' => $child->id,
        'branch_id' => $branch->id,
    ];
}

/** Assert that no name field appears anywhere in the response body. */
function secAssertNoNames(TestResponse $response): void
{
    $response->assertJsonMissingPath('data.child_name');
    $response->assertJsonMissingPath('data.parent_name');
    $response->assertJsonMissingPath('data.name');
    $response->assertJsonMissingPath('data.full_name');
    $response->assertJsonMissingPath('data.0.child_name');
    $response->assertJsonMissingPath('data.0.parent_name');
    $response->assertJsonMissingPath('data.0.name');
    $response->assertJsonMissingPath('data.0.full_name');
}

// ---------------------------------------------------------------------------
// POST /api/v1/children
// ---------------------------------------------------------------------------

it('POST /children: SUPER_ADMIN can register a child', function () {
    $actor = secSuperAdmin();
    $payload = secChildPayload();

    $response = $this->withToken(secToken($actor))
        ->postJson('/api/v1/children', $payload)
        ->assertCreated();

    secAssertNoNames($response);
});

it('POST /children: CO_ADMIN can register a child', function () {
    $actor = secCoAdmin();
    $payload = secChildPayload();

    $response = $this->withToken(secToken($actor))
        ->postJson('/api/v1/children', $payload)
        ->assertCreated();

    secAssertNoNames($response);
});

it('POST /children: CO_ADMIN with individual deny on children.create gets 403', function () {
    $actor = secCoAdminWithDeny('children.create');
    $payload = secChildPayload();

    $this->withToken(secToken($actor))
        ->postJson('/api/v1/children', $payload)
        ->assertForbidden()
        ->assertJsonPath('error.code', 'FORBIDDEN');
});

it('POST /children: SPECIALIST gets 403', function () {
    [$user] = secSpecialistUser('post-children');
    $payload = secChildPayload();

    $this->withToken(secToken($user))
        ->postJson('/api/v1/children', $payload)
        ->assertForbidden()
        ->assertJsonPath('error.code', 'FORBIDDEN');
});

it('POST /children: PARENT gets 403', function () {
    $this->withToken(secToken(secParentUser()))
        ->postJson('/api/v1/children', secChildPayload())
        ->assertForbidden()
        ->assertJsonPath('error.code', 'FORBIDDEN');
});

it('POST /children: RECEPTION gets 403', function () {
    $this->withToken(secToken(secReceptionUser()))
        ->postJson('/api/v1/children', secChildPayload())
        ->assertForbidden()
        ->assertJsonPath('error.code', 'FORBIDDEN');
});

it('POST /children: inactive user gets 401', function () {
    $user = secCoAdmin();
    $token = secToken($user);
    $user->forceFill(['is_active' => false])->save();

    $this->withToken($token)
        ->postJson('/api/v1/children', secChildPayload())
        ->assertUnauthorized()
        ->assertJsonPath('error.code', 'UNAUTHENTICATED');
});

it('POST /children: unauthenticated gets 401', function () {
    $this->postJson('/api/v1/children', secChildPayload())
        ->assertUnauthorized()
        ->assertJsonPath('error.code', 'UNAUTHENTICATED');
});

// ---------------------------------------------------------------------------
// GET /api/v1/children
// ---------------------------------------------------------------------------

it('GET /children: SUPER_ADMIN can list children without name fields', function () {
    fixtureChild();

    $response = $this->withToken(secToken(secSuperAdmin()))
        ->getJson('/api/v1/children')
        ->assertOk();

    secAssertNoNames($response);
});

it('GET /children: CO_ADMIN can list children without name fields', function () {
    fixtureChild();

    $response = $this->withToken(secToken(secCoAdmin()))
        ->getJson('/api/v1/children')
        ->assertOk();

    secAssertNoNames($response);
});

it('GET /children: CO_ADMIN with individual deny on children.view_all gets 403', function () {
    $this->withToken(secToken(secCoAdminWithDeny('children.view_all')))
        ->getJson('/api/v1/children')
        ->assertForbidden()
        ->assertJsonPath('error.code', 'FORBIDDEN');
});

it('GET /children: SPECIALIST gets 403', function () {
    [$user] = secSpecialistUser('get-children');

    $this->withToken(secToken($user))
        ->getJson('/api/v1/children')
        ->assertForbidden()
        ->assertJsonPath('error.code', 'FORBIDDEN');
});

it('GET /children: PARENT gets 403', function () {
    $this->withToken(secToken(secParentUser()))
        ->getJson('/api/v1/children')
        ->assertForbidden()
        ->assertJsonPath('error.code', 'FORBIDDEN');
});

it('GET /children: RECEPTION gets 403', function () {
    $this->withToken(secToken(secReceptionUser()))
        ->getJson('/api/v1/children')
        ->assertForbidden()
        ->assertJsonPath('error.code', 'FORBIDDEN');
});

it('GET /children: inactive user gets 401', function () {
    $user = secCoAdmin();
    $token = secToken($user);
    $user->forceFill(['is_active' => false])->save();

    $this->withToken($token)
        ->getJson('/api/v1/children')
        ->assertUnauthorized()
        ->assertJsonPath('error.code', 'UNAUTHENTICATED');
});

it('GET /children: unauthenticated gets 401', function () {
    $this->getJson('/api/v1/children')
        ->assertUnauthorized()
        ->assertJsonPath('error.code', 'UNAUTHENTICATED');
});

// ---------------------------------------------------------------------------
// GET /api/v1/children/{child}
// ---------------------------------------------------------------------------

it('GET /children/{child}: SUPER_ADMIN can show child without name fields', function () {
    $child = fixtureChild();

    $response = $this->withToken(secToken(secSuperAdmin()))
        ->getJson('/api/v1/children/'.$child->id)
        ->assertOk();

    secAssertNoNames($response);
});

it('GET /children/{child}: CO_ADMIN can show child without name fields', function () {
    $child = fixtureChild();

    $response = $this->withToken(secToken(secCoAdmin()))
        ->getJson('/api/v1/children/'.$child->id)
        ->assertOk();

    secAssertNoNames($response);
});

it('GET /children/{child}: CO_ADMIN with individual deny on children.view_all gets 403', function () {
    $child = fixtureChild();

    $this->withToken(secToken(secCoAdminWithDeny('children.view_all')))
        ->getJson('/api/v1/children/'.$child->id)
        ->assertForbidden()
        ->assertJsonPath('error.code', 'FORBIDDEN');
});

it('GET /children/{child}: SPECIALIST gets 403', function () {
    [$user] = secSpecialistUser('show-child');
    $child = fixtureChild();

    $this->withToken(secToken($user))
        ->getJson('/api/v1/children/'.$child->id)
        ->assertForbidden()
        ->assertJsonPath('error.code', 'FORBIDDEN');
});

it('GET /children/{child}: PARENT gets 403', function () {
    $child = fixtureChild();

    $this->withToken(secToken(secParentUser()))
        ->getJson('/api/v1/children/'.$child->id)
        ->assertForbidden()
        ->assertJsonPath('error.code', 'FORBIDDEN');
});

it('GET /children/{child}: RECEPTION gets 403', function () {
    $child = fixtureChild();

    $this->withToken(secToken(secReceptionUser()))
        ->getJson('/api/v1/children/'.$child->id)
        ->assertForbidden()
        ->assertJsonPath('error.code', 'FORBIDDEN');
});

it('GET /children/{child}: inactive user gets 401', function () {
    $user = secCoAdmin();
    $token = secToken($user);
    $user->forceFill(['is_active' => false])->save();
    $child = fixtureChild();

    $this->withToken($token)
        ->getJson('/api/v1/children/'.$child->id)
        ->assertUnauthorized()
        ->assertJsonPath('error.code', 'UNAUTHENTICATED');
});

it('GET /children/{child}: unauthenticated gets 401', function () {
    $child = fixtureChild();

    $this->getJson('/api/v1/children/'.$child->id)
        ->assertUnauthorized()
        ->assertJsonPath('error.code', 'UNAUTHENTICATED');
});

// ---------------------------------------------------------------------------
// POST /api/v1/cases
// ---------------------------------------------------------------------------

it('POST /cases: SUPER_ADMIN can create a case without name fields', function () {
    $child = fixtureChild();
    $branch = Branch::factory()->create();

    $response = $this->withToken(secToken(secSuperAdmin()))
        ->postJson('/api/v1/cases', secCasePayload($child, $branch))
        ->assertCreated();

    secAssertNoNames($response);
});

it('POST /cases: CO_ADMIN can create a case without name fields', function () {
    $child = fixtureChild();
    $branch = Branch::factory()->create();

    $response = $this->withToken(secToken(secCoAdmin()))
        ->postJson('/api/v1/cases', secCasePayload($child, $branch))
        ->assertCreated();

    secAssertNoNames($response);
});

it('POST /cases: CO_ADMIN with individual deny on cases.create gets 403', function () {
    $child = fixtureChild();
    $branch = Branch::factory()->create();

    $this->withToken(secToken(secCoAdminWithDeny('cases.create')))
        ->postJson('/api/v1/cases', secCasePayload($child, $branch))
        ->assertForbidden()
        ->assertJsonPath('error.code', 'FORBIDDEN');
});

it('POST /cases: SPECIALIST gets 403', function () {
    [$user] = secSpecialistUser('post-cases');
    $child = fixtureChild();
    $branch = Branch::factory()->create();

    $this->withToken(secToken($user))
        ->postJson('/api/v1/cases', secCasePayload($child, $branch))
        ->assertForbidden()
        ->assertJsonPath('error.code', 'FORBIDDEN');
});

it('POST /cases: PARENT gets 403', function () {
    $child = fixtureChild();
    $branch = Branch::factory()->create();

    $this->withToken(secToken(secParentUser()))
        ->postJson('/api/v1/cases', secCasePayload($child, $branch))
        ->assertForbidden()
        ->assertJsonPath('error.code', 'FORBIDDEN');
});

it('POST /cases: RECEPTION gets 403', function () {
    $child = fixtureChild();
    $branch = Branch::factory()->create();

    $this->withToken(secToken(secReceptionUser()))
        ->postJson('/api/v1/cases', secCasePayload($child, $branch))
        ->assertForbidden()
        ->assertJsonPath('error.code', 'FORBIDDEN');
});

it('POST /cases: inactive user gets 401', function () {
    $user = secCoAdmin();
    $token = secToken($user);
    $user->forceFill(['is_active' => false])->save();
    $child = fixtureChild();
    $branch = Branch::factory()->create();

    $this->withToken($token)
        ->postJson('/api/v1/cases', secCasePayload($child, $branch))
        ->assertUnauthorized()
        ->assertJsonPath('error.code', 'UNAUTHENTICATED');
});

it('POST /cases: unauthenticated gets 401', function () {
    $child = fixtureChild();
    $branch = Branch::factory()->create();

    $this->postJson('/api/v1/cases', secCasePayload($child, $branch))
        ->assertUnauthorized()
        ->assertJsonPath('error.code', 'UNAUTHENTICATED');
});

// ---------------------------------------------------------------------------
// GET /api/v1/cases  — specialist list scope
// ---------------------------------------------------------------------------

it('GET /cases: SUPER_ADMIN sees all cases without name fields', function () {
    $admin = secCoAdmin();
    [$specUser, $spec] = secSpecialistUser('list-admin');
    $assigned = CaseFile::factory()->assignedTo($spec, $admin)->create();
    $unassigned = fixtureCase();

    $response = $this->withToken(secToken(secSuperAdmin()))
        ->getJson('/api/v1/cases')
        ->assertOk();

    expect(array_column($response->json('data'), 'id'))
        ->toEqualCanonicalizing([$assigned->id, $unassigned->id]);

    secAssertNoNames($response);
});

it('GET /cases: CO_ADMIN sees all cases without name fields', function () {
    $admin = secCoAdmin();
    [$specUser, $spec] = secSpecialistUser('list-co');
    $assigned = CaseFile::factory()->assignedTo($spec, $admin)->create();
    $unassigned = fixtureCase();

    $response = $this->withToken(secToken($admin))
        ->getJson('/api/v1/cases')
        ->assertOk();

    expect(array_column($response->json('data'), 'id'))
        ->toEqualCanonicalizing([$assigned->id, $unassigned->id]);

    secAssertNoNames($response);
});

it('GET /cases: CO_ADMIN with individual deny on cases.view_all gets 403', function () {
    $this->withToken(secToken(secCoAdminWithDeny('cases.view_all')))
        ->getJson('/api/v1/cases')
        ->assertForbidden()
        ->assertJsonPath('error.code', 'FORBIDDEN');
});

it('GET /cases: assigned SPECIALIST sees only their own cases without name fields', function () {
    $admin = secCoAdmin();
    [$user, $spec] = secSpecialistUser('list-assigned');
    [$foreignUser, $foreignSpec] = secSpecialistUser('list-foreign');

    $own = CaseFile::factory()->assignedTo($spec, $admin)->create();
    CaseFile::factory()->assignedTo($foreignSpec, $admin)->create();
    fixtureCase(); // unassigned

    $response = $this->withToken(secToken($user))
        ->getJson('/api/v1/cases')
        ->assertOk()
        ->assertJsonPath('meta.total', 1);

    expect(array_column($response->json('data'), 'id'))->toBe([$own->id]);
    secAssertNoNames($response);
});

it('GET /cases: SPECIALIST assigned to a foreign case sees an empty list', function () {
    $admin = secCoAdmin();
    [$user] = secSpecialistUser('list-foreign-only');
    [, $foreignSpec] = secSpecialistUser('list-foreign-owns');

    CaseFile::factory()->assignedTo($foreignSpec, $admin)->create();
    fixtureCase();

    $response = $this->withToken(secToken($user))
        ->getJson('/api/v1/cases')
        ->assertOk()
        ->assertJsonPath('meta.total', 0);

    expect($response->json('data'))->toBe([]);
});

it('GET /cases: SPECIALIST with no assigned cases sees an empty list', function () {
    fixtureCase(); // unassigned case; specialist has no assignment

    [$user] = secSpecialistUser('list-unassigned');

    $response = $this->withToken(secToken($user))
        ->getJson('/api/v1/cases')
        ->assertOk()
        ->assertJsonPath('meta.total', 0);

    expect($response->json('data'))->toBe([]);
});

it('GET /cases: PARENT gets 403', function () {
    $this->withToken(secToken(secParentUser()))
        ->getJson('/api/v1/cases')
        ->assertForbidden()
        ->assertJsonPath('error.code', 'FORBIDDEN');
});

it('GET /cases: RECEPTION gets 403', function () {
    $this->withToken(secToken(secReceptionUser()))
        ->getJson('/api/v1/cases')
        ->assertForbidden()
        ->assertJsonPath('error.code', 'FORBIDDEN');
});

it('GET /cases: inactive user gets 401', function () {
    $user = secCoAdmin();
    $token = secToken($user);
    $user->forceFill(['is_active' => false])->save();

    $this->withToken($token)
        ->getJson('/api/v1/cases')
        ->assertUnauthorized()
        ->assertJsonPath('error.code', 'UNAUTHENTICATED');
});

it('GET /cases: unauthenticated gets 401', function () {
    $this->getJson('/api/v1/cases')
        ->assertUnauthorized()
        ->assertJsonPath('error.code', 'UNAUTHENTICATED');
});

// ---------------------------------------------------------------------------
// GET /api/v1/cases/{case}  — specialist show scope
// ---------------------------------------------------------------------------

it('GET /cases/{case}: SUPER_ADMIN can show any case without name fields', function () {
    $case = fixtureCase();

    $response = $this->withToken(secToken(secSuperAdmin()))
        ->getJson('/api/v1/cases/'.$case->id)
        ->assertOk();

    secAssertNoNames($response);
});

it('GET /cases/{case}: CO_ADMIN can show any case without name fields', function () {
    $case = fixtureCase();

    $response = $this->withToken(secToken(secCoAdmin()))
        ->getJson('/api/v1/cases/'.$case->id)
        ->assertOk();

    secAssertNoNames($response);
});

it('GET /cases/{case}: CO_ADMIN with individual deny on cases.view_all gets 403', function () {
    $case = fixtureCase();

    $this->withToken(secToken(secCoAdminWithDeny('cases.view_all')))
        ->getJson('/api/v1/cases/'.$case->id)
        ->assertForbidden()
        ->assertJsonPath('error.code', 'FORBIDDEN');
});

it('GET /cases/{case}: assigned SPECIALIST can show their own case without name fields', function () {
    $admin = secCoAdmin();
    [$user, $spec] = secSpecialistUser('show-assigned');
    $case = CaseFile::factory()->assignedTo($spec, $admin)->create();

    $response = $this->withToken(secToken($user))
        ->getJson('/api/v1/cases/'.$case->id)
        ->assertOk()
        ->assertJsonPath('data.id', $case->id);

    secAssertNoNames($response);
});

it('GET /cases/{case}: SPECIALIST gets 404 on a case assigned to someone else', function () {
    $admin = secCoAdmin();
    [$user] = secSpecialistUser('show-foreign');
    [, $otherSpec] = secSpecialistUser('show-foreign-owns');
    $case = CaseFile::factory()->assignedTo($otherSpec, $admin)->create();

    $this->withToken(secToken($user))
        ->getJson('/api/v1/cases/'.$case->id)
        ->assertNotFound()
        ->assertJsonPath('error.code', 'NOT_FOUND');
});

it('GET /cases/{case}: SPECIALIST gets 404 on an unassigned case', function () {
    [$user] = secSpecialistUser('show-unassigned');
    $case = fixtureCase();

    $this->withToken(secToken($user))
        ->getJson('/api/v1/cases/'.$case->id)
        ->assertNotFound()
        ->assertJsonPath('error.code', 'NOT_FOUND');
});

it('GET /cases/{case}: PARENT gets 403', function () {
    $case = fixtureCase();

    $this->withToken(secToken(secParentUser()))
        ->getJson('/api/v1/cases/'.$case->id)
        ->assertForbidden()
        ->assertJsonPath('error.code', 'FORBIDDEN');
});

it('GET /cases/{case}: RECEPTION gets 403', function () {
    $case = fixtureCase();

    $this->withToken(secToken(secReceptionUser()))
        ->getJson('/api/v1/cases/'.$case->id)
        ->assertForbidden()
        ->assertJsonPath('error.code', 'FORBIDDEN');
});

it('GET /cases/{case}: inactive user gets 401', function () {
    $user = secCoAdmin();
    $token = secToken($user);
    $user->forceFill(['is_active' => false])->save();
    $case = fixtureCase();

    $this->withToken($token)
        ->getJson('/api/v1/cases/'.$case->id)
        ->assertUnauthorized()
        ->assertJsonPath('error.code', 'UNAUTHENTICATED');
});

it('GET /cases/{case}: unauthenticated gets 401', function () {
    $case = fixtureCase();

    $this->getJson('/api/v1/cases/'.$case->id)
        ->assertUnauthorized()
        ->assertJsonPath('error.code', 'UNAUTHENTICATED');
});

// ---------------------------------------------------------------------------
// PATCH /api/v1/cases/{case}
// ---------------------------------------------------------------------------

it('PATCH /cases/{case}: SUPER_ADMIN can update branch without name fields', function () {
    $case = fixtureCase();
    $newBranch = Branch::factory()->create();

    $response = $this->withToken(secToken(secSuperAdmin()))
        ->patchJson('/api/v1/cases/'.$case->id, ['branch_id' => $newBranch->id])
        ->assertOk();

    secAssertNoNames($response);
});

it('PATCH /cases/{case}: CO_ADMIN can update branch without name fields', function () {
    $case = fixtureCase();
    $newBranch = Branch::factory()->create();

    $response = $this->withToken(secToken(secCoAdmin()))
        ->patchJson('/api/v1/cases/'.$case->id, ['branch_id' => $newBranch->id])
        ->assertOk();

    secAssertNoNames($response);
});

it('PATCH /cases/{case}: CO_ADMIN with individual deny on cases.update gets 403', function () {
    $case = fixtureCase();
    $newBranch = Branch::factory()->create();

    $this->withToken(secToken(secCoAdminWithDeny('cases.update')))
        ->patchJson('/api/v1/cases/'.$case->id, ['branch_id' => $newBranch->id])
        ->assertForbidden()
        ->assertJsonPath('error.code', 'FORBIDDEN');
});

it('PATCH /cases/{case}: SPECIALIST (assigned) gets 403', function () {
    $admin = secCoAdmin();
    [$user, $spec] = secSpecialistUser('patch-assigned');
    $case = CaseFile::factory()->assignedTo($spec, $admin)->create();
    $newBranch = Branch::factory()->create();

    $this->withToken(secToken($user))
        ->patchJson('/api/v1/cases/'.$case->id, ['branch_id' => $newBranch->id])
        ->assertForbidden()
        ->assertJsonPath('error.code', 'FORBIDDEN');
});

it('PATCH /cases/{case}: SPECIALIST (foreign) gets 403', function () {
    [$user] = secSpecialistUser('patch-foreign');
    $case = fixtureCase();
    $newBranch = Branch::factory()->create();

    $this->withToken(secToken($user))
        ->patchJson('/api/v1/cases/'.$case->id, ['branch_id' => $newBranch->id])
        ->assertForbidden()
        ->assertJsonPath('error.code', 'FORBIDDEN');
});

it('PATCH /cases/{case}: SPECIALIST (unassigned) gets 403', function () {
    [$user] = secSpecialistUser('patch-unassigned');
    $case = fixtureCase();
    $newBranch = Branch::factory()->create();

    $this->withToken(secToken($user))
        ->patchJson('/api/v1/cases/'.$case->id, ['branch_id' => $newBranch->id])
        ->assertForbidden()
        ->assertJsonPath('error.code', 'FORBIDDEN');
});

it('PATCH /cases/{case}: PARENT gets 403', function () {
    $case = fixtureCase();
    $newBranch = Branch::factory()->create();

    $this->withToken(secToken(secParentUser()))
        ->patchJson('/api/v1/cases/'.$case->id, ['branch_id' => $newBranch->id])
        ->assertForbidden()
        ->assertJsonPath('error.code', 'FORBIDDEN');
});

it('PATCH /cases/{case}: RECEPTION gets 403', function () {
    $case = fixtureCase();
    $newBranch = Branch::factory()->create();

    $this->withToken(secToken(secReceptionUser()))
        ->patchJson('/api/v1/cases/'.$case->id, ['branch_id' => $newBranch->id])
        ->assertForbidden()
        ->assertJsonPath('error.code', 'FORBIDDEN');
});

it('PATCH /cases/{case}: inactive user gets 401', function () {
    $user = secCoAdmin();
    $token = secToken($user);
    $user->forceFill(['is_active' => false])->save();
    $case = fixtureCase();
    $newBranch = Branch::factory()->create();

    $this->withToken($token)
        ->patchJson('/api/v1/cases/'.$case->id, ['branch_id' => $newBranch->id])
        ->assertUnauthorized()
        ->assertJsonPath('error.code', 'UNAUTHENTICATED');
});

it('PATCH /cases/{case}: unauthenticated gets 401', function () {
    $case = fixtureCase();
    $newBranch = Branch::factory()->create();

    $this->patchJson('/api/v1/cases/'.$case->id, ['branch_id' => $newBranch->id])
        ->assertUnauthorized()
        ->assertJsonPath('error.code', 'UNAUTHENTICATED');
});

// ---------------------------------------------------------------------------
// POST /api/v1/cases/{case}/assign-specialist
// ---------------------------------------------------------------------------

it('POST /cases/{case}/assign-specialist: SUPER_ADMIN can assign', function () {
    $case = fixtureCase();
    $spec = fixtureSpecialist();

    $response = $this->withToken(secToken(secSuperAdmin()))
        ->postJson('/api/v1/cases/'.$case->id.'/assign-specialist', [
            'specialist_id' => $spec->id,
        ])
        ->assertOk();

    secAssertNoNames($response);
});

it('POST /cases/{case}/assign-specialist: CO_ADMIN can assign', function () {
    $case = fixtureCase();
    $spec = fixtureSpecialist();

    $response = $this->withToken(secToken(secCoAdmin()))
        ->postJson('/api/v1/cases/'.$case->id.'/assign-specialist', [
            'specialist_id' => $spec->id,
        ])
        ->assertOk();

    secAssertNoNames($response);
});

it('POST /cases/{case}/assign-specialist: CO_ADMIN with individual deny on cases.assign_specialist gets 403', function () {
    $case = fixtureCase();
    $spec = fixtureSpecialist();

    $this->withToken(secToken(secCoAdminWithDeny('cases.assign_specialist')))
        ->postJson('/api/v1/cases/'.$case->id.'/assign-specialist', [
            'specialist_id' => $spec->id,
        ])
        ->assertForbidden()
        ->assertJsonPath('error.code', 'FORBIDDEN');
});

it('POST /cases/{case}/assign-specialist: assigned SPECIALIST gets 403', function () {
    $admin = secCoAdmin();
    [$user, $spec] = secSpecialistUser('assign-assigned');
    $case = CaseFile::factory()->assignedTo($spec, $admin)->create();
    $otherSpec = fixtureSpecialist();

    $this->withToken(secToken($user))
        ->postJson('/api/v1/cases/'.$case->id.'/assign-specialist', [
            'specialist_id' => $otherSpec->id,
        ])
        ->assertForbidden()
        ->assertJsonPath('error.code', 'FORBIDDEN');
});

it('POST /cases/{case}/assign-specialist: foreign SPECIALIST gets 403', function () {
    [$user] = secSpecialistUser('assign-foreign');
    $case = fixtureCase();
    $spec = fixtureSpecialist();

    $this->withToken(secToken($user))
        ->postJson('/api/v1/cases/'.$case->id.'/assign-specialist', [
            'specialist_id' => $spec->id,
        ])
        ->assertForbidden()
        ->assertJsonPath('error.code', 'FORBIDDEN');
});

it('POST /cases/{case}/assign-specialist: unassigned SPECIALIST gets 403', function () {
    [$user] = secSpecialistUser('assign-unassigned');
    $case = fixtureCase();
    $spec = fixtureSpecialist();

    $this->withToken(secToken($user))
        ->postJson('/api/v1/cases/'.$case->id.'/assign-specialist', [
            'specialist_id' => $spec->id,
        ])
        ->assertForbidden()
        ->assertJsonPath('error.code', 'FORBIDDEN');
});

it('POST /cases/{case}/assign-specialist: PARENT gets 403', function () {
    $case = fixtureCase();
    $spec = fixtureSpecialist();

    $this->withToken(secToken(secParentUser()))
        ->postJson('/api/v1/cases/'.$case->id.'/assign-specialist', [
            'specialist_id' => $spec->id,
        ])
        ->assertForbidden()
        ->assertJsonPath('error.code', 'FORBIDDEN');
});

it('POST /cases/{case}/assign-specialist: RECEPTION gets 403', function () {
    $case = fixtureCase();
    $spec = fixtureSpecialist();

    $this->withToken(secToken(secReceptionUser()))
        ->postJson('/api/v1/cases/'.$case->id.'/assign-specialist', [
            'specialist_id' => $spec->id,
        ])
        ->assertForbidden()
        ->assertJsonPath('error.code', 'FORBIDDEN');
});

it('POST /cases/{case}/assign-specialist: inactive user gets 401', function () {
    $user = secCoAdmin();
    $token = secToken($user);
    $user->forceFill(['is_active' => false])->save();
    $case = fixtureCase();
    $spec = fixtureSpecialist();

    $this->withToken($token)
        ->postJson('/api/v1/cases/'.$case->id.'/assign-specialist', [
            'specialist_id' => $spec->id,
        ])
        ->assertUnauthorized()
        ->assertJsonPath('error.code', 'UNAUTHENTICATED');
});

it('POST /cases/{case}/assign-specialist: unauthenticated gets 401', function () {
    $case = fixtureCase();
    $spec = fixtureSpecialist();

    $this->postJson('/api/v1/cases/'.$case->id.'/assign-specialist', [
        'specialist_id' => $spec->id,
    ])
        ->assertUnauthorized()
        ->assertJsonPath('error.code', 'UNAUTHENTICATED');
});
