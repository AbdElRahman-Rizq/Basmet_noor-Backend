<?php

namespace App\Http\Requests\Api\V1;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * Validates functional scale list filters (T-4.6).
 */
final class ListFunctionalScalesRequest extends FormRequest
{
    /** @var list<string> */
    private const FILTERS = ['is_active'];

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
            'is_active' => ['sometimes', 'in:true,false,1,0'],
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
