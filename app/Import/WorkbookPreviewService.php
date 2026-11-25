<?php

namespace App\Import;

use App\Children\ConsentInputValidator;
use App\Exceptions\ChildRegistrationException;
use App\Import\Excel\ParsedRow;
use App\Import\Excel\ParsedSheet;
use App\Import\Excel\WorkbookParser;
use App\Models\Branch;
use App\Models\Child;
use App\Models\KnowledgeSource;
use App\Models\ParentProfile;
use App\Models\Specialist;
use App\Support\EnglishNameNormalizer;

/**
 * Builds a dry-run view of a workbook without writing any domain row.
 *
 * Output is deliberately value-free: it reports sheet names, row numbers,
 * mapped field keys, neutral error codes/messages, and eligibility. Cell
 * values (especially child/parent names) never enter the response.
 *
 * D-056: because the delivered form has no parent-name column, staff may
 * supply transient English names per registration row via `registration_names`.
 * Those values stay in memory and are merged over the workbook values.
 */
final class WorkbookPreviewService
{
    /**
     * How each known registration field is treated by the importer.
     *
     * supported: validated and importable (names are transient only)
     * ignored:   present but deliberately unused
     * decision:  no approved mapping yet; the row is ineligible
     * anything else: unsupported; the row is ineligible
     */
    private const REGISTRATION_FIELDS = [
        'child_name' => 'supported',
        'parent_name' => 'supported',
        'age' => 'supported',
        'nationality' => 'supported',
        'neighborhood' => 'supported',
        'initial_problem' => 'supported',
        'knowledge_source' => 'supported',
        'identity_verified' => 'supported',
        'child_code' => 'unsupported',
        'inquiry_type' => 'unsupported',
        'registration_path' => 'unsupported',
        'proposed_assessment_type' => 'unsupported',
        'department' => 'unsupported',
        'data_registrar' => 'unsupported',
        'appointment_day' => 'unsupported',
        'appointment_date' => 'unsupported',
        'appointment_time' => 'unsupported',
        'priority' => 'unsupported',
        'date_of_birth' => 'decision',
        'city' => 'decision',
        'branch' => 'unsupported',
        'registration_date' => 'unsupported',
        'notes' => 'unsupported',
        'identity_number' => 'unsupported',
        'phone' => 'unsupported',
        'mother_phone' => 'unsupported',
    ];

    private const APPOINTMENT_FIELDS = [
        'appointment_date' => 'supported',
        'appointment_time' => 'supported',
        'child_reference' => 'ignored',
        'child_name' => 'ignored',
        'row_index' => 'ignored',
        'appointment_day' => 'ignored',
        'identity_number' => 'unsupported',
        'age' => 'unsupported',
        'nationality' => 'unsupported',
        'phone' => 'unsupported',
        'mother_phone' => 'unsupported',
        'branch' => 'unsupported',
        'department' => 'unsupported',
        'specialist' => 'unsupported',
        'appointment_type' => 'unsupported',
        'status' => 'unsupported',
        'priority' => 'unsupported',
        'report_file' => 'unsupported',
        'data_registrar' => 'unsupported',
        'recorded_at' => 'unsupported',
        'notes' => 'unsupported',
    ];

    public function __construct(
        private readonly WorkbookParser $parser,
        private readonly ConsentInputValidator $consentValidator,
        private readonly EnglishNameNormalizer $normalizer,
    ) {}

    /**
     * @param  array<string, mixed>  $input  Validated preview request input.
     */
    public function build(
        string $path,
        string $extension,
        array $input,
        ImportSession $session,
    ): ImportPreview {
        return $this->evaluate($path, $extension, $input, $session)->preview;
    }

    /**
     * Parse and validate the workbook once, returning both the value-free
     * preview and the in-memory execution records for eligible rows.
     *
     * @param  array<string, mixed>  $input  Validated request input.
     */
    public function evaluate(
        string $path,
        string $extension,
        array $input,
        ImportSession $session,
    ): ImportEvaluation {
        $workbook = $this->parser->parse($path, 'workbook.'.$extension);

        $registration = $workbook->sheet('registration');
        $appointments = $workbook->sheet('appointments');

        $suppliedNames = $this->registrationNames($input);

        if ($suppliedNames !== []) {
            $registrationRowNumbers = $registration === null
                ? []
                : array_map(fn (ParsedRow $row): int => $row->rowNumber, $registration->rows);

            $unknownRows = array_values(array_diff(array_keys($suppliedNames), $registrationRowNumbers));

            if ($unknownRows !== []) {
                throw new ImportException(
                    'IMPORT_NAME_ROW_UNKNOWN',
                    'The supplied names reference a row that is not in the registration sheet.',
                    ['rows' => $unknownRows],
                    status: 422,
                );
            }
        }

        [$parent, $parentError] = $registration !== null && $registration->rows !== []
            ? $this->resolveParent($input['parent_id'] ?? null)
            : [null, null];

        [$resolvedConsents, $consentError] = $registration !== null && $registration->rows !== []
            ? $this->consentContext($input)
            : [[], null];

        $knowledgeSources = KnowledgeSource::query()
            ->where('is_active', true)
            ->pluck('id', 'name')
            ->all();

        $appointmentLinks = $appointments !== null && $appointments->rows !== []
            ? $this->resolveAppointmentLinks($input['appointment_links'] ?? [])
            : [];

        $rows = [];
        $records = [];
        $unsupportedFields = [];
        $unmappedColumns = [];
        $sheetNames = [];

        foreach ($workbook->sheets as $key => $sheet) {
            $sheetNames[$key] = $sheet->name;

            if ($sheet->shape === 'receipt') {
                continue;
            }

            $unmappedColumns[$sheet->name] = $this->describeUnmappedColumns($sheet);

            if ($key === 'registration') {
                foreach ($sheet->rows as $row) {
                    [$preview, $record] = $this->registrationRow(
                        $sheet,
                        $row,
                        $parent,
                        $parentError,
                        $resolvedConsents,
                        $consentError,
                        $knowledgeSources,
                        $suppliedNames[$row->rowNumber] ?? null,
                    );

                    $rows[] = $preview;

                    if ($record !== null) {
                        $records[] = $record;
                    }

                    $unsupportedFields[$sheet->name] = $this->mergeFields(
                        $unsupportedFields[$sheet->name] ?? [],
                        $this->unsupportedFieldsFrom($preview),
                    );
                }

                continue;
            }

            if ($key === 'appointments') {
                foreach ($sheet->rows as $row) {
                    [$preview, $record] = $this->appointmentRow(
                        $sheet,
                        $row,
                        $appointmentLinks[$row->rowNumber] ?? null,
                    );

                    $rows[] = $preview;

                    if ($record !== null) {
                        $records[] = $record;
                    }

                    $unsupportedFields[$sheet->name] = $this->mergeFields(
                        $unsupportedFields[$sheet->name] ?? [],
                        $this->unsupportedFieldsFrom($preview),
                    );
                }
            }
        }

        $preview = new ImportPreview(
            token: $session->token,
            expiresAt: $session->expiresAt->toIso8601String(),
            containsMacros: $workbook->containsMacros,
            sheetNames: $sheetNames,
            rows: $rows,
            unsupportedFields: array_filter(
                $unsupportedFields,
                fn (array $fields): bool => $fields !== [],
            ),
            unmappedColumns: array_filter(
                $unmappedColumns,
                fn (array $columns): bool => $columns !== [],
            ),
            notices: $this->notices($workbook->containsMacros),
        );

        return new ImportEvaluation($preview, $records, $session->importId);
    }

    /**
     * @return array{0: ParentProfile|null, 1: array{field: string, code: string, reason: string}|null}
     */
    private function resolveParent(mixed $parentId): array
    {
        // D-057: parent linkage is optional. An absent value creates an
        // unlinked child; an explicitly supplied value must resolve.
        if ($parentId === null) {
            return [null, null];
        }

        if (! is_string($parentId) || trim($parentId) === '') {
            return [null, [
                'field' => 'parent_id',
                'code' => 'PARENT_NOT_FOUND',
                'reason' => 'The linked parent account is not available',
            ]];
        }

        $parent = ParentProfile::query()
            ->whereNull('deleted_at')
            ->find($parentId);

        if ($parent === null) {
            return [null, [
                'field' => 'parent_id',
                'code' => 'PARENT_NOT_FOUND',
                'reason' => 'The linked parent account is not available',
            ]];
        }

        return [$parent, null];
    }

    /**
     * Normalize the explicit per-row transient names supplied by staff.
     *
     * @param  array<string, mixed>  $input
     * @return array<int, array{child_name: string, parent_name: string}>
     */
    private function registrationNames(array $input): array
    {
        $names = [];

        foreach ($input['registration_names'] ?? [] as $entry) {
            if (! is_array($entry)) {
                continue;
            }

            $row = (int) ($entry['row'] ?? 0);
            $childName = $entry['child_name'] ?? null;
            $parentName = $entry['parent_name'] ?? null;

            if ($row < 1 || ! is_string($childName) || ! is_string($parentName)) {
                continue;
            }

            $names[$row] = [
                'child_name' => $childName,
                'parent_name' => $parentName,
            ];
        }

        return $names;
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{0: array<int, array<string, mixed>>, 1: array{field: string, code: string, reason: string}|null}
     */
    private function consentContext(array $input): array
    {
        if (($input['paper_consents_confirmed'] ?? false) !== true) {
            return [[], [
                'field' => 'consents',
                'code' => 'PAPER_CONSENT_NOT_CONFIRMED',
                'reason' => 'Staff confirmation of the paper consents is required',
            ]];
        }

        $provided = $input['consents'] ?? [];

        if (! is_array($provided) || $provided === []) {
            return [[], [
                'field' => 'consents',
                'code' => 'CONSENTS_REQUIRED',
                'reason' => 'All required paper consents must be supplied',
            ]];
        }

        try {
            $resolved = $this->consentValidator->resolve($provided);

            return [array_map(fn (array $consent): array => [
                ...$consent,
                'accepted_at' => $consent['accepted_at']->toIso8601String(),
            ], $resolved), null];
        } catch (ChildRegistrationException $exception) {
            return [[], [
                'field' => 'consents',
                'code' => $exception->errorCode,
                'reason' => $exception->getMessage(),
            ]];
        }
    }

    /**
     * @param  array<string, mixed>  $links
     * @return array<int, array{child: Child|null, branch: Branch|null, specialist: Specialist|null, has_child_id: bool, has_branch_id: bool, has_specialist_id: bool}>
     */
    private function resolveAppointmentLinks(array $links): array
    {
        $resolved = [];

        foreach ($links as $key => $link) {
            if (! is_array($link)) {
                continue;
            }

            $rowNumber = (int) ($link['row'] ?? $key);

            if ($rowNumber < 1) {
                continue;
            }

            $child = isset($link['child_id']) && is_string($link['child_id'])
                ? Child::query()->whereNull('deleted_at')->find($link['child_id'])
                : null;

            $branch = isset($link['branch_id']) && is_string($link['branch_id'])
                ? Branch::query()->whereNull('deleted_at')->find($link['branch_id'])
                : null;

            $specialist = isset($link['specialist_id']) && is_string($link['specialist_id'])
                ? Specialist::query()->whereNull('deleted_at')->find($link['specialist_id'])
                : null;

            $resolved[$rowNumber] = [
                'child' => $child,
                'branch' => $branch,
                'specialist' => $specialist,
                'has_child_id' => isset($link['child_id']),
                'has_branch_id' => isset($link['branch_id']),
                'has_specialist_id' => isset($link['specialist_id']),
            ];
        }

        return $resolved;
    }

    /**
     * @param  array{field: string, code: string, reason: string}|null  $parentError
     * @param  array<int, array<string, mixed>>  $resolvedConsents
     * @param  array{field: string, code: string, reason: string}|null  $consentError
     * @param  array<string, string>  $knowledgeSources
     * @param  array{child_name: string, parent_name: string}|null  $supplement
     * @return array{0: ImportPreviewRow, 1: ImportRecord|null}
     */
    private function registrationRow(
        ParsedSheet $sheet,
        ParsedRow $row,
        ?ParentProfile $parent,
        ?array $parentError,
        array $resolvedConsents,
        ?array $consentError,
        array $knowledgeSources,
        ?array $supplement,
    ): array {
        $values = $row->values;
        $errors = [];

        foreach ($values as $field => $value) {
            if ($value === null || $value === '') {
                continue;
            }

            $handling = self::REGISTRATION_FIELDS[$field] ?? 'unsupported';

            if ($handling === 'decision') {
                $errors[] = $this->error(
                    $sheet->name,
                    $row->rowNumber,
                    $field,
                    'FIELD_REQUIRES_DECISION',
                    'Field requires an approved mapping',
                );
            } elseif ($handling === 'unsupported') {
                $errors[] = $this->error(
                    $sheet->name,
                    $row->rowNumber,
                    $field,
                    'UNSUPPORTED_FIELD',
                    'Field is not supported by the approved mapping',
                );
            }
        }

        // D-056: explicitly supplied staff names are authoritative and override
        // workbook values for the same row; workbook values are the fallback.
        $childName = $this->text($supplement['child_name'] ?? $values['child_name'] ?? null, 120);
        $parentName = $this->text($supplement['parent_name'] ?? $values['parent_name'] ?? null, 120);

        if ($childName === null) {
            $errors[] = $this->error(
                $sheet->name,
                $row->rowNumber,
                'child_name',
                'NAME_REQUIRED',
                'A child name is required to derive the system child code',
            );
        } elseif ($this->normalizer->initials($childName) === null) {
            $errors[] = $this->error(
                $sheet->name,
                $row->rowNumber,
                'child_name',
                'NAME_UNCONFIRMABLE',
                'Name cannot be confirmed under the approved code rules',
            );
        }

        if ($parentName === null) {
            $errors[] = $this->error(
                $sheet->name,
                $row->rowNumber,
                'parent_name',
                'NAME_REQUIRED',
                'A parent name is required to derive the system child code',
            );
        } elseif ($this->normalizer->initials($parentName) === null) {
            $errors[] = $this->error(
                $sheet->name,
                $row->rowNumber,
                'parent_name',
                'NAME_UNCONFIRMABLE',
                'Name cannot be confirmed under the approved code rules',
            );
        }

        $age = $this->age($values['age'] ?? null);

        if ($age === null) {
            $errors[] = $this->error(
                $sheet->name,
                $row->rowNumber,
                'age',
                'UNSUPPORTED_VALUE',
                'Unsupported value',
            );
        }

        $nationality = $this->text($values['nationality'] ?? null, 60);

        if ($nationality === null) {
            $errors[] = $this->error(
                $sheet->name,
                $row->rowNumber,
                'nationality',
                'UNSUPPORTED_VALUE',
                'Unsupported value',
            );
        }

        $neighborhood = $this->text($values['neighborhood'] ?? null, 120);

        if ($neighborhood === null) {
            $errors[] = $this->error(
                $sheet->name,
                $row->rowNumber,
                'neighborhood',
                'UNSUPPORTED_VALUE',
                'Unsupported value',
            );
        }

        $initialProblem = $this->text($values['initial_problem'] ?? null, 10000);

        if ($initialProblem === null) {
            $errors[] = $this->error(
                $sheet->name,
                $row->rowNumber,
                'initial_problem',
                'UNSUPPORTED_VALUE',
                'Unsupported value',
            );
        }

        $knowledgeSource = $values['knowledge_source'] ?? null;
        $knowledgeSourceId = null;

        if ($knowledgeSource !== null && $knowledgeSource !== '') {
            $name = is_string($knowledgeSource) ? trim($knowledgeSource) : null;

            if ($name === null || ! array_key_exists($name, $knowledgeSources)) {
                $errors[] = $this->error(
                    $sheet->name,
                    $row->rowNumber,
                    'knowledge_source',
                    'KNOWLEDGE_SOURCE_NOT_FOUND',
                    'No active knowledge source matches this value',
                );
            } else {
                $knowledgeSourceId = $knowledgeSources[$name];
            }
        }

        $identityVerified = $values['identity_verified'] ?? null;
        $identityVerifiedValue = false;

        if ($identityVerified !== null && $identityVerified !== '') {
            $resolvedIdentity = $this->boolean($identityVerified);

            if ($resolvedIdentity === null) {
                $errors[] = $this->error(
                    $sheet->name,
                    $row->rowNumber,
                    'identity_verified',
                    'UNSUPPORTED_VALUE',
                    'Unsupported value',
                );
            } else {
                $identityVerifiedValue = $resolvedIdentity;
            }
        }

        if ($parentError !== null) {
            $errors[] = $this->error(
                $sheet->name,
                $row->rowNumber,
                $parentError['field'],
                $parentError['code'],
                $parentError['reason'],
            );
        }

        if ($consentError !== null) {
            $errors[] = $this->error(
                $sheet->name,
                $row->rowNumber,
                $consentError['field'],
                $consentError['code'],
                $consentError['reason'],
            );
        }

        $preview = new ImportPreviewRow(
            sheetKey: $sheet->key,
            sheetName: $sheet->name,
            rowNumber: $row->rowNumber,
            kind: 'registration',
            eligible: $errors === [],
            fields: array_keys($values),
            errors: $errors,
        );

        $record = $errors === [] && $childName !== null && $parentName !== null
            && $age !== null && $nationality !== null && $neighborhood !== null && $initialProblem !== null
            ? new ImportRecord(
                kind: 'registration',
                sheet: $sheet->name,
                rowNumber: $row->rowNumber,
                payload: [
                    'parent_id' => $parent?->id,
                    'child_name' => $childName,
                    'parent_name' => $parentName,
                    'age' => $age,
                    'nationality' => $nationality,
                    'neighborhood' => $neighborhood,
                    'initial_problem' => $initialProblem,
                    'knowledge_source_id' => $knowledgeSourceId,
                    'identity_verified' => $identityVerifiedValue,
                    'consents' => $resolvedConsents,
                ],
            )
            : null;

        return [$preview, $record];
    }

    /**
     * @param  array{child: Child|null, branch: Branch|null, specialist: Specialist|null, has_child_id: bool, has_branch_id: bool, has_specialist_id: bool}|null  $link
     * @return array{0: ImportPreviewRow, 1: ImportRecord|null}
     */
    private function appointmentRow(
        ParsedSheet $sheet,
        ParsedRow $row,
        ?array $link,
    ): array {
        $values = $row->values;
        $errors = [];

        foreach ($values as $field => $value) {
            if ($value === null || $value === '') {
                continue;
            }

            $handling = self::APPOINTMENT_FIELDS[$field] ?? 'unsupported';

            if ($handling === 'supported' || $handling === 'ignored') {
                continue;
            }

            $errors[] = match ($field) {
                'appointment_type' => $this->error(
                    $sheet->name,
                    $row->rowNumber,
                    $field,
                    'APPOINTMENT_TYPE_UNSUPPORTED',
                    'Only assessment appointments are supported and no workbook type mapping is approved',
                ),
                'status' => $this->error(
                    $sheet->name,
                    $row->rowNumber,
                    $field,
                    'STATUS_UNSUPPORTED',
                    'No approved appointment status vocabulary exists',
                ),
                'branch' => $this->error(
                    $sheet->name,
                    $row->rowNumber,
                    $field,
                    'BRANCH_REQUIRES_LINKAGE',
                    'The branch must be supplied through explicit linkage',
                ),
                'specialist' => $this->error(
                    $sheet->name,
                    $row->rowNumber,
                    $field,
                    'SPECIALIST_REQUIRES_LINKAGE',
                    'The specialist must be supplied through explicit linkage',
                ),
                default => $this->error(
                    $sheet->name,
                    $row->rowNumber,
                    $field,
                    'UNSUPPORTED_FIELD',
                    'Field is not supported by the approved mapping',
                ),
            };
        }

        $dateParts = $this->dateParts($values['appointment_date'] ?? null);

        if ($dateParts === null) {
            $errors[] = $this->error(
                $sheet->name,
                $row->rowNumber,
                'appointment_date',
                'UNSUPPORTED_VALUE',
                'Unsupported value',
            );
        }

        $timeParts = null;
        $rawTime = $values['appointment_time'] ?? null;

        if ($rawTime !== null && $rawTime !== '') {
            $timeParts = $this->timeParts($rawTime);

            if ($timeParts === null) {
                $errors[] = $this->error(
                    $sheet->name,
                    $row->rowNumber,
                    'appointment_time',
                    'UNSUPPORTED_VALUE',
                    'Unsupported value',
                );
            }
        }

        if ($dateParts !== null) {
            if ($timeParts !== null) {
                $dateParts[3] = $timeParts[0];
                $dateParts[4] = $timeParts[1];
                $dateParts[5] = $timeParts[2];
            }

            if (! $this->validTime($dateParts)) {
                $errors[] = $this->error(
                    $sheet->name,
                    $row->rowNumber,
                    'appointment_date',
                    'UNSUPPORTED_VALUE',
                    'Unsupported value',
                );
            }
        }

        if ($link === null) {
            $errors[] = $this->error(
                $sheet->name,
                $row->rowNumber,
                'child_id',
                'APPOINTMENT_LINKAGE_REQUIRED',
                'Explicit child, branch, and assessment linkage is required',
            );
        } else {
            if ($link['child'] === null) {
                $errors[] = $this->error(
                    $sheet->name,
                    $row->rowNumber,
                    'child_id',
                    'CHILD_NOT_FOUND',
                    'The linked child is not available',
                );
            }

            if ($link['branch'] === null) {
                $errors[] = $this->error(
                    $sheet->name,
                    $row->rowNumber,
                    'branch_id',
                    'BRANCH_NOT_FOUND',
                    'The linked branch is not available',
                );
            }

            if ($link['has_specialist_id'] && $link['specialist'] === null) {
                $errors[] = $this->error(
                    $sheet->name,
                    $row->rowNumber,
                    'specialist_id',
                    'SPECIALIST_NOT_FOUND',
                    'The linked specialist is not available',
                );
            }
        }

        $preview = new ImportPreviewRow(
            sheetKey: $sheet->key,
            sheetName: $sheet->name,
            rowNumber: $row->rowNumber,
            kind: 'appointment',
            eligible: $errors === [],
            fields: array_keys($values),
            errors: $errors,
        );

        $record = $errors === [] && $link !== null && $dateParts !== null
            && $link['child'] !== null && $link['branch'] !== null
            ? new ImportRecord(
                kind: 'appointment',
                sheet: $sheet->name,
                rowNumber: $row->rowNumber,
                payload: [
                    'child_id' => $link['child']->id,
                    'branch_id' => $link['branch']->id,
                    'specialist_id' => $link['specialist']?->id,
                    'appointment_date' => $this->formatDateTime($dateParts),
                ],
            )
            : null;

        return [$preview, $record];
    }

    /**
     * @param  array{0: int, 1: int, 2: int, 3: int, 4: int, 5: int}  $parts
     */
    private function formatDateTime(array $parts): string
    {
        return sprintf(
            '%04d-%02d-%02d %02d:%02d:%02d',
            $parts[0],
            $parts[1],
            $parts[2],
            $parts[3],
            $parts[4],
            $parts[5],
        );
    }

    /**
     * @param  array<int, string>  $fields
     * @return array<int, string>
     */
    private function unsupportedFieldsFrom(ImportPreviewRow $row): array
    {
        $fields = [];

        foreach ($row->errors as $error) {
            if (in_array($error['code'], [
                'UNSUPPORTED_FIELD',
                'FIELD_REQUIRES_DECISION',
                'APPOINTMENT_TYPE_UNSUPPORTED',
                'STATUS_UNSUPPORTED',
                'BRANCH_REQUIRES_LINKAGE',
                'SPECIALIST_REQUIRES_LINKAGE',
            ], true)) {
                $fields[] = $error['field'];
            }
        }

        return $fields;
    }

    /**
     * @param  array<int, string>  $existing
     * @param  array<int, string>  $added
     * @return array<int, string>
     */
    private function mergeFields(array $existing, array $added): array
    {
        $merged = $existing;

        foreach ($added as $field) {
            if (! in_array($field, $merged, true)) {
                $merged[] = $field;
            }
        }

        return $merged;
    }

    /**
     * @return array<int, string>
     */
    private function describeUnmappedColumns(ParsedSheet $sheet): array
    {
        // Only column letters are reported; header labels and cell values are
        // never echoed.
        return array_values(array_unique($sheet->unmappedColumns));
    }

    /**
     * @return array{field: string, code: string, message: string}
     */
    private function error(
        string $sheet,
        int $row,
        string $field,
        string $code,
        string $reason,
    ): array {
        return [
            'field' => $field,
            'code' => $code,
            'message' => "Sheet: {$sheet}, Row: {$row}, Field: {$field}, Error: {$reason}",
        ];
    }

    /**
     * @return array<int, string>
     */
    private function notices(bool $containsMacros): array
    {
        $notices = [
            'The receipt worksheet is detected but is never parsed or imported.',
            'Child and parent names are used only to derive the system child code; they are never stored, logged, or returned.',
            'Transient names supplied for registration rows must be supplied again at confirmation; they are never retained.',
            'Parent linkage is optional; a child may be created without a parent account.',
            'No child-level duplicate identity key is approved; only system codes, consents, and import-session idempotency are enforced.',
            'Only assessment appointments can be imported; workbook appointment type, status, priority, and department values are unsupported.',
        ];

        if ($containsMacros) {
            $notices[] = 'The workbook contains macros. Macros were not executed.';
        }

        return $notices;
    }

    private function text(mixed $value, int $maxLength): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $trimmed = trim($value);

        if ($trimmed === '' || mb_strlen($trimmed) > $maxLength) {
            return null;
        }

        return $trimmed;
    }

    private function age(mixed $value): ?int
    {
        if (is_int($value)) {
            $age = $value;
        } elseif (is_float($value) && floor($value) === $value) {
            $age = (int) $value;
        } elseif (is_string($value) && preg_match('/^\d{1,3}$/', trim($value)) === 1) {
            $age = (int) trim($value);
        } else {
            return null;
        }

        return $age >= 0 && $age <= 120 ? $age : null;
    }

    private function boolean(mixed $value): ?bool
    {
        if (is_bool($value)) {
            return $value;
        }

        if (is_int($value) || is_float($value)) {
            return match ((int) $value) {
                0 => false,
                1 => true,
                default => null,
            };
        }

        if (is_string($value)) {
            return match (strtolower(trim($value))) {
                '1', 'true' => true,
                '0', 'false' => false,
                default => null,
            };
        }

        return null;
    }

    /**
     * @return array{0: int, 1: int, 2: int, 3: int, 4: int, 5: int}|null
     */
    private function dateParts(mixed $value): ?array
    {
        if (! is_string($value)) {
            return null;
        }

        if (preg_match(
            '/^(\d{4})-(\d{2})-(\d{2})(?:[ T](\d{2}):(\d{2})(?::(\d{2}))?)?$/',
            trim($value),
            $matches,
        ) !== 1) {
            return null;
        }

        $year = (int) $matches[1];
        $month = (int) $matches[2];
        $day = (int) $matches[3];

        if (! checkdate($month, $day, $year)) {
            return null;
        }

        return [
            $year,
            $month,
            $day,
            (int) ($matches[4] ?? 0),
            (int) ($matches[5] ?? 0),
            (int) ($matches[6] ?? 0),
        ];
    }

    /**
     * @return array{0: int, 1: int, 2: int}|null
     */
    private function timeParts(mixed $value): ?array
    {
        if (is_string($value)) {
            $trimmed = trim($value);

            if (preg_match('/^(\d{1,2}):(\d{2})(?::(\d{2}))?$/', $trimmed, $matches) === 1) {
                return [
                    (int) $matches[1],
                    (int) $matches[2],
                    (int) ($matches[3] ?? 0),
                ];
            }

            if (is_numeric($trimmed)) {
                $value = (float) $trimmed;
            } else {
                return null;
            }
        }

        if ((is_int($value) || is_float($value)) && $value >= 0 && $value < 1) {
            $seconds = (int) round(((float) $value) * 86400) % 86400;

            return [
                intdiv($seconds, 3600),
                intdiv($seconds % 3600, 60),
                $seconds % 60,
            ];
        }

        return null;
    }

    /**
     * @param  array{0: int, 1: int, 2: int, 3: int, 4: int, 5: int}  $parts
     */
    private function validTime(array $parts): bool
    {
        return $parts[3] >= 0 && $parts[3] <= 23
            && $parts[4] >= 0 && $parts[4] <= 59
            && $parts[5] >= 0 && $parts[5] <= 59;
    }
}
