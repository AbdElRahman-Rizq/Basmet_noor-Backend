<?php

namespace App\Http\Requests\Api\V1;

use App\Models\AssessmentQuestion;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

final class UpdateAssessmentQuestionRequest extends FormRequest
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
            'section_name' => ['sometimes', 'required', 'string', 'max:120'],
            'question_text' => ['sometimes', 'required', 'string'],
            'question_type' => ['sometimes', 'required', 'string', Rule::in(CreateAssessmentQuestionRequest::QUESTION_TYPES)],
            'options' => ['sometimes', 'nullable', 'array'],
            'options.*' => ['required', 'string', 'min:1'],
            'display_order' => ['sometimes', 'required', 'integer', 'min:0', 'max:32767'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            /** @var AssessmentQuestion|null $question */
            $question = $this->route('question');
            $effectiveType = $this->input('question_type', $question?->question_type);
            $hasOptions = $this->exists('options');
            $options = $this->input('options');

            if ($effectiveType === 'single_choice') {
                $effectiveOptions = $hasOptions ? $options : $question?->options;

                if (! is_array($effectiveOptions) || $effectiveOptions === []) {
                    $validator->errors()->add('options', 'Options must be a non-empty array when question_type is single_choice.');
                }

                return;
            }

            if ($hasOptions && $options !== null) {
                $validator->errors()->add('options', 'Options are only allowed when question_type is single_choice.');
            }
        });
    }
}
