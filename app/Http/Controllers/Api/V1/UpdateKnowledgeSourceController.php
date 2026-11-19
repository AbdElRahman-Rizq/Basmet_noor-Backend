<?php

namespace App\Http\Controllers\Api\V1;

use App\Audit\AuditLogger;
use App\Http\Controllers\Api\V1\Concerns\FormatsKnowledgeSource;
use App\Http\Requests\Api\V1\UpdateKnowledgeSourceRequest;
use App\Models\KnowledgeSource;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

final class UpdateKnowledgeSourceController
{
    use FormatsKnowledgeSource;

    public function __invoke(
        UpdateKnowledgeSourceRequest $request,
        KnowledgeSource $knowledgeSource,
        AuditLogger $audit,
    ): JsonResponse {
        $validated = $request->validated();
        $actor = $request->user();

        DB::transaction(function () use ($knowledgeSource, $validated, $actor, $request, $audit): void {
            $knowledgeSource->fill($validated);

            $changes = $knowledgeSource->getDirty();

            if ($changes === []) {
                return;
            }

            $oldValues = [];
            $newValues = [];

            foreach (array_keys($changes) as $attribute) {
                $oldValues[$attribute] = $knowledgeSource->getOriginal($attribute);
                $newValues[$attribute] = $changes[$attribute];
            }

            $knowledgeSource->save();

            $audit->log(
                actor: $actor,
                action: 'updated',
                entityName: 'knowledge_sources',
                recordId: $knowledgeSource->id,
                oldValues: $oldValues,
                newValues: $newValues,
                request: $request,
            );
        });

        return ApiResponse::success(
            $this->knowledgeSourcePayload($knowledgeSource),
            'Knowledge source updated successfully',
        );
    }
}
