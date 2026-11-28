<?php

namespace App\Http\Controllers\Api\V1;

use App\Audit\AuditLogger;
use App\Http\Controllers\Api\V1\Concerns\FormatsReinforcerCatalog;
use App\Http\Requests\Api\V1\CreateReinforcerRequest;
use App\Models\ReinforcerCatalog;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

final class CreateReinforcerController
{
    use FormatsReinforcerCatalog;

    public function __invoke(CreateReinforcerRequest $request, AuditLogger $audit): JsonResponse
    {
        $validated = $request->validated();
        $actor = $request->user();

        $reinforcer = DB::transaction(function () use ($validated, $actor, $request, $audit): ReinforcerCatalog {
            $reinforcer = ReinforcerCatalog::create([
                'category' => $validated['category'],
                'name' => $validated['name'],
                'display_order' => (int) $validated['display_order'],
                'is_active' => $validated['is_active'] ?? true,
            ]);

            $audit->log(
                actor: $actor,
                action: 'created',
                entityName: 'reinforcer_catalog',
                recordId: $reinforcer->id,
                newValues: [
                    'category' => $reinforcer->category,
                    'name' => $reinforcer->name,
                    'display_order' => $reinforcer->display_order,
                    'is_active' => $reinforcer->is_active,
                ],
                request: $request,
            );

            return $reinforcer;
        });

        return ApiResponse::success(
            $this->reinforcerPayload($reinforcer),
            'Reinforcer created successfully',
            status: 201,
        );
    }
}
