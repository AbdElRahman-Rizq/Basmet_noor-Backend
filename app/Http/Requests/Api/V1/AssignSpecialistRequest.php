<?php

namespace App\Http\Requests\Api\V1;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Validates specialist assignment (T-3.13 / D2.10).
 *
 * Only the target specialist is accepted from the client. The assignment
 * triple is server-controlled: `assigned_at` and `assigned_by_user_id` are
 * always derived from the request context (D-024, DATABASE_DESIGN.md §6.2).
 */
final class AssignSpecialistRequest extends FormRequest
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
            'specialist_id' => [
                'required',
                'uuid',
                Rule::exists('specialists', 'id')->whereNull('deleted_at'),
            ],

            'assigned_at' => ['prohibited'],
            'assigned_by_user_id' => ['prohibited'],
        ];
    }
}
