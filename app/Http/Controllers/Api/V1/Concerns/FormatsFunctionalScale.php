<?php

namespace App\Http\Controllers\Api\V1\Concerns;

use App\Models\FunctionalScale;

trait FormatsFunctionalScale
{
    /**
     * @return array<string, mixed>
     */
    protected function functionalScalePayload(FunctionalScale $scale): array
    {
        return [
            'id' => $scale->id,
            'name' => $scale->name,
            'description' => $scale->description,
            'display_order' => $scale->display_order,
            'is_active' => $scale->is_active,
            'created_at' => $scale->created_at?->toIso8601String(),
            'updated_at' => $scale->updated_at?->toIso8601String(),
        ];
    }
}
