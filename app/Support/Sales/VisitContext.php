<?php

namespace App\Support\Sales;

use App\Enums\AppointmentState;
use App\Enums\LeadStatus;
use App\Models\Appointment;
use App\Models\Lead;
use App\Models\User;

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

    public static function reportIsDue(Lead $lead, Appointment $appointment): bool
    {
        return ($appointment->state === AppointmentState::Run && $appointment->rest_of_report_due)
            || ($lead->status === LeadStatus::AppointmentBooked && $appointment->awaitsCloseOutAt(now()));
    }

    public static function reportable(Lead $lead, ?int $appointmentId, User $actor): ?Appointment
    {
        $visits = $lead->appointments()->where('location_id', $lead->location_id)->where('account_id', $lead->account_id)
            ->when($appointmentId !== null, fn ($query) => $query->whereKey($appointmentId))
            ->whereIn('state', [AppointmentState::Booked, AppointmentState::Run])->where('starts_at', '<=', now())
            ->reorder('starts_at', 'desc')->get();

        return $visits->first(fn (Appointment $visit): bool => ($appointmentId !== null || $visit->starts_at->copy()->timezone($visit->timezone)->isSameDay(now()->timezone($visit->timezone)))
            && self::reportIsDue($lead, $visit) && $actor->can('closeOutAppointment', [$lead, $visit]));
    }
}
