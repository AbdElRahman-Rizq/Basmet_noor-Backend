<?php

namespace App\Http\Controllers\Api\V1\Concerns;

use App\Models\ReinforcerCatalog;

trait FormatsReinforcerCatalog
{
    /**
     * @return array<string, mixed>
     */
    protected function reinforcerPayload(ReinforcerCatalog $reinforcer): array
    {
        return [
            'id' => $reinforcer->id,
            'category' => $reinforcer->category,
            'name' => $reinforcer->name,
            'display_order' => $reinforcer->display_order,
            'is_active' => $reinforcer->is_active,
            'created_at' => $reinforcer->created_at?->toIso8601String(),
            'updated_at' => $reinforcer->updated_at?->toIso8601String(),
        ];
    }
}
