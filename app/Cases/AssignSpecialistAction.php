<?php

namespace App\Cases;

use App\Audit\AuditLogger;
use App\Exceptions\CaseAssignmentException;
use App\Models\CaseFile;
use App\Models\Role;
use App\Models\Specialist;
use App\Models\User;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Assigns a specialist to an unassigned case (T-3.13 / D2.10).
 *
 * Only the first assignment is supported. Reassignment is explicitly out of
 * scope (D-054) and is rejected with CASE_ALREADY_ASSIGNED. The case row is
 * locked so two concurrent requests cannot both pass the unassigned check.
 *
 * The target must be a non-deleted specialists row whose user is an active,
 * non-deleted SPECIALIST. The assignment triple and one `case.assigned` audit
 * row are written in a single transaction.
 */
final class AssignSpecialistAction
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function execute(
        CaseFile $case,
        string $specialistId,
        User $actor,
        ?Request $request = null,
    ): CaseFile {
        return DB::transaction(function () use ($case, $specialistId, $actor, $request): CaseFile {
            $locked = CaseFile::query()
                ->whereKey($case->getKey())
                ->lockForUpdate()
                ->first();

            if ($locked === null) {
                throw (new ModelNotFoundException)->setModel(CaseFile::class, [$case->getKey()]);
            }

            if ($locked->specialist_id !== null) {
                throw CaseAssignmentException::alreadyAssigned();
            }

            $specialist = Specialist::query()
                ->with('user.role')
                ->whereKey($specialistId)
                ->first();

            $specialistUser = $specialist?->user;

            if (
                $specialist === null
                || $specialistUser === null
                || $specialistUser->trashed()
                || ! $specialistUser->is_active
                || $specialistUser->role?->name !== Role::SPECIALIST
            ) {
                throw CaseAssignmentException::specialistNotEligible();
            }

            $locked->forceFill([
                'specialist_id' => $specialist->id,
                'assigned_at' => now(),
                'assigned_by_user_id' => $actor->id,
            ])->save();

            $locked->refresh();

            $this->audit->log(
                actor: $actor,
                action: 'case.assigned',
                entityName: 'cases',
                recordId: $locked->id,
                oldValues: [
                    'specialist_id' => null,
                    'assigned_at' => null,
                    'assigned_by_user_id' => null,
                ],
                newValues: [
                    'specialist_id' => $locked->specialist_id,
                    'assigned_at' => $locked->assigned_at?->toIso8601String(),
                    'assigned_by_user_id' => $locked->assigned_by_user_id,
                ],
                request: $request,
            );

            return $locked;
        });
    }
}
