<?php

namespace App\Policies;

use App\Models\ConsentType;
use App\Models\User;

/**
 * Consent types are read-only in V1 (D-050): the list endpoint exists so the
 * child-registration form can offer types by name instead of asking for ids.
 * There is deliberately no create/update/delete ability — the legal wording
 * is unapproved placeholder text and must not be edited through the API.
 */
final class ConsentTypePolicy extends BasePolicy
{
    public function viewAny(User $actor): bool
    {
        return $this->allows($actor, 'consents.view');
    }
}
