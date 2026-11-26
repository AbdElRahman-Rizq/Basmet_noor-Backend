<?php

namespace App\Policies;

use App\Models\User;

/**
 * Case authorization is permission-based (D-024/D-030/D-054).
 *
 * T-3.12 only needs case creation. Viewing, administrative updates,
 * assignment (`cases.assign_specialist`), and soft deletion are separate
 * roadmap tasks and stay unimplemented here.
 */
final class CaseFilePolicy extends BasePolicy
{
    public function create(User $actor): bool
    {
        return $this->allows($actor, 'cases.create');
    }
}
