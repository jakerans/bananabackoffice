<?php

namespace App\Policies;

use App\Models\ProjectCompletionStep;
use App\Models\User;
use Illuminate\Support\Facades\Gate;

/**
 * Who may see the signed walkthrough sheet on a signoff and attach it
 * (docs/slice-45-production-edge-cases-plan.md, step 45b). Its Project decides.
 */
class ProjectCompletionStepPolicy
{
    public function view(User $user, ProjectCompletionStep $step): bool
    {
        return Gate::forUser($user)->allows('view', $step->project);
    }

    public function managePreProduction(User $user, ProjectCompletionStep $step): bool
    {
        return Gate::forUser($user)->allows('managePreProduction', $step->project);
    }
}
