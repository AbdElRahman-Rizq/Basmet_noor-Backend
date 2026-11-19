<?php

namespace App\Policies;

use App\Models\Branch;
use App\Models\User;

/**
 * Branch management is permission-based (D-030).
 *
 * `branches.view` covers listing and showing; `branches.manage` covers
 * create, update, and soft delete. No default role other than SUPER_ADMIN
 * holds these permissions, so access must be granted explicitly.
 */
final class BranchPolicy extends BasePolicy
{
    public function viewAny(User $actor): bool
    {
        return $this->allows($actor, 'branches.view');
    }

    public function view(User $actor, Branch $branch): bool
    {
        return $this->allows($actor, 'branches.view');
    }

    public function create(User $actor): bool
    {
        return $this->allows($actor, 'branches.manage');
    }

    public function update(User $actor, Branch $branch): bool
    {
        return $this->allows($actor, 'branches.manage');
    }

    public function delete(User $actor, Branch $branch): bool
    {
        return $this->allows($actor, 'branches.manage');
    }
}
