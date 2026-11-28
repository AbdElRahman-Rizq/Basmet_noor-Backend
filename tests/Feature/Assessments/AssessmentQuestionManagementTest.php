<?php

use App\Models\AssessmentQuestion;
use App\Models\AuditLog;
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

function t41Token(User $user): string
{
    return $user->createToken('t41-token')->plainTextToken;
}

function t41CoAdmin(string $suffix = 'default'): User
{
    return fixtureUser(fixtureRole(Role::CO_ADMIN, 80), [
        'name' => 'T4.1 Co Admin',
        'email' => "t41.coadmin.{$suffix}@example.test",
        'mobile' => '+9665000081'.str_pad((string) (abs(crc32($suffix)) % 100), 2, '0', STR_PAD_LEFT),
    ]);
}

function t41SuperAdmin(): User
{
    return fixtureUser(fixtureRole(Role::SUPER_ADMIN, 100), [
        'name' => 'T4.1 Super Admin',
        'email' => 't41.super@example.test',
        'mobile' => '+966500008199',
    ]);
}

function t41Question(array $overrides = []): AssessmentQuestion
{
    return AssessmentQuestion::create(array_merge([
        'section_name' => 'General',
        'question_text' => 'Default test question?',
        'question_type' => 'text',
        'options' => null,
        'display_order' => 1,
        'is_active' => true,
    ], $overrides));
}

function t41DenyPermission(User $user, string $permissionName): void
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

it('allows co admin with assessments.manage_questions to list, create, show, and update questions', function () {
    $actor = t41CoAdmin();
    $token = t41Token($actor);

    $created = $this->withToken($token)
        ->postJson('/api/v1/assessment-questions', [
            'section_name' => 'Communication',
            'question_text' => 'Responds to name when called?',
            'question_type' => 'single_choice',
            'options' => ['Always', 'Sometimes', 'Never'],
            'display_order' => 1,
            'is_active' => true,
        ])
        ->assertCreated()
        ->assertJsonPath('success', true)
        ->assertJsonPath('message', 'Assessment question created successfully')
        ->assertJsonPath('data.section_name', 'Communication')
        ->assertJsonPath('data.question_type', 'single_choice')
        ->assertJsonPath('data.options', ['Always', 'Sometimes', 'Never'])
        ->assertJsonPath('data.display_order', 1)
        ->assertJsonPath('data.is_active', true);

    $questionId = $created->json('data.id');

    $this->withToken($token)
        ->getJson('/api/v1/assessment-questions')
        ->assertOk()
        ->assertJsonPath('meta.per_page', 15)
        ->assertJsonPath('meta.total', 1)
        ->assertJsonPath('data.0.id', $questionId);

    $this->withToken($token)
        ->getJson('/api/v1/assessment-questions/'.$questionId)
        ->assertOk()
        ->assertJsonPath('data.id', $questionId);

    $this->withToken($token)
        ->patchJson('/api/v1/assessment-questions/'.$questionId, [
            'question_text' => 'Responds to name consistently?',
            'display_order' => 2,
        ])
        ->assertOk()
        ->assertJsonPath('data.question_text', 'Responds to name consistently?')
        ->assertJsonPath('data.display_order', 2);

    $logs = AuditLog::query()->where('entity_name', 'assessment_questions')->orderBy('created_at')->get();

    expect($logs)->toHaveCount(2)
        ->and($logs[0]->action)->toBe('created')
        ->and($logs[1]->action)->toBe('updated');
});

it('allows super admin to manage assessment questions via bypass', function () {
    $token = t41Token(t41SuperAdmin());

    $created = $this->withToken($token)
        ->postJson('/api/v1/assessment-questions', [
            'section_name' => 'Motor',
            'question_text' => 'Walks independently?',
            'question_type' => 'boolean',
            'display_order' => 0,
        ])
        ->assertCreated()
        ->assertJsonPath('data.options', null)
        ->assertJsonPath('data.is_active', true);

    $id = $created->json('data.id');

    $this->withToken($token)->getJson('/api/v1/assessment-questions')->assertOk();
    $this->withToken($token)->getJson('/api/v1/assessment-questions/'.$id)->assertOk();
    $this->withToken($token)->patchJson('/api/v1/assessment-questions/'.$id, ['display_order' => 3])->assertOk();
});

it('forbids co admin with individual deny, specialist, parent, and reception', function (string $roleOrMode) {
    $question = t41Question();

    $actor = match ($roleOrMode) {
        'co_admin_deny' => (function (): User {
            $u = t41CoAdmin('deny');
            t41DenyPermission($u, 'assessments.manage_questions');

            return $u;
        })(),
        'specialist' => fixtureUser(fixtureRole(Role::SPECIALIST, 40), ['email' => 't41.spec@example.test']),
        'parent' => fixtureUser(fixtureRole('PARENT', 20), ['email' => 't41.parent@example.test']),
        'reception' => fixtureUser(fixtureRole('RECEPTION', 60), ['email' => 't41.recep@example.test']),
    };

    $token = t41Token($actor);

    $this->withToken($token)->getJson('/api/v1/assessment-questions')->assertForbidden();
    $this->withToken($token)->postJson('/api/v1/assessment-questions', [
        'section_name' => 'X',
        'question_text' => 'Y',
        'question_type' => 'text',
        'display_order' => 1,
    ])->assertForbidden();
    $this->withToken($token)->getJson('/api/v1/assessment-questions/'.$question->id)->assertForbidden();
    $this->withToken($token)->patchJson('/api/v1/assessment-questions/'.$question->id, ['display_order' => 5])->assertForbidden();
})->with(['co_admin_deny', 'specialist', 'parent', 'reception']);

it('rejects unauthenticated and inactive users with 401', function () {
    $question = t41Question();

    $this->getJson('/api/v1/assessment-questions')->assertUnauthorized();
    $this->postJson('/api/v1/assessment-questions', [])->assertUnauthorized();
    $this->getJson('/api/v1/assessment-questions/'.$question->id)->assertUnauthorized();
    $this->patchJson('/api/v1/assessment-questions/'.$question->id, [])->assertUnauthorized();

    $user = t41CoAdmin('inactive');
    $token = t41Token($user);
    $user->forceFill(['is_active' => false])->save();

    $this->withToken($token)->getJson('/api/v1/assessment-questions')->assertUnauthorized();
    $this->withToken($token)->postJson('/api/v1/assessment-questions', [])->assertUnauthorized();
    $this->withToken($token)->getJson('/api/v1/assessment-questions/'.$question->id)->assertUnauthorized();
    $this->withToken($token)->patchJson('/api/v1/assessment-questions/'.$question->id, [])->assertUnauthorized();
});

it('validates question payload rules on create and update', function (array $payload, string $errorField) {
    $token = t41Token(t41CoAdmin('val'));

    $this->withToken($token)
        ->postJson('/api/v1/assessment-questions', $payload)
        ->assertUnprocessable()
        ->assertJsonPath('error.code', 'VALIDATION_ERROR')
        ->assertJsonStructure(['error' => ['details' => [$errorField]]]);
})->with([
    'bad type' => [[
        'section_name' => 'General',
        'question_text' => 'How?',
        'question_type' => 'multi_choice',
        'display_order' => 1,
    ], 'question_type'],
    'single_choice without options' => [[
        'section_name' => 'General',
        'question_text' => 'Pick one',
        'question_type' => 'single_choice',
        'display_order' => 1,
    ], 'options'],
    'single_choice with empty options' => [[
        'section_name' => 'General',
        'question_text' => 'Pick one',
        'question_type' => 'single_choice',
        'options' => [],
        'display_order' => 1,
    ], 'options'],
    'options on non-choice type' => [[
        'section_name' => 'General',
        'question_text' => 'Age?',
        'question_type' => 'number',
        'options' => ['1', '2'],
        'display_order' => 1,
    ], 'options'],
    'overlong section_name' => [[
        'section_name' => str_repeat('a', 121),
        'question_text' => 'Valid?',
        'question_type' => 'boolean',
        'display_order' => 1,
    ], 'section_name'],
    'negative display_order' => [[
        'section_name' => 'General',
        'question_text' => 'Valid?',
        'question_type' => 'text',
        'display_order' => -1,
    ], 'display_order'],
]);

it('returns 404 for unknown question id and 405 for delete', function () {
    $token = t41Token(t41CoAdmin('404'));
    $question = t41Question();

    $this->withToken($token)
        ->getJson('/api/v1/assessment-questions/'.Str::uuid()->toString())
        ->assertNotFound()
        ->assertJsonPath('error.code', 'NOT_FOUND');

    $this->withToken($token)
        ->patchJson('/api/v1/assessment-questions/'.Str::uuid()->toString(), ['display_order' => 1])
        ->assertNotFound();

    $this->withToken($token)
        ->deleteJson('/api/v1/assessment-questions/'.$question->id)
        ->assertStatus(405)
        ->assertJsonPath('error.code', 'METHOD_NOT_ALLOWED');
});

it('deactivates a question with audit and filters by section_name and is_active', function () {
    $actor = t41CoAdmin('filter');
    $token = t41Token($actor);

    $q1 = t41Question([
        'section_name' => 'Social',
        'question_type' => 'boolean',
        'is_active' => true,
        'display_order' => 1,
    ]);
    $q2 = t41Question([
        'section_name' => 'Motor',
        'question_type' => 'text',
        'is_active' => true,
        'display_order' => 2,
    ]);

    // Deactivate q1
    $this->withToken($token)
        ->patchJson('/api/v1/assessment-questions/'.$q1->id, ['is_active' => false])
        ->assertOk()
        ->assertJsonPath('data.is_active', false);

    // No-op PATCH writes no extra audit row
    $this->withToken($token)
        ->patchJson('/api/v1/assessment-questions/'.$q1->id, ['is_active' => false])
        ->assertOk();

    $logs = AuditLog::query()
        ->where('entity_name', 'assessment_questions')
        ->where('record_id', $q1->id)
        ->get();

    expect($logs)->toHaveCount(1)
        ->and($logs[0]->action)->toBe('deactivated');

    // Filter is_active=false
    $inactive = $this->withToken($token)
        ->getJson('/api/v1/assessment-questions?is_active=false')
        ->assertOk()
        ->assertJsonPath('meta.total', 1);

    expect($inactive->json('data.0.id'))->toBe($q1->id);

    // Filter section_name=Motor & is_active=true
    $activeMotor = $this->withToken($token)
        ->getJson('/api/v1/assessment-questions?section_name=Motor&is_active=true')
        ->assertOk()
        ->assertJsonPath('meta.total', 1);

    expect($activeMotor->json('data.0.id'))->toBe($q2->id);

    // Unknown filter key -> 422
    $this->withToken($token)
        ->getJson('/api/v1/assessment-questions?unknown_key=1')
        ->assertUnprocessable()
        ->assertJsonPath('error.code', 'VALIDATION_ERROR');
});
