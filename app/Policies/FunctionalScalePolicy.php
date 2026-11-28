<?php

namespace App\Policies;

use App\Models\FunctionalScale;
use App\Models\User;

/**
 * Functional scale catalog administration (T-4.6 / D-030).
 *
 * Scales are never deleted in this batch (only deactivated via `is_active = false`).
 */
final class FunctionalScalePolicy extends BasePolicy
{
    public function viewAny(User $actor): bool
    {
        return $this->allows($actor, 'assessments.manage_scales');
    }

    public function view(User $actor, FunctionalScale $scale): bool
    {
        return $this->allows($actor, 'assessments.manage_scales');
    }

    public function create(User $actor): bool
    {
        return $this->allows($actor, 'assessments.manage_scales');
    }

    public function update(User $actor, FunctionalScale $scale): bool
    {
        return $this->allows($actor, 'assessments.manage_scales');
    }
}
