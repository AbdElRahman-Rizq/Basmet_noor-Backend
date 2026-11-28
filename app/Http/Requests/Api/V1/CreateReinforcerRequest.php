<?php

namespace App\Http\Requests\Api\V1;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class CreateReinforcerRequest extends FormRequest
{
    /** @var list<string> */
    public const CATEGORIES = ['material', 'social', 'activity', 'food'];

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
            'category' => ['required', 'string', Rule::in(self::CATEGORIES)],
            'name' => [
                'required',
                'string',
                'max:120',
                Rule::unique('reinforcer_catalog', 'name')->where('category', $this->input('category')),
            ],
            'display_order' => ['required', 'integer', 'min:0', 'max:32767'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }
}
