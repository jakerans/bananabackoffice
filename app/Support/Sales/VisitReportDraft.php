<?php

namespace App\Support\Sales;

use App\Models\Appointment;
use App\Models\Lead;
use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

final class VisitReportDraft
{
    /** @return array{revision: int, answers: array<string, mixed>}|null */
    public static function read(Appointment $visit, User $actor): ?array
    {
        Gate::forUser($actor)->authorize('closeOutAppointment', [$visit->lead, $visit]);
        $row = self::draft($visit, $actor)->first();

        return $row === null ? null : ['revision' => (int) $row->revision, 'answers' => json_decode(Crypt::decryptString($row->answers), true, flags: JSON_THROW_ON_ERROR)];
    }

    /** @param array<string, mixed> $answers */
    public static function save(Appointment $visit, User $actor, int $revision, array $answers): int
    {
        return DB::transaction(function () use ($visit, $actor, $revision, $answers): int {
            $lead = Lead::query()->lockForUpdate()->findOrFail($visit->lead_id);
            $visit = $lead->appointments()->where('account_id', $lead->account_id)->where('location_id', $lead->location_id)->lockForUpdate()->findOrFail($visit->id);
            Gate::forUser($actor)->authorize('closeOutAppointment', [$lead, $visit]);

            if (! VisitContext::reportIsDue($lead, $visit) || (int) self::draft($visit, $actor)->lockForUpdate()->value('revision') !== $revision) {
                throw ValidationException::withMessages(['draft' => __('This visit changed in another window. Reopen the report before continuing.')]);
            }

            $json = json_encode($answers, JSON_THROW_ON_ERROR);
            if (strlen($json) > 512_000) {
                throw ValidationException::withMessages(['draft' => __('This draft is too large to save. Shorten the notes and try again.')]);
            }

            DB::table('appointment_report_drafts')->updateOrInsert(['appointment_id' => $visit->id, 'user_id' => $actor->id], [
                'revision' => ++$revision,
                'answers' => Crypt::encryptString($json),
            ]);

            return $revision;
        }, 3);
    }

    private static function draft(Appointment $visit, User $actor): Builder
    {
        return DB::table('appointment_report_drafts')->where('appointment_id', $visit->id)->where('user_id', $actor->id);
    }
}
