<?php

namespace App\Http\Controllers\Api\V1\Concerns;

use App\Models\ConsentType;

/**
 * Shared allow-listed payload for consent type responses.
 */
trait FormatsConsentType
{
    /**
     * @return array<string, mixed>
     */
    private function consentTypePayload(ConsentType $consentType): array
    {
        return [
            'id' => $consentType->id,
            'name' => $consentType->name,
            'description' => $consentType->description,
            'is_required' => $consentType->is_required,
            'display_order' => $consentType->display_order,
            'is_active' => $consentType->is_active,
            'created_at' => $consentType->created_at?->toIso8601String(),
            'updated_at' => $consentType->updated_at?->toIso8601String(),
        ];
    }
}
