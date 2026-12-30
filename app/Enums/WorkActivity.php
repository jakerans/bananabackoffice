<?php

namespace App\Enums;

/** Eligible activities in service order. Booking belongs to the current activity. */
enum WorkActivity: string
{
    case NewLead = 'New lead';
    case MissedCall = 'Missed call';
    case TextReply = 'Text reply';
    case Callback = 'Scheduled callback';
    case Warm = 'Warm follow-up';
    case Cancelled = 'Cancelled appointment';
    case Rehash = 'Rehash';
    case Aged = 'Aged follow-up';

    /** @param array<string,int> $waiting */
    public static function next(array $waiting): ?self
    {
        foreach (self::cases() as $activity) {
            if (($waiting[$activity->value] ?? 0) > 0) {
                return $activity;
            }
        }

        return null;
    }

    public function queue(): ?CallQueue
    {
        return match ($this) {
            self::NewLead, self::Warm => CallQueue::Main,
            self::Cancelled => CallQueue::CancelledAppointments,
            self::Rehash => CallQueue::Rehash,
            default => null,
        };
    }

    public static function forCadence(CallQueue $queue, int $cycle, int $attempts): self
    {
        return match ($queue) {
            CallQueue::Main => $cycle === 1 && $attempts === 0 ? self::NewLead : self::Warm,
            CallQueue::CancelledAppointments => self::Cancelled,
            CallQueue::Rehash => self::Rehash,
        };
    }
}
