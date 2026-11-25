<?php

namespace App\Http\Requests\Api\V1;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Validates the explicit confirmation of a previewed workbook import.
 *
 * Confirmation re-supplies the staff linkage and the transient per-record
 * names used for the preview (D-056). Nothing name-related is retained between
 * preview and confirmation: the workbook is re-parsed under a private lock and
 * names exist only in memory. Top-level name keys remain prohibited.
 */
final class ConfirmWorkbookImportRequest extends FormRequest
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

            'paper_consents_confirmed' => ['sometimes', 'boolean'],

            'consents' => ['sometimes', 'array', 'min:1'],
            'consents.*.consent_type_id' => ['required', 'uuid'],
            'consents.*.consent_version' => ['required', 'string', 'max:20'],
            'consents.*.consent_text_snapshot' => ['required', 'string'],
            'consents.*.accepted_at' => ['sometimes', 'date'],
            'consents.*.accepted_by_user_id' => ['prohibited'],
            'consents.*.recorded_by_user_id' => ['prohibited'],

            // D-056: confirmation re-supplies the transient names because they
            // are deliberately never retained in the session manifest.
            'registration_names' => ['sometimes', 'array', 'max:20000'],
            'registration_names.*' => ['array:row,child_name,parent_name'],
            'registration_names.*.row' => ['required', 'integer', 'min:1', 'distinct'],
            'registration_names.*.child_name' => ['required', 'string', 'max:120'],
            'registration_names.*.parent_name' => ['required', 'string', 'max:120'],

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

            'child_name' => ['prohibited'],
            'parent_name' => ['prohibited'],
            'file' => ['prohibited'],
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
            'child_name.prohibited' => 'Child names must not be submitted in the request.',
            'parent_name.prohibited' => 'Parent names must not be submitted in the request.',
            'file.prohibited' => 'Confirmation uses the workbook from the original preview.',
        ];
    }
}
