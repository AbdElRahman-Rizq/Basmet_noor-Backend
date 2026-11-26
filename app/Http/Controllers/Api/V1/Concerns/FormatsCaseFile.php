<?php

namespace App\Http\Controllers\Api\V1\Concerns;

use App\Models\CaseFile;

/**
 * Allow-listed case payload. Assignment fields are always present so clients
 * can distinguish "unassigned" from "not returned". No personal data.
 */
trait FormatsCaseFile
{
    /**
     * @return array<string, mixed>
     */
    private function caseFilePayload(CaseFile $case): array
    {
        return [
            'id' => $case->id,
            'child_id' => $case->child_id,
            'branch_id' => $case->branch_id,
            'specialist_id' => $case->specialist_id,
            'assigned_at' => $case->assigned_at?->toIso8601String(),
            'assigned_by_user_id' => $case->assigned_by_user_id,
            'status' => $case->status,
            'created_at' => $case->created_at?->toIso8601String(),
            'updated_at' => $case->updated_at?->toIso8601String(),
        ];
    }
}
