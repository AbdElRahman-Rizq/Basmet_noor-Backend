<?php

namespace App\Http\Controllers\Api\V1;

use App\Audit\AuditLogger;
use App\Http\Controllers\Api\V1\Concerns\FormatsReinforcerCatalog;
use App\Http\Requests\Api\V1\UpdateReinforcerRequest;
use App\Models\ReinforcerCatalog;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

final class UpdateReinforcerController
{
    use FormatsReinforcerCatalog;

    public function __invoke(
        UpdateReinforcerRequest $request,
        ReinforcerCatalog $reinforcer,
        AuditLogger $audit,
    ): JsonResponse {
        $validated = $request->validated();
        $actor = $request->user();

        DB::transaction(function () use ($reinforcer, $validated, $actor, $request, $audit): void {
            $reinforcer->fill($validated);

            $changes = $reinforcer->getDirty();

            if ($changes === []) {
                return;
            }

            $oldValues = [];
            $newValues = [];

            foreach (array_keys($changes) as $attribute) {
                $oldValues[$attribute] = $reinforcer->getOriginal($attribute);
                $newValues[$attribute] = $reinforcer->getAttribute($attribute);
            }

            $wasDeactivated = ($oldValues['is_active'] ?? null) === true
                && ($newValues['is_active'] ?? null) === false;

            $reinforcer->save();

            $audit->log(
                actor: $actor,
                action: $wasDeactivated ? 'deactivated' : 'updated',
                entityName: 'reinforcer_catalog',
                recordId: $reinforcer->id,
                oldValues: $oldValues,
                newValues: $newValues,
                request: $request,
            );
        });

        return ApiResponse::success(
            $this->reinforcerPayload($reinforcer),
            'Reinforcer updated successfully',
        );
    }
}
