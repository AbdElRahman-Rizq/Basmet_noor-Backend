<?php

use App\Models\CaseFile;
use App\Models\Role;
use App\Models\Specialist;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(RoleSeeder::class);
    $this->seed(PermissionSeeder::class);
    $this->seed(RolePermissionSeeder::class);
});

function b5Token(User $user): string
{
    return $user->createToken('b5-specialists')->plainTextToken;
}

function b5Admin(string $suffix = 'default'): User
{
    return fixtureUser(fixtureRole(Role::CO_ADMIN, 80), [
        'name' => 'B5 Picker Admin',
        'email' => "b5.picker.{$suffix}@example.test",
    ]);
}

function b5Specialist(string $name, string $email): Specialist
{
    return fixtureSpecialist(fixtureUser(fixtureRole(Role::SPECIALIST, 40), [
        'name' => $name,
        'email' => $email,
    ]));
}

it('returns active eligible specialists ordered by name for a co admin', function () {
    $actor = b5Admin();

    $bilal = b5Specialist('Bilal Picker', 'b5.bilal@example.test');
    $aisha = b5Specialist('Aisha Picker', 'b5.aisha@example.test');
    $zainab = b5Specialist('Zainab Picker', 'b5.zainab@example.test');

    // Exact JSON: proves the payload is only { id, name } and leaks no PII.
    $this->withToken(b5Token($actor))
        ->getJson('/api/v1/specialists')
        ->assertOk()
        ->assertExactJson([
            'success' => true,
            'message' => 'Specialists retrieved successfully',
            'data' => [
                ['id' => $aisha->id, 'name' => 'Aisha Picker'],
                ['id' => $bilal->id, 'name' => 'Bilal Picker'],
                ['id' => $zainab->id, 'name' => 'Zainab Picker'],
            ],
            'meta' => null,
        ]);
});

it('forbids a specialist from listing the picker data', function () {
    $actor = fixtureUser(fixtureRole(Role::SPECIALIST, 40), [
        'name' => 'B5 Plain Specialist',
        'email' => 'b5.specialist.actor@example.test',
    ]);

    $this->withToken(b5Token($actor))
        ->getJson('/api/v1/specialists')
        ->assertForbidden()
        ->assertJsonPath('error.code', 'FORBIDDEN');
});

it('rejects an unauthenticated specialists request with the standard envelope', function () {
    $this->getJson('/api/v1/specialists')
        ->assertUnauthorized()
        ->assertJsonPath('error.code', 'UNAUTHENTICATED');
});

it('excludes inactive, soft-deleted and non-specialist accounts', function () {
    $actor = b5Admin('filters');

    $eligible = b5Specialist('Eligible Picker', 'b5.eligible@example.test');

    // Inactive user behind an otherwise valid specialist row.
    fixtureSpecialist(fixtureUser(fixtureRole(Role::SPECIALIST, 40), [
        'name' => 'Inactive Picker',
        'email' => 'b5.inactive@example.test',
        'is_active' => false,
    ]));

    // Active user, but the role is not SPECIALIST.
    fixtureSpecialist(fixtureUser(fixtureRole(Role::CO_ADMIN, 80), [
        'name' => 'Co Admin Picker',
        'email' => 'b5.coadmin.picker@example.test',
    ]));

    // Soft-deleted specialist row.
    b5Specialist('Deleted Row Picker', 'b5.deleted.row@example.test')->delete();

    // Soft-deleted user with a live specialist row.
    $trashedUser = fixtureUser(fixtureRole(Role::SPECIALIST, 40), [
        'name' => 'Deleted User Picker',
        'email' => 'b5.deleted.user@example.test',
    ]);
    fixtureSpecialist($trashedUser);
    $trashedUser->delete();

    $response = $this->withToken(b5Token($actor))
        ->getJson('/api/v1/specialists')
        ->assertOk();

    expect($response->json('data'))->toBe([
        ['id' => $eligible->id, 'name' => 'Eligible Picker'],
    ]);
});

it('returns only specialists the assign endpoint also accepts', function () {
    $actor = b5Admin('consistency');

    b5Specialist('First Assignable', 'b5.first@example.test');
    b5Specialist('Second Assignable', 'b5.second@example.test');

    // An ineligible row must never appear in the list.
    fixtureSpecialist(fixtureUser(fixtureRole(Role::SPECIALIST, 40), [
        'name' => 'Inactive Assignable',
        'email' => 'b5.inactive.assign@example.test',
        'is_active' => false,
    ]));

    $listed = $this->withToken(b5Token($actor))
        ->getJson('/api/v1/specialists')
        ->assertOk()
        ->json('data');

    expect($listed)->toHaveCount(2);

    foreach ($listed as $entry) {
        $case = fixtureCase();

        $this->withToken(b5Token($actor))
            ->postJson('/api/v1/cases/'.$case->id.'/assign-specialist', [
                'specialist_id' => $entry['id'],
            ])
            ->assertOk()
            ->assertJsonPath('data.specialist_id', $entry['id']);

        expect(CaseFile::findOrFail($case->id)->specialist_id)->toBe($entry['id']);
    }
});
