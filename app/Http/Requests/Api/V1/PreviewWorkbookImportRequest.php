<?php

namespace App\Http\Requests\Api\V1;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Validates a workbook preview request.
 *
 * The uploaded file is the only source of child data. The request carries
 * explicit staff linkage (parent, consents, appointment rows) and must never
 * carry child/parent names, which remain transient inside the workbook.
 */
final class PreviewWorkbookImportRequest extends FormRequest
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
            'file' => ['required', 'file'],

            'parent_id' => [
                'sometimes',
                'uuid',
                Rule::exists('parents', 'id')->whereNull('deleted_at'),
            ],

            'paper_consents_confirmed' => ['sometimes', 'boolean'],

            'consents' => ['sometimes', 'array', 'min:1'],
            'consents.*.consent_type_id' => ['required', 'uuid'],
            'consents.*.consent_version' => ['required', 'string', 'max:20'],
            'consents.*.consent_text_snapshot' => ['required', 'string'],
            'consents.*.accepted_at' => ['sometimes', 'date'],
            'consents.*.accepted_by_user_id' => ['prohibited'],
            'consents.*.recorded_by_user_id' => ['prohibited'],

            'appointment_links' => ['sometimes', 'array'],
            'appointment_links.*.row' => ['sometimes', 'integer', 'min:1'],
            'appointment_links.*.child_id' => [
                'required',
                'uuid',
                Rule::exists('children', 'id')->whereNull('deleted_at'),
            ],
            'appointment_links.*.branch_id' => [
                'required',
                'uuid',
                Rule::exists('branches', 'id')->whereNull('deleted_at'),
            ],
            'appointment_links.*.specialist_id' => [
                'sometimes',
                'nullable',
                'uuid',
                Rule::exists('specialists', 'id')->whereNull('deleted_at'),
            ],

            // Names are present only inside the workbook. Rejecting them here
            // prevents a client from smuggling personal data into request logs.
            'child_name' => ['prohibited'],
            'parent_name' => ['prohibited'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'file.required' => 'A workbook file is required.',
            'parent_id.exists' => 'The selected parent account is not available.',
            'consents.*.accepted_by_user_id.prohibited' => 'Digital consent acceptance is not supported.',
            'consents.*.recorded_by_user_id.prohibited' => 'The recording user is set by the system.',
            'child_name.prohibited' => 'Child names must not be submitted in the request.',
            'parent_name.prohibited' => 'Parent names must not be submitted in the request.',
        ];
    }
}
