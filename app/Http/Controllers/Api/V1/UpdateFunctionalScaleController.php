<?php

namespace App\Http\Controllers\Api\V1;

use App\Audit\AuditLogger;
use App\Http\Controllers\Api\V1\Concerns\FormatsFunctionalScale;
use App\Http\Requests\Api\V1\UpdateFunctionalScaleRequest;
use App\Models\FunctionalScale;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

final class UpdateFunctionalScaleController
{
    use FormatsFunctionalScale;

    public function __invoke(
        UpdateFunctionalScaleRequest $request,
        FunctionalScale $scale,
        AuditLogger $audit,
    ): JsonResponse {
        $validated = $request->validated();
        $actor = $request->user();

        DB::transaction(function () use ($scale, $validated, $actor, $request, $audit): void {
            $scale->fill($validated);

            $changes = $scale->getDirty();

            if ($changes === []) {
                return;
            }

            $oldValues = [];
            $newValues = [];

            foreach (array_keys($changes) as $attribute) {
                $oldValues[$attribute] = $scale->getOriginal($attribute);
                $newValues[$attribute] = $scale->getAttribute($attribute);
            }

            $wasDeactivated = ($oldValues['is_active'] ?? null) === true
                && ($newValues['is_active'] ?? null) === false;

            $scale->save();

            $audit->log(
                actor: $actor,
                action: $wasDeactivated ? 'deactivated' : 'updated',
                entityName: 'functional_scales',
                recordId: $scale->id,
                oldValues: $oldValues,
                newValues: $newValues,
                request: $request,
            );
        });

        return ApiResponse::success(
            $this->functionalScalePayload($scale),
            'Functional scale updated successfully',
        );
    }
}
