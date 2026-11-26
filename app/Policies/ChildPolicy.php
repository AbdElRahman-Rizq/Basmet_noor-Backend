<?php

namespace App\Policies;

use App\Models\Child;
use App\Models\User;

/**
 * Child registration and admin read access are permission-based.
 *
 * T-3.10 implements the admin scope only (`children.view_all`). The parent
 * scope (`children.view_own`) and the specialist/assigned-case scope stay
 * unused until their decisions/authentication are approved (P-01/P-32).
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

    public function view(User $actor, Child $child): bool
    {
        return $this->allows($actor, 'children.view_all');
    }
}
