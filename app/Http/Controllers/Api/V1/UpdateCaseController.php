<?php

namespace App\Http\Controllers\Api\V1;

use App\Audit\AuditLogger;
use App\Http\Controllers\Api\V1\Concerns\FormatsCaseFile;
use App\Http\Requests\Api\V1\UpdateCaseRequest;
use App\Models\CaseFile;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

/**
 * Administrative case update (T-3.12 follow-up).
 *
 * Only `branch_id` is accepted (see UpdateCaseRequest). A request that changes
 * nothing still returns 200 but writes no audit row, matching the branch
 * update convention. Assignment and status are out of scope (D-024/D-054).
 */
final class UpdateCaseController
{
    use FormatsCaseFile;

    public function __invoke(UpdateCaseRequest $request, CaseFile $case, AuditLogger $audit): JsonResponse
    {
        $validated = $request->validated();
        $actor = $request->user();

        DB::transaction(function () use ($case, $validated, $actor, $request, $audit): void {
            $case->fill($validated);

            $changes = $case->getDirty();

            if ($changes === []) {
                return;
            }

            $oldValues = [];
            $newValues = [];

            foreach (array_keys($changes) as $attribute) {
                $oldValues[$attribute] = $case->getOriginal($attribute);
                $newValues[$attribute] = $changes[$attribute];
            }

            $case->save();

            $audit->log(
                actor: $actor,
                action: 'case.updated',
                entityName: 'cases',
                recordId: $case->id,
                oldValues: $oldValues,
                newValues: $newValues,
                request: $request,
            );
        });

        return ApiResponse::success(
            $this->caseFilePayload($case),
            'Case updated successfully',
        );
    }
}
