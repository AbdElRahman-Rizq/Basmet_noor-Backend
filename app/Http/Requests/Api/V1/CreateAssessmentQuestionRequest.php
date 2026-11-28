<?php

namespace App\Http\Requests\Api\V1;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

final class CreateAssessmentQuestionRequest extends FormRequest
{
    /** @var list<string> */
    public const QUESTION_TYPES = ['text', 'boolean', 'single_choice', 'number'];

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
            'section_name' => ['required', 'string', 'max:120'],
            'question_text' => ['required', 'string'],
            'question_type' => ['required', 'string', Rule::in(self::QUESTION_TYPES)],
            'options' => ['nullable', 'array'],
            'options.*' => ['required', 'string', 'min:1'],
            'display_order' => ['required', 'integer', 'min:0', 'max:32767'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $type = $this->input('question_type');
            $options = $this->input('options');

            if ($type === 'single_choice') {
                if (! is_array($options) || $options === []) {
                    $validator->errors()->add('options', 'Options must be a non-empty array when question_type is single_choice.');
                }

                return;
            }

            if ($this->exists('options') && $options !== null) {
                $validator->errors()->add('options', 'Options are only allowed when question_type is single_choice.');
            }
        });
    }
}
