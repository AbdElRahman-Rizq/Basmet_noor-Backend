<?php

namespace App\Http\Requests\Api\V1;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Validates administrative case creation.
 *
 * A case is always created unassigned (D-024): the assignment triple and the
 * status are server-controlled and therefore prohibited in the request.
 */
final class CreateCaseRequest extends FormRequest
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
            'child_id' => [
                'required',
                'uuid',
                Rule::exists('children', 'id')->whereNull('deleted_at'),
            ],
            'branch_id' => [
                'required',
                'uuid',
                Rule::exists('branches', 'id')->whereNull('deleted_at'),
            ],

            // Assignment and status are not part of T-3.12.
            'id' => ['prohibited'],
            'specialist_id' => ['prohibited'],
            'status' => ['prohibited'],
            'assigned_at' => ['prohibited'],
            'assigned_by_user_id' => ['prohibited'],
        ];
    }
}
