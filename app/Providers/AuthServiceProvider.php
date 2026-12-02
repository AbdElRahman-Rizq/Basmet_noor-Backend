<?php

namespace App\Providers;

use App\Models\AssessmentQuestion;
use App\Models\Branch;
use App\Models\CaseFile;
use App\Models\Child;
use App\Models\ConsentType;
use App\Models\FunctionalScale;
use App\Models\KnowledgeSource;
use App\Models\ReinforcerCatalog;
use App\Models\Specialist;
use App\Models\User;
use App\Policies\AssessmentQuestionPolicy;
use App\Policies\BranchPolicy;
use App\Policies\CaseFilePolicy;
use App\Policies\ChildPolicy;
use App\Policies\ConsentTypePolicy;
use App\Policies\FunctionalScalePolicy;
use App\Policies\KnowledgeSourcePolicy;
use App\Policies\ReinforcerCatalogPolicy;
use App\Policies\SpecialistPolicy;
use App\Policies\UserPolicy;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

class AuthServiceProvider extends ServiceProvider
{
    /**
     * SUPER_ADMIN has a full authorization override (D-020, D-030).
     *
     * Returning null for everyone else keeps normal Gate/policy evaluation and
     * the deny-by-default behaviour untouched.
     */
    public function boot(): void
    {
        Gate::policy(User::class, UserPolicy::class);
        Gate::policy(Branch::class, BranchPolicy::class);
        Gate::policy(CaseFile::class, CaseFilePolicy::class);
        Gate::policy(Child::class, ChildPolicy::class);
        Gate::policy(ConsentType::class, ConsentTypePolicy::class);
        Gate::policy(KnowledgeSource::class, KnowledgeSourcePolicy::class);
        Gate::policy(AssessmentQuestion::class, AssessmentQuestionPolicy::class);
        Gate::policy(FunctionalScale::class, FunctionalScalePolicy::class);
        Gate::policy(ReinforcerCatalog::class, ReinforcerCatalogPolicy::class);
        Gate::policy(Specialist::class, SpecialistPolicy::class);

        Gate::before(function (?User $user, string $ability): ?bool {
            if ($user === null || $user->trashed() || ! $user->is_active) {
                return null;
            }

            return $user->isSuperAdmin() ? true : null;
        });
    }
}
