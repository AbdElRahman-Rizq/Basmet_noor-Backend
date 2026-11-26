<?php

namespace App\Cases;

use App\Audit\AuditLogger;
use App\Models\CaseFile;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Creates an administrative case with no specialist (T-3.12, D-024).
 *
 * The row is inserted and audited in one transaction. Assignment fields and
 * the status stay NULL, which satisfies the `cases_assignment_consistency_check`
 * constraint. No clinical work is possible until a later assignment task.
 */
final class CreateCaseAction
{
    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * @param  array<string, mixed>  $data  Validated creation payload.
     */
    public function execute(array $data, User $actor, ?Request $request = null): CaseFile
    {
        return DB::transaction(function () use ($data, $actor, $request): CaseFile {
            $case = CaseFile::create([
                'child_id' => $data['child_id'],
                'branch_id' => $data['branch_id'],
                'specialist_id' => null,
                'assigned_at' => null,
                'assigned_by_user_id' => null,
                'status' => null,
            ]);

            $this->audit->log(
                actor: $actor,
                action: 'created',
                entityName: 'cases',
                recordId: $case->id,
                newValues: [
                    'child_id' => $case->child_id,
                    'branch_id' => $case->branch_id,
                    'specialist_id' => null,
                    'assigned_at' => null,
                    'assigned_by_user_id' => null,
                    'status' => null,
                ],
                request: $request,
            );

            return $case;
        });
    }
}
