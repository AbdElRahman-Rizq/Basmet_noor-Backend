<?php

namespace App\Policies;

use App\Models\Child;
use App\Models\User;

/**
 * Child registration, admin read access, and the approved admin update are
 * permission-based.
 *
 * T-3.10 implements the admin scope only (`children.view_all`). The parent
 * scope (`children.view_own`) and the specialist/assigned-case scope stay
 * unused until their decisions/authentication are approved (P-01/P-32).
 *
 * D-064 allows age/nationality/neighborhood edits through `children.update`;
 * identity verification stays on a separate key and is not exposed here.
 */
final class ChildPolicy extends BasePolicy
{
    public function viewAny(User $actor): bool
    {
        return $this->allows($actor, 'children.view_all');
    }

    public function create(User $actor): bool
    {
        return $this->allows($actor, 'children.create');
    }

    public function update(User $actor, Child $child): bool
    {
        return $this->allows($actor, 'children.update');
    }

    public function view(User $actor, Child $child): bool
    {
        return $this->allows($actor, 'children.view_all');
    }
}
