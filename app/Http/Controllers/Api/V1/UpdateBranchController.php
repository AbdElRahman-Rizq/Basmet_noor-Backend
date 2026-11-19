<?php

namespace App\Http\Controllers\Api\V1;

use App\Audit\AuditLogger;
use App\Http\Controllers\Api\V1\Concerns\FormatsBranch;
use App\Http\Requests\Api\V1\UpdateBranchRequest;
use App\Models\Branch;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

final class UpdateBranchController
{
    use FormatsBranch;

    public function __invoke(UpdateBranchRequest $request, Branch $branch, AuditLogger $audit): JsonResponse
    {
        $validated = $request->validated();
        $actor = $request->user();

        DB::transaction(function () use ($branch, $validated, $actor, $request, $audit): void {
            $branch->fill($validated);

            $changes = $branch->getDirty();

            if ($changes === []) {
                return;
            }

            $oldValues = [];
            $newValues = [];

            foreach (array_keys($changes) as $attribute) {
                $oldValues[$attribute] = $branch->getOriginal($attribute);
                $newValues[$attribute] = $changes[$attribute];
            }

            $branch->save();

            $audit->log(
                actor: $actor,
                action: 'updated',
                entityName: 'branches',
                recordId: $branch->id,
                oldValues: $oldValues,
                newValues: $newValues,
                request: $request,
            );
        });

        return ApiResponse::success(
            $this->branchPayload($branch),
            'Branch updated successfully',
        );
    }
}
