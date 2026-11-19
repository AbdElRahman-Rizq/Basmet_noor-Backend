<?php

namespace App\Policies;

use App\Models\KnowledgeSource;
use App\Models\User;

/**
 * Lookup management is permission-based (D-030).
 *
 * `lookups.view` covers listing and showing; `lookups.manage` covers create
 * and update (including activation). There is deliberately no delete ability:
 * knowledge sources have no soft delete and must never be removed while a
 * child references them (D-024).
 */
final class KnowledgeSourcePolicy extends BasePolicy
{
    public function viewAny(User $actor): bool
    {
        return $this->allows($actor, 'lookups.view');
    }

    public function view(User $actor, KnowledgeSource $knowledgeSource): bool
    {
        return $this->allows($actor, 'lookups.view');
    }

    public function create(User $actor): bool
    {
        return $this->allows($actor, 'lookups.manage');
    }

    public function update(User $actor, KnowledgeSource $knowledgeSource): bool
    {
        return $this->allows($actor, 'lookups.manage');
    }
}
