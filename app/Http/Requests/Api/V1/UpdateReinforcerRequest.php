<?php

namespace App\Http\Requests\Api\V1;

use App\Models\ReinforcerCatalog;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

final class UpdateReinforcerRequest extends FormRequest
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
            'category' => ['sometimes', 'required', 'string', Rule::in(CreateReinforcerRequest::CATEGORIES)],
            'name' => ['sometimes', 'required', 'string', 'max:120'],
            'display_order' => ['sometimes', 'required', 'integer', 'min:0', 'max:32767'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            /** @var ReinforcerCatalog|null $reinforcer */
            $reinforcer = $this->route('reinforcer');

            if ($reinforcer === null) {
                return;
            }

            $effectiveCategory = $this->input('category', $reinforcer->category);
            $effectiveName = $this->input('name', $reinforcer->name);

            $duplicateExists = ReinforcerCatalog::query()
                ->where('category', $effectiveCategory)
                ->where('name', $effectiveName)
                ->where('id', '!=', $reinforcer->id)
                ->exists();

            if ($duplicateExists) {
                $validator->errors()->add('name', 'The name has already been taken in this category.');
            }
        });
    }
}
