<?php

namespace App\Import;

use App\Audit\AuditLogger;
use App\Children\RegisterChildAction;
use App\Models\Appointment;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Executes a confirmed workbook import.
 *
 * Every registration and appointment is written inside one database
 * transaction: either the whole workbook imports or nothing does. Child and
 * parent names stay transient; the import audit row only records counts and
 * the non-personal import identifier.
 */
final class WorkbookImportExecutor
{
    public function __construct(
        private readonly RegisterChildAction $registerChild,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @throws ImportException when the evaluation is not fully eligible.
     */
    public function execute(
        ImportEvaluation $evaluation,
        User $actor,
        ?Request $request = null,
    ): ImportResult {
        if (! $evaluation->canExecute()) {
            throw new ImportException(
                'IMPORT_ROWS_INELIGIBLE',
                'The workbook contains rows that are not eligible for import.',
                ['summary' => $evaluation->preview->summary()],
            );
        }

        return DB::transaction(function () use ($evaluation, $actor, $request): ImportResult {
            $children = 0;
            $appointments = 0;
            $consents = 0;
            $rows = [];

            foreach ($evaluation->records as $record) {
                if ($record->kind === 'registration') {
                    $child = $this->registerChild->execute($record->payload, $actor, $request);
                    $children++;
                    $consents += $child->consents->count();

                    $rows[] = [
                        'sheet' => $record->sheet,
                        'row' => $record->rowNumber,
                        'kind' => 'registration',
                        'status' => 'created',
                    ];

                    continue;
                }

                if ($record->kind === 'appointment') {
                    Appointment::create([
                        'child_id' => $record->payload['child_id'],
                        'branch_id' => $record->payload['branch_id'],
                        'scheduled_by_user_id' => $actor->id,
                        'appointment_date' => $record->payload['appointment_date'],
                        'specialist_id' => $record->payload['specialist_id'] ?? null,
                    ]);

                    $appointments++;

                    $rows[] = [
                        'sheet' => $record->sheet,
                        'row' => $record->rowNumber,
                        'kind' => 'appointment',
                        'status' => 'created',
                    ];

                    continue;
                }

                // Unreachable with the current mapping; fail instead of
                // silently skipping an unknown record kind.
                throw new ImportException(
                    'IMPORT_RECORD_UNSUPPORTED',
                    'The workbook contains a record type that cannot be imported.',
                );
            }

            $result = new ImportResult(
                childrenCreated: $children,
                appointmentsCreated: $appointments,
                consentsRecorded: $consents,
                rows: $rows,
                importId: $evaluation->importId,
            );

            $this->audit->log(
                actor: $actor,
                action: 'imported',
                entityName: 'workbook_imports',
                recordId: $evaluation->importId === '' ? null : $evaluation->importId,
                newValues: $result->summary(),
                request: $request,
            );

            return $result;
        });
    }
}
