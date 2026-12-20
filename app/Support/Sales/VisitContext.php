<?php

namespace App\Support\Sales;

use App\Enums\AppointmentState;
use App\Enums\LeadStatus;
use App\Models\Appointment;
use App\Models\Estimate;
use App\Models\Lead;
use App\Models\Project;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

final class VisitContext
{
    public static function fromQuery(Lead $lead): ?int
    {
        if (! request()->has('appointment')) {
            return null;
        }

        $id = filter_var(request()->query('appointment'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        abort_if($id === false, 404);
        self::assertVisit($lead, $id);

        return $id;
    }

    public static function assertVisit(Lead $lead, int $id): void
    {
        abort_unless($lead->appointments()->whereKey($id)->where('location_id', $lead->location_id)->where('account_id', $lead->account_id)->exists(), 404);
    }

    public static function fromEstimateQuery(Lead $lead, Estimate $estimate): ?int
    {
        abort_if($estimate->archived_at !== null, 404);
        $requested = self::fromQuery($lead);
        $resolved = self::estimateVisit($lead, $estimate, $requested);
        abort_if($requested !== null && $requested !== $resolved, 404);

        return $resolved;
    }

    /**
     * Prefer the estimate's stored visit. A pending proposal may also be shown
     * deliberately on a later return visit. Without a booking ID, infer a visit
     * only from one recorded presentation or one matching draft window.
     */
    public static function estimateVisit(Lead $lead, Estimate $estimate, ?int $preferred = null): ?int
    {
        if ($estimate->archived_at !== null || $estimate->lead_id !== $lead->id || $estimate->location_id !== $lead->location_id) {
            return null;
        }

        $visits = $lead->appointments()->where('appointments.location_id', $lead->location_id)
            ->where('appointments.account_id', $lead->account_id);
        $linked = $estimate->appointment_id;
        if ($linked !== null) {
            if (! (clone $visits)->whereKey($linked)->exists()) {
                return null;
            }
            if ($preferred === null || $linked === $preferred) {
                return $linked;
            }
        }

        $proposal = $estimate->proposal;
        if ($proposal !== null) {
            if ($proposal->lead_id !== $lead->id || $proposal->location_id !== $lead->location_id || $proposal->account_id !== $lead->account_id) {
                return $linked;
            }

            $recorded = $proposal->appointments()
                ->where('appointments.lead_id', $lead->id)->where('appointments.location_id', $lead->location_id)
                ->where('appointments.account_id', $lead->account_id)->get();

            if ($preferred !== null) {
                $visit = (clone $visits)->find($preferred);
                if ($visit !== null && ($recorded->contains('id', $preferred)
                    || (! $estimate->isSettled() && $visit->followsAnother() && $recorded->contains(fn (Appointment $prior): bool => $prior->starts_at->lt($visit->starts_at))))) {
                    return $preferred;
                }
            }

            return $linked ?? ($recorded->count() === 1 ? $recorded->first()?->id : null);
        }

        if ($linked !== null || $estimate->created_at === null) {
            return $linked;
        }

        $candidates = $visits->whereIn('state', [AppointmentState::Booked, AppointmentState::Run])
            ->where('ends_at', '>=', $estimate->created_at)
            ->where(fn (Builder $window) => $window->whereNull('follows_appointment_id')->orWhere('starts_at', '<=', $estimate->created_at))
            ->limit(2)->pluck('appointments.id');

        return $candidates->count() === 1 ? (int) $candidates->first() : null;
    }

    /**
     * The estimates that can open in this visit's context, including a pending
     * presentation from an earlier appointment on a return visit.
     *
     * @param  Collection<int, Estimate>|null  $estimates  Estimates with options and proposal loaded.
     * @return Collection<int, Estimate>
     */
    public static function estimatesForVisit(Lead $lead, Appointment $visit, ?Collection $estimates = null): Collection
    {
        $estimates ??= $lead->loadMissing(['estimates.options', 'estimates.proposal'])->estimates;

        return $estimates->filter(fn (Estimate $estimate): bool => (! $visit->stands() || ! $estimate->isSettled())
            && self::estimateVisit($lead, $estimate, $visit->id) === $visit->id);
    }

    public static function reportIsDue(Lead $lead, Appointment $appointment): bool
    {
        return ($appointment->state === AppointmentState::Run && $appointment->rest_of_report_due)
            || ($lead->status === LeadStatus::AppointmentBooked && $appointment->awaitsCloseOutAt(now()));
    }

    public static function reportable(Lead $lead, ?int $appointmentId, User $actor): ?Appointment
    {
        if ($appointmentId === null) {
            return null;
        }

        $visit = $lead->appointments()->where('location_id', $lead->location_id)->where('account_id', $lead->account_id)->find($appointmentId);

        return $visit !== null && self::reportIsDue($lead, $visit) && $actor->can('closeOutAppointment', [$lead, $visit]) ? $visit : null;
    }

    public static function signedReportForHandoff(Project $job, User $viewer): ?Appointment
    {
        $visit = $job->proposal->agreement?->visibleSigningVisit($job->lead, $viewer);

        return $visit?->rest_of_report_due && $visit->state === AppointmentState::Run && $visit->salesperson_id === $viewer->id
            && $visit->account_id === $job->account_id && $visit->location_id === $job->location_id && $visit->location_id === $job->lead->location_id
            && $viewer->can('closeOutAppointment', [$job->lead, $visit]) ? $visit : null;
    }
}
