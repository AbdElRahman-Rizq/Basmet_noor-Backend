<?php

namespace App\Http\Requests\Api\V1;

use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Validates the administrative child update (D-064).
 *
 * Only age, nationality, and neighborhood may change. The child code, the
 * sequence number, the parent link, identity verification, the age recording
 * date, the registration-only text fields, and the names are server-controlled
 * or out of scope, so they are rejected rather than ignored.
 *
 * age_recorded_at is never client-supplied: the update action stamps today's
 * date whenever age is sent (D-046).
 */
final class UpdateChildRequest extends FormRequest
{
    /**
     * @var list<string>
     */
    private const UPDATABLE = ['age', 'nationality', 'neighborhood'];

    /**
     * @var list<string>
     */
    private const PROHIBITED = [
        'id',
        'parent_id',
        'child_code',
        'sequence_number',
        'identity_verified',
        'age_recorded_at',
        'initial_problem',
        'knowledge_source_id',
        'child_name',
        'parent_name',
        'consents',
        'created_at',
        'updated_at',
        'deleted_at',
    ];

    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        $rules = [
            'age' => ['sometimes', 'required', 'integer', 'between:0,120'],
            'nationality' => ['sometimes', 'required', 'string', 'max:60'],
            'neighborhood' => ['sometimes', 'required', 'string', 'max:120'],
        ];

        foreach (self::PROHIBITED as $field) {
            $rules[$field] = ['prohibited'];
        }

        return $rules;
    }

    protected function prepareForValidation(): void
    {
        foreach (['nationality', 'neighborhood'] as $field) {
            if (is_string($this->input($field))) {
                $this->merge([$field => trim($this->input($field))]);
            }
        }
    }

    /**
     * Reject every key that is not explicitly updatable and require at least
     * one candidate field.
     *
     * `prohibited` alone lets null/empty values through, and unknown keys are
     * not covered at all; this hook closes both gaps so a request is never
     * silently ignored.
     */
    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $errors = $validator->errors();
            $provided = array_keys($this->all());

            foreach ($provided as $field) {
                if (in_array($field, self::UPDATABLE, true)) {
                    continue;
                }

                if ($errors->has($field)) {
                    continue;
                }

                $errors->add($field, 'The '.$field.' field cannot be updated.');
            }

            if ($errors->isNotEmpty()) {
                return;
            }

            if (array_intersect(self::UPDATABLE, $provided) === []) {
                $errors->add('age', 'At least one of age, nationality, or neighborhood must be provided.');
            }
        });
    }
}
