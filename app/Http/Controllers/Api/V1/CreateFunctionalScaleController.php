<?php

namespace App\Http\Controllers\Api\V1;

use App\Audit\AuditLogger;
use App\Http\Controllers\Api\V1\Concerns\FormatsFunctionalScale;
use App\Http\Requests\Api\V1\CreateFunctionalScaleRequest;
use App\Models\FunctionalScale;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

final class CreateFunctionalScaleController
{
    use FormatsFunctionalScale;

    public function __invoke(CreateFunctionalScaleRequest $request, AuditLogger $audit): JsonResponse
    {
        $validated = $request->validated();
        $actor = $request->user();

        $scale = DB::transaction(function () use ($validated, $actor, $request, $audit): FunctionalScale {
            $scale = FunctionalScale::create([
                'name' => $validated['name'],
                'description' => $validated['description'] ?? null,
                'display_order' => (int) $validated['display_order'],
                'is_active' => $validated['is_active'] ?? true,
            ]);

            $audit->log(
                actor: $actor,
                action: 'created',
                entityName: 'functional_scales',
                recordId: $scale->id,
                newValues: [
                    'name' => $scale->name,
                    'description' => $scale->description,
                    'display_order' => $scale->display_order,
                    'is_active' => $scale->is_active,
                ],
                request: $request,
            );

            return $scale;
        });

        return ApiResponse::success(
            $this->functionalScalePayload($scale),
            'Functional scale created successfully',
            status: 201,
        );
    }
}
