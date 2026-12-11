<?php

namespace App\Actions\Projects;

use App\Actions\Attachments\AttachFile;
use App\Actions\Audit\RecordAuditEvent;
use App\Enums\AuditAction;
use App\Models\Project;
use App\Models\User;
use App\Models\WorkPackageDailyUpdate;
use App\Support\Projects\RoughTimeframe;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Throwable;

class LogDailyWorkUpdate
{
    public function __construct(private RecordAuditEvent $audit, private AttachFile $attachFile) {}

    public function handle(Project $project, int $packageId, string $workDone, ?string $blocker, ?UploadedFile $photo, User $actor): WorkPackageDailyUpdate
    {
        $storedPath = null;

        try {
            return DB::transaction(function () use ($project, $packageId, $workDone, $blocker, $photo, $actor, &$storedPath): WorkPackageDailyUpdate {
                $project = Project::query()->with('location')->lockForUpdate()->findOrFail($project->id);
                Gate::forUser($actor)->authorize('managePreProduction', $project);

                $package = $project->workPackages()->with('currentAward')->whereKey($packageId)->first();
                if ($package === null || ! $package->hasStarted() || $package->hasFinished() || $package->currentAward === null) {
                    throw ValidationException::withMessages(['dailyUpdate' => __('Only a crew currently working on this job can have a daily update.')]);
                }

                $done = trim($workDone);
                $blocked = trim((string) $blocker);
                Validator::make(['workDone' => $done, 'blocker' => $blocked], [
                    'workDone' => ['required', 'string', 'max:'.WorkPackageDailyUpdate::NOTE_LENGTH],
                    'blocker' => ['nullable', 'string', 'max:'.WorkPackageDailyUpdate::NOTE_LENGTH],
                ], ['workDone.required' => __('Say what got done before saving the update.')], ['workDone' => __('work description')])->validate();

                $attachment = $photo === null ? null : $this->attachFile->handle($package, 'progress', $photo, 'managePhotos', $actor, photosOnly: true);
                $storedPath = $attachment?->path;
                $update = new WorkPackageDailyUpdate;
                $update->forceFill([
                    'work_package_id' => $package->id,
                    'work_day' => RoughTimeframe::today($project->location),
                    'work_done' => $done,
                    'blocker' => $blocked === '' ? null : $blocked,
                    'photo_id' => $attachment?->id,
                    'recorded_by' => $actor->id,
                    'recorded_by_name' => $actor->name,
                ])->save();

                $this->audit->handle(AuditAction::ProjectDailyUpdateLogged, $project, actor: $actor, after: [
                    'package' => $package->name,
                    'daily_update_id' => $update->id,
                    'day' => $update->work_day->toDateString(),
                ], location: $project->location);

                return $update;
            });
        } catch (Throwable $failure) {
            // AttachFile cleans up its own failures. The surrounding transaction can still fail after the upload.
            if ($storedPath !== null) {
                Storage::disk('files')->delete($storedPath);
            }

            throw $failure;
        }
    }
}
