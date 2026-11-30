<?php

namespace App\Policies;

use App\Models\User;

/**
 * Specialists are listed only to feed the assign-specialist picker, so the
 * list is gated by the very permission that authorizes the assignment
 * (D-054). There is no separate `specialists.view` permission.
 */
final class SpecialistPolicy extends BasePolicy
{
    public function viewAny(User $actor): bool
    {
        return $this->allows($actor, 'cases.assign_specialist');
    }
}
