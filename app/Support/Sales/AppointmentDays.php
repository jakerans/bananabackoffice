<?php

namespace App\Support\Sales;

use App\Models\Appointment;
use Illuminate\Support\Collection;

/** Calendar and Workspace use each visit's local day, preserving the query's time order. */
final class AppointmentDays
{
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
