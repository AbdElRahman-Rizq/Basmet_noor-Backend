<?php

namespace App\Policies;

use App\Models\CaseFile;
use App\Models\User;

/**
 * Case authorization is permission-based (D-024/D-030/D-054).
 *
 * Creation (T-3.12), admin reads (T-3.12), branch-only administrative update
 * (T-3.12 follow-up), first assignment (T-3.13), and specialist visibility
 * (T-3.15) are implemented. Reassignment and soft deletion remain separate
 * roadmap tasks.
 */
final class CaseFilePolicy extends BasePolicy
{
    public function viewAny(User $actor): bool
    {
        return $this->allows($actor, 'cases.view_all')
            || $this->allows($actor, 'cases.view_assigned');
    }

    public function view(User $actor, CaseFile $case): bool
    {
        if ($this->allows($actor, 'cases.view_all')) {
            return true;
        }

        if (! $this->allows($actor, 'cases.view_assigned')) {
            return false;
        }

        $specialistId = $actor->specialist?->id;

        return $specialistId !== null && $case->specialist_id === $specialistId;
    }

    public function create(User $actor): bool
    {
        return $this->allows($actor, 'cases.create');
    }

    public function update(User $actor, CaseFile $case): bool
    {
        return $this->allows($actor, 'cases.update');
    }

    public function assignSpecialist(User $actor, CaseFile $case): bool
    {
        return $this->allows($actor, 'cases.assign_specialist');
    }
}
