<?php

namespace App\Policies;

use App\Models\AssessmentQuestion;
use App\Models\User;

/**
 * Assessment question catalog administration (T-4.1 / D-030).
 *
 * Questions are never deleted (only deactivated via `is_active = false`),
 * so no delete ability is defined (DATABASE_DESIGN.md §4.4).
 */
final class AssessmentQuestionPolicy extends BasePolicy
{
    public function viewAny(User $actor): bool
    {
        return $this->allows($actor, 'assessments.manage_questions');
    }

    public function view(User $actor, AssessmentQuestion $question): bool
    {
        return $this->allows($actor, 'assessments.manage_questions');
    }

    public function create(User $actor): bool
    {
        return $this->allows($actor, 'assessments.manage_questions');
    }

    public function update(User $actor, AssessmentQuestion $question): bool
    {
        return $this->allows($actor, 'assessments.manage_questions');
    }
}
