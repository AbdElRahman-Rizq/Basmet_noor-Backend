<?php

namespace App\Http\Controllers\Api\V1\Concerns;

use App\Models\Child;

/**
 * Allow-listed payloads for the admin child list/show endpoints (T-3.10).
 *
 * The list payload is a fixed subset of DATABASE_DESIGN.md §4.3; the detail
 * payload only adds the remaining approved columns. Names have no column and
 * are never part of any payload (D-007). Consents and raw rows are excluded.
 */
trait FormatsChildListing
{
    /**
     * @return array<string, mixed>
     */
    private function childListPayload(Child $child): array
    {
        return [
            'id' => $child->id,
            'child_code' => $child->child_code,
            'age' => $child->age,
            'nationality' => $child->nationality,
            'neighborhood' => $child->neighborhood,
            'knowledge_source_id' => $child->knowledge_source_id,
            'identity_verified' => $child->identity_verified,
            'created_at' => $child->created_at?->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function childDetailPayload(Child $child): array
    {
        return $this->childListPayload($child) + [
            'age_recorded_at' => $child->age_recorded_at?->toDateString(),
            'initial_problem' => $child->initial_problem,
            'parent_id' => $child->parent_id,
            'updated_at' => $child->updated_at?->toIso8601String(),
        ];
    }
}
