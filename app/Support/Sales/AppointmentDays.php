<?php

namespace App\Support\Sales;

use App\Enums\AppointmentState;
use App\Enums\Permission;
use App\Models\Appointment;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/** Calendar and Workspace use each visit's local day, preserving the query's time order. */
final class AppointmentDays
{
    /** @return Builder<Appointment> */
    public static function calendar(User $user, ?int $locationId): Builder
    {
        $managed = $user->locationsWhere(Permission::ManageAppointments)->modelKeys();
        $viewable = $user->locationsWhere(Permission::ViewLeads)->modelKeys();

        return Appointment::query()
            ->whereIn('state', [AppointmentState::Booked, AppointmentState::Run, AppointmentState::NoShow])
            ->when($locationId !== null, fn (Builder $query) => $query->where('location_id', $locationId))
            ->where(function (Builder $visible) use ($user, $managed, $viewable): void {
                $visible->whereIn('location_id', $managed)
                    ->orWhere(fn (Builder $own) => $own->where('salesperson_id', $user->id)->whereIn('location_id', $viewable));
            });
    }

    /**
     * @param  iterable<int, Appointment>  $appointments
     * @return Collection<string, Collection<int, Appointment>>
     */
    public static function group(iterable $appointments, bool $longDate = false): Collection
    {
        $days = [];
        foreach ($appointments as $appointment) {
            $local = $appointment->starts_at->copy()->timezone($appointment->timezone);
            $day = $longDate ? $local->format('l, F j, Y') : $local->toDateString();
            $days[$day][] = $appointment;
        }

        return collect($days)->map(fn (array $visits): Collection => collect($visits));
    }
}
