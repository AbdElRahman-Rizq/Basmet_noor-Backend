<?php

namespace App\Http\Requests\Api\V1;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Validates the child registration request.
 *
 * `parent_id` is optional (D-057): a child may be registered before a parent
 * account exists. When present it must reference a non-deleted parent.
 *
 * `child_name` and `parent_name` are request-only inputs: they are used
 * transiently to derive the child code and are never validated into a stored
 * column, audit row, log entry, or response (DATABASE_DESIGN.md §9.4).
 *
 * Consent completeness and the approved-version/snapshot requirements are
 * enforced by the registration action so that the documented domain error
 * codes (CONSENTS_INCOMPLETE, CONSENT_DUPLICATE, ...) are returned instead of
 * field-keyed generic validation errors.
 */
final class RegisterChildRequest extends FormRequest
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
            'parent_id' => [
                'sometimes',
                'nullable',
                'uuid',
                Rule::exists('parents', 'id')->whereNull('deleted_at'),
            ],
            'child_name' => ['required', 'string', 'max:120'],
            'parent_name' => ['required', 'string', 'max:120'],
            'age' => ['required', 'integer', 'between:0,120'],
            'age_recorded_at' => ['sometimes', 'date'],
            'nationality' => ['required', 'string', 'max:60'],
            'neighborhood' => ['required', 'string', 'max:120'],
            'initial_problem' => ['required', 'string'],
            'knowledge_source_id' => ['sometimes', 'nullable', 'uuid', 'exists:knowledge_sources,id'],
            'identity_verified' => ['sometimes', 'boolean'],

            'consents' => ['required', 'array', 'min:1'],
            'consents.*.consent_type_id' => ['required', 'uuid'],
            'consents.*.consent_version' => ['required', 'string', 'max:20'],
            'consents.*.consent_text_snapshot' => ['required', 'string'],
            'consents.*.accepted_at' => ['sometimes', 'date'],

            // V1 consent is paper-based: no digital acceptor and no
            // client-supplied recorder are accepted (D-050).
            'consents.*.accepted_by_user_id' => ['prohibited'],
            'consents.*.recorded_by_user_id' => ['prohibited'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'parent_id.exists' => 'The selected parent account is not available.',
            'consents.*.accepted_by_user_id.prohibited' => 'Digital consent acceptance is not supported.',
            'consents.*.recorded_by_user_id.prohibited' => 'The recording user is set by the system.',
        ];
    }

    protected function prepareForValidation(): void
    {
        foreach (['child_name', 'parent_name', 'nationality', 'neighborhood'] as $field) {
            if (is_string($this->input($field))) {
                $this->merge([$field => trim($this->input($field))]);
            }
        }
    }
}
