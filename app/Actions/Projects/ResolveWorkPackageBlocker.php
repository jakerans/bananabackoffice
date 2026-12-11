<?php

namespace App\Actions\Projects;

use App\Actions\Audit\RecordAuditEvent;
use App\Enums\AuditAction;
use App\Models\Project;
use App\Models\User;
use App\Models\WorkPackageBlockerResolution;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class ResolveWorkPackageBlocker
{
    public function __construct(private RecordAuditEvent $audit) {}

    public function handle(Project $project, int $packageId, int $updateId, User $actor): WorkPackageBlockerResolution
    {
        return DB::transaction(function () use ($project, $packageId, $updateId, $actor): WorkPackageBlockerResolution {
            $project = Project::query()->with('location')->where('account_id', $project->account_id)->lockForUpdate()->findOrFail($project->id);
            Gate::forUser($actor)->authorize('resolveCrewBlocker', $project);

            $package = $project->workPackages()->whereKey($packageId)->first();
            $update = $package?->dailyUpdates()->whereKey($updateId)->lockForUpdate()->first();
            if ($package === null || $update === null || blank($update->blocker)) {
                throw ValidationException::withMessages(['blockerResolution' => __('Choose a blocker recorded on this work package.')]);
            }

            $existing = $update->resolution()->lockForUpdate()->first();
            if ($existing !== null) {
                return $existing;
            }

            $resolution = new WorkPackageBlockerResolution;
            $resolution->forceFill([
                'daily_update_id' => $update->id,
                'resolved_at' => now(),
                'resolved_by' => $actor->id,
                'resolved_by_name' => $actor->name,
            ])->save();

            $this->audit->handle(AuditAction::ProjectCrewBlockerResolved, $project, actor: $actor, after: [
                'work_package_id' => $package->id,
                'daily_update_id' => $update->id,
                'resolution_id' => $resolution->id,
            ], location: $project->location);

            return $resolution;
        }, 3);
    }
}
