<?php

namespace App\Http\Controllers\Api\V1\Concerns;

use App\Models\Child;

/**
 * Shared allow-listed payload for child responses.
 *
 * The child name has no column and is never part of this payload. Consent
 * text snapshots are deliberately omitted: they are stored evidence, not
 * response data.
 */
trait FormatsChild
{
    /**
     * @return array<string, mixed>
     */
    private function childPayload(Child $child): array
    {
        $child->loadMissing('consents');

        return [
            'id' => $child->id,
            'parent_id' => $child->parent_id,
            'child_code' => $child->child_code,
            'sequence_number' => $child->sequence_number,
            'age' => $child->age,
            'age_recorded_at' => $child->age_recorded_at?->toDateString(),
            'nationality' => $child->nationality,
            'neighborhood' => $child->neighborhood,
            'initial_problem' => $child->initial_problem,
            'knowledge_source_id' => $child->knowledge_source_id,
            'identity_verified' => $child->identity_verified,
            'consents' => $child->consents
                ->sortBy('created_at')
                ->values()
                ->map(fn ($consent): array => [
                    'id' => $consent->id,
                    'consent_type_id' => $consent->consent_type_id,
                    'consent_version' => $consent->consent_version,
                    'accepted_at' => $consent->accepted_at?->toIso8601String(),
                    'accepted_by_user_id' => $consent->accepted_by_user_id,
                    'recorded_by_user_id' => $consent->recorded_by_user_id,
                    'created_at' => $consent->created_at?->toIso8601String(),
                ])
                ->all(),
            'created_at' => $child->created_at?->toIso8601String(),
            'updated_at' => $child->updated_at?->toIso8601String(),
        ];
    }
}
