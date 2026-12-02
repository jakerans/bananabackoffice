<?php

namespace App\Support\Appointments;

use App\Models\Lead;
use App\Models\User;

class BookingDestination
{
    public static function for(Lead $lead, User $user): string
    {
        if ($lead->account !== null && $user->can('viewJourney', $lead->account)) {
            return route('customers.journey', ['account' => $lead->account, 'lead' => $lead->id, 'stage' => 'appointment']);
        }

        return route('leads.show', $lead).'#lead-appointment';
    }
}
