<?php

namespace App\Http\Controllers\Api\V1\Concerns;

use App\Models\Branch;

/**
 * Shared allow-listed payload for branch responses.
 */
trait FormatsBranch
{
    /**
     * @return array<string, mixed>
     */
    private function branchPayload(Branch $branch): array
    {
        return [
            'id' => $branch->id,
            'name' => $branch->name,
            'is_active' => $branch->is_active,
            'created_at' => $branch->created_at?->toIso8601String(),
            'updated_at' => $branch->updated_at?->toIso8601String(),
        ];
    }
}
