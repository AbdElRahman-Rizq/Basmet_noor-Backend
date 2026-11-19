<?php

namespace App\Http\Controllers\Api\V1;

use App\Audit\AuditLogger;
use App\Http\Controllers\Api\V1\Concerns\FormatsKnowledgeSource;
use App\Http\Requests\Api\V1\CreateKnowledgeSourceRequest;
use App\Models\KnowledgeSource;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

final class CreateKnowledgeSourceController
{
    use FormatsKnowledgeSource;

    public function __invoke(CreateKnowledgeSourceRequest $request, AuditLogger $audit): JsonResponse
    {
        $validated = $request->validated();
        $actor = $request->user();

        $source = DB::transaction(function () use ($validated, $actor, $request, $audit): KnowledgeSource {
            $source = KnowledgeSource::create([
                'name' => $validated['name'],
                'is_active' => $validated['is_active'] ?? true,
            ]);

            $audit->log(
                actor: $actor,
                action: 'created',
                entityName: 'knowledge_sources',
                recordId: $source->id,
                newValues: [
                    'name' => $source->name,
                    'is_active' => $source->is_active,
                ],
                request: $request,
            );

            return $source;
        });

        return ApiResponse::success(
            $this->knowledgeSourcePayload($source),
            'Knowledge source created successfully',
            status: 201,
        );
    }
}
