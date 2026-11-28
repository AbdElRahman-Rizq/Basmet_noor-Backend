<?php

namespace App\Policies;

use App\Models\ReinforcerCatalog;
use App\Models\User;

/**
 * Reinforcer catalog administration (T-4.4 / D-030).
 *
 * Reinforcers are never deleted in this batch (only deactivated via `is_active = false`).
 */
final class ReinforcerCatalogPolicy extends BasePolicy
{
    public function viewAny(User $actor): bool
    {
        return $this->allows($actor, 'assessments.manage_reinforcers');
    }

    public function view(User $actor, ReinforcerCatalog $reinforcer): bool
    {
        return $this->allows($actor, 'assessments.manage_reinforcers');
    }

    public function create(User $actor): bool
    {
        return $this->allows($actor, 'assessments.manage_reinforcers');
    }

    public function update(User $actor, ReinforcerCatalog $reinforcer): bool
    {
        return $this->allows($actor, 'assessments.manage_reinforcers');
    }
}
