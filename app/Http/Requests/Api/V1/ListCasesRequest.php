<?php

namespace App\Http\Requests\Api\V1;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Validates case list filters (T-3.12 admin reads).
 *
 * Only exact-match filters are accepted. Pagination keys are handled by the
 * controller; every other query key is rejected so typos cannot silently
 * broaden a result set.
 */
final class ListCasesRequest extends FormRequest
{
    /** @var list<string> */
    private const FILTERS = ['child_id', 'branch_id', 'specialist_id', 'unassigned'];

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
                'sometimes',
                'uuid',
                Rule::exists('children', 'id')->whereNull('deleted_at'),
            ],
            'branch_id' => [
                'sometimes',
                'uuid',
                Rule::exists('branches', 'id')->whereNull('deleted_at'),
            ],
            'specialist_id' => [
                'sometimes',
                'uuid',
                Rule::exists('specialists', 'id')->whereNull('deleted_at'),
            ],
            'unassigned' => ['sometimes', 'in:true'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $allowed = [...self::FILTERS, 'per_page', 'page'];

            foreach (array_diff(array_keys($this->query()), $allowed) as $key) {
                $validator->errors()->add($key, 'Unknown filter.');
            }
        });
    }
}
