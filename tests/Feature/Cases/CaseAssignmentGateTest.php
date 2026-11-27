<?php

use App\Exceptions\CaseAssignmentException;
use App\Models\Branch;
use App\Models\CaseFile;
use App\Models\Role;
use App\Models\User;
use App\Support\ApiResponse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;

uses(RefreshDatabase::class);

function d214AssignedCase(User $actor): CaseFile
{
    return CaseFile::factory()->assignedTo(fixtureSpecialist(), $actor)->create([
        'child_id' => fixtureChild()->id,
        'branch_id' => Branch::factory()->create()->id,
    ]);
}

it('rejects an unassigned case with CASE_NOT_ASSIGNED', function () {
    $case = fixtureCase();

    expect($case->isAssigned())->toBeFalse();

    try {
        $case->requireAssigned();

        $this->fail('Expected requireAssigned() to throw for an unassigned case.');
    } catch (CaseAssignmentException $exception) {
        expect($exception->errorCode)->toBe(CaseAssignmentException::NOT_ASSIGNED)
            ->and($exception->errorCode)->toBe('CASE_NOT_ASSIGNED');
    }
});

it('passes an assigned case', function () {
    $actor = fixtureUser(fixtureRole(Role::CO_ADMIN, 80));
    $case = d214AssignedCase($actor);

    expect($case->isAssigned())->toBeTrue();

    $case->requireAssigned();

    expect($case->specialist_id)->not->toBeNull();
});

it('never uses status as the assignment gate', function () {
    $actor = fixtureUser(fixtureRole(Role::CO_ADMIN, 80));

    $statusOnly = fixtureCase();
    $statusOnly->forceFill(['status' => 'in_progress'])->save();

    expect(fn () => $statusOnly->requireAssigned())
        ->toThrow(CaseAssignmentException::class, 'Case must be assigned to a specialist before clinical work.');

    $assigned = d214AssignedCase($actor);
    $assigned->forceFill(['status' => null])->save();

    $assigned->requireAssigned();

    expect($assigned->status)->toBeNull()
        ->and($assigned->isAssigned())->toBeTrue();
});

it('maps the gate to a 422 CASE_NOT_ASSIGNED api response', function () {
    Route::middleware('auth:api')->get('/api/v1/__test/assignment-gate/{case}', function (string $case) {
        CaseFile::findOrFail($case)->requireAssigned();

        return ApiResponse::success(['assigned' => true]);
    });

    $actor = fixtureUser(fixtureRole(Role::CO_ADMIN, 80));
    $token = $actor->createToken('d214-gate-token')->plainTextToken;

    $unassigned = fixtureCase();

    $this->withToken($token)
        ->getJson('/api/v1/__test/assignment-gate/'.$unassigned->id)
        ->assertUnprocessable()
        ->assertJsonPath('success', false)
        ->assertJsonPath('error.code', 'CASE_NOT_ASSIGNED');

    $assigned = d214AssignedCase($actor);

    $this->withToken($token)
        ->getJson('/api/v1/__test/assignment-gate/'.$assigned->id)
        ->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonPath('data.assigned', true);
});
