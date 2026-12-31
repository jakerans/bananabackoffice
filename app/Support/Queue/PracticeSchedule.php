<?php

namespace App\Support\Queue;

use App\Enums\WorkActivity;
use Carbon\CarbonImmutable;

/** Fictional openings for a single rehearsal. No real calendar or payment access. */
final class PracticeSchedule
{
    public const int HOLD_MINUTES = 5;

    public const string ZONE = 'America/Denver';

    public static function hasSmallBrushScope(WorkActivity $activity, bool $promise): bool
    {
        return in_array($activity, [WorkActivity::Warm, WorkActivity::TextReply, WorkActivity::Rehash], true)
            || ($activity === WorkActivity::Callback && $promise);
    }

    public static function painterIssue(WorkActivity $activity, bool $promise, ?string $size, bool $scopeConfirmed): ?string
    {
        if ($activity === WorkActivity::MissedCall) {
            return __('Cabinets need an estimate. Painter for a Day covers brush work only.');
        }
        if ($size !== 'small') {
            return __('Choose Small under Project size if the work fits a painter day. For larger jobs, book an estimate.');
        }
        if (! self::hasSmallBrushScope($activity, $promise) && ! $scopeConfirmed) {
            return __('Confirm the scope with the customer before holding a day.');
        }

        return null;
    }

    /**
     * @param  list<string>  $taken
     * @return array<string,array<string,string>>
     */
    public static function openings(bool $painter, array $taken): array
    {
        $date = CarbonImmutable::now(self::ZONE)->startOfDay();
        $days = [];
        for ($i = 0; $i < 3; $i++) {
            $date = $date->addWeekday();
            $day = $date->format('D, M j');
            foreach ($painter ? [8] : [9, 11, 13, 15] as $hour) {
                $time = $date->setHour($hour);
                $key = $painter ? $date->toDateString() : $time->format('Y-m-d\TH:i');
                if (! in_array($key, $taken, true)) {
                    $days[$day][$key] = $painter ? '8 AM – 5 PM' : $time->format('g:i A');
                }
            }
        }

        return $days;
    }
}
