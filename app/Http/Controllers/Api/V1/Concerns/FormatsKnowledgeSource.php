<?php

namespace App\Http\Controllers\Api\V1\Concerns;

use App\Models\KnowledgeSource;

/**
 * Shared allow-listed payload for knowledge source responses.
 */
trait FormatsKnowledgeSource
{
    /**
     * @return array<string, mixed>
     */
    private function knowledgeSourcePayload(KnowledgeSource $knowledgeSource): array
    {
        return [
            'id' => $knowledgeSource->id,
            'name' => $knowledgeSource->name,
            'is_active' => $knowledgeSource->is_active,
            'created_at' => $knowledgeSource->created_at?->toIso8601String(),
            'updated_at' => $knowledgeSource->updated_at?->toIso8601String(),
        ];
    }
}
