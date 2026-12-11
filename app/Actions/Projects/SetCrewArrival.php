<?php

namespace App\Actions\Projects;

use App\Actions\Audit\RecordAuditEvent;
use App\Enums\AuditAction;
use App\Models\Project;
use App\Models\User;
use App\Support\Contact\PhoneNumber;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class SetCrewArrival
{
    public function __construct(private readonly RecordAuditEvent $audit) {}

    public function handle(Project $project, int $packageId, string $from, string $until, string $name, string $phone, User $actor): void
    {
        DB::transaction(function () use ($project, $packageId, $from, $until, $name, $phone, $actor): void {
            $project = Project::query()->with('location')->lockForUpdate()->findOrFail($project->id);
            Gate::forUser($actor)->authorize('managePayouts', $project);

            $package = $project->workPackages()->with('currentAward')->lockForUpdate()->findOrFail($packageId);
            if ($package->currentAward === null || $package->hasFinished()) {
                throw ValidationException::withMessages(['arrival' => __('Arrival details can only be changed for active work given to a crew.')]);
            }

            $from = trim($from);
            $until = trim($until);
            $name = trim($name);
            $phone = trim($phone);
            Validator::make([
                'arrivalFrom' => $from, 'arrivalUntil' => $until, 'arrivalName' => $name, 'arrivalPhone' => $phone,
            ], [
                'arrivalFrom' => ['required_with:arrivalUntil', 'nullable', 'date_format:H:i'],
                'arrivalUntil' => ['required_with:arrivalFrom', 'nullable', 'date_format:H:i', 'after:arrivalFrom'],
                'arrivalName' => ['required_with:arrivalPhone', 'nullable', 'string', 'max:120'],
                'arrivalPhone' => ['required_with:arrivalName', 'nullable', 'string', 'max:50'],
            ], [
                'arrivalFrom.required_with' => __('Enter the start of the arrival window.'),
                'arrivalUntil.required_with' => __('Enter the end of the arrival window.'),
                'arrivalUntil.after' => __('The end must be later than the start of the arrival window.'),
                'arrivalName.required_with' => __('Name the person the crew should call.'),
                'arrivalPhone.required_with' => __('Enter a number where the crew can reach this person.'),
            ])->validate();

            $normalized = PhoneNumber::normalize($phone);
            $displayPhone = PhoneNumber::display($phone, $normalized);
            if ($phone !== '' && ($normalized === null || mb_strlen((string) $displayPhone) > 50)) {
                throw ValidationException::withMessages(['arrivalPhone' => __('Enter a full phone number, including the area code.')]);
            }

            $details = [
                'arrival_from' => $from !== '' ? $from : null,
                'arrival_until' => $until !== '' ? $until : null,
                'arrival_contact_name' => $name !== '' ? $name : null,
                'arrival_contact_phone' => $displayPhone,
            ];
            $before = $package->only(array_keys($details));
            $package->forceFill($details);
            if (! $package->isDirty()) {
                return;
            }
            $package->save();
            $this->audit->handle(AuditAction::ProjectCrewArrivalChanged, $project, actor: $actor,
                before: $before, after: ['package_id' => $package->id, ...$details], location: $project->location);
        });
    }
}
