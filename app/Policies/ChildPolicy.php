<?php

namespace App\Policies;

use App\Models\Child;
use App\Models\User;

/**
 * Child registration is permission-based.
 *
 * D2.5 only needs the create ability. The rest of the child/case access
 * matrix (view/show scopes, IDOR behaviour) is a later Gate D task and is
 * deliberately not implemented here.
 */
final class ChildPolicy extends BasePolicy
{
    public function create(User $actor): bool
    {
        return $this->allows($actor, 'children.create');
    }

    public function view(User $actor, Child $child): bool
    {
        return $this->allows($actor, 'children.view_all');
    }
}
