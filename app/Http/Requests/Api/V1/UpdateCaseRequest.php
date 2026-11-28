<?php

namespace App\Http\Requests\Api\V1;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Validates the administrative case update (T-3.12 follow-up).
 *
 * Only the branch may be changed. The child, the assignment triple, and the
 * status are server-controlled: reassignment and status vocabulary are not
 * approved yet (D-054, P-05), so they are prohibited rather than ignored.
 */
final class UpdateCaseRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'branch_id' => [
                'sometimes',
                'required',
                'uuid',
                Rule::exists('branches', 'id')->whereNull('deleted_at'),
            ],

            'id' => ['prohibited'],
            'child_id' => ['prohibited'],
            'specialist_id' => ['prohibited'],
            'status' => ['prohibited'],
            'assigned_at' => ['prohibited'],
            'assigned_by_user_id' => ['prohibited'],
        ];
    }
}
