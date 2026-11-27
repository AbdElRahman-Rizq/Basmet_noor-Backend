<?php

namespace App\Policies;

use App\Models\CaseFile;
use App\Models\User;

/**
 * Case authorization is permission-based (D-024/D-030/D-054).
 *
 * Creation (T-3.12) and first assignment (T-3.13) are implemented. Viewing,
 * administrative updates, reassignment, and soft deletion remain separate
 * roadmap tasks.
 */
final class CaseFilePolicy extends BasePolicy
{
    public function create(User $actor): bool
    {
        return $this->allows($actor, 'cases.create');
    }

    public function assignSpecialist(User $actor, CaseFile $case): bool
    {
        return $this->allows($actor, 'cases.assign_specialist');
    }
}
