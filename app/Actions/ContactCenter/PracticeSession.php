<?php

namespace App\Actions\ContactCenter;

use App\Enums\QueueSkipReason;
use App\Enums\WorkActivity;
use App\Models\Territory;
use App\Models\User;
use App\Support\Queue\PracticeSchedule;
use App\Support\Queue\QueueEligibility;
use App\Support\Queue\QueueTransaction;
use App\Support\ServiceAreas\TerritoryCoverage;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * A private, restartable rehearsal. Only a setter's current run is retained.
 * No customer identifiers, telephony clients or calendar actions enter this path.
 *
 * @phpstan-type State array{mode:string, waiting:array<string,int>, current:?string, began:int, first:?int,
 *   breakAfter:bool, pausedAt:?int, breakSeconds:int, calling:bool, endedAt?:int, failed:bool, draft:string,
 *   booked:?string, promise:bool, heldDay?:string, holdUntil?:int, reservation?:string, painter?:bool,
 *   job?:array{street:string, zip:string, size:string, scopeConfirmed?:bool},
 *   history:list<array{type:string, result:string, at:int, seconds:int, response:?int,
 *   afterCallSeconds?:int, note?:string, reservation?:string, painter?:bool, booking?:string}>}
 */
final class PracticeSession
{
    public const int AFTER_CALL_SECONDS = 60;

    public function __construct(private QueueTransaction $transaction, private QueueEligibility $eligibility) {}

    /** @return array{revision:int, state:State} */
    public function read(User $user): array
    {
        $this->eligibility->authorizeWorkspace($user);
        $row = DB::table('contact_center_practices')->where('user_id', $user->id)->first();

        return [
            'revision' => (int) ($row->revision ?? 0),
            'state' => $row ? json_decode(Crypt::decryptString($row->state), true, flags: JSON_THROW_ON_ERROR) : $this->initial(),
        ];
    }

    /** @return State */
    private function initial(): array
    {
        $waiting = [];
        foreach (WorkActivity::cases() as $activity) {
            $waiting[$activity->value] = $activity === WorkActivity::Callback ? 2 : 1;
        }

        return [
            'mode' => 'offline', 'current' => null, 'waiting' => $waiting, 'began' => now()->getTimestamp(),
            'first' => null, 'calling' => false, 'failed' => false, 'draft' => '', 'booked' => null,
            'promise' => true, 'breakAfter' => false, 'pausedAt' => null, 'breakSeconds' => 0, 'history' => [],
        ];
    }

    /**
     * @param  array{street:string, zip:string, size:string, scopeConfirmed?:bool}|null  $job
     * @return array{revision:int, state:State, newCall:bool}
     */
    public function apply(User $user, int $revision, string $action, string $input = '', ?array $job = null): array
    {
        return $this->transaction->run(function () use ($user, $revision, $action, $input, $job): array {
            $actor = User::query()->lockForUpdate()->findOrFail($user->id);
            $session = $this->read($actor);
            if ($session['revision'] !== $revision) {
                throw ValidationException::withMessages(['workspace' => __('This practice session changed in another tab. Refresh to see the current activity.')]);
            }

            $current = $session['state'];
            if ($current['current'] !== null && ! isset($current['heldDay']) && $current['booked'] === null && $job !== null) {
                $current['job'] = $job;
            }
            if (in_array($action, ['book', 'holdDay', 'deposit'], true) && Territory::query()->exists()) {
                $details = $current['job'] ?? null;
                if ($action !== 'book' && ($details['size'] ?? '') !== 'small') {
                    throw ValidationException::withMessages(['workspace' => __('Confirm an eligible small job for Painter for a Day.')]);
                }
                $coverage = TerritoryCoverage::lookup($details['zip'] ?? null, $details['size'] ?? null, $action !== 'book');
                if ($coverage->issue !== null || $details === null || trim($details['street']) === '' || ! in_array($details['size'], ['small', 'medium', 'large'], true)) {
                    throw ValidationException::withMessages(['workspace' => $coverage->issue ?? __('Confirm the job address and project size before booking.')]);
                }
            }
            $state = $this->advance($current, $action, trim($input));
            $values = ['state' => Crypt::encryptString(json_encode($state, JSON_THROW_ON_ERROR)),
                'revision' => $revision + 1, 'updated_at' => now()];
            if ($revision === 0) {
                DB::table('contact_center_practices')->insert($values + ['user_id' => $actor->id, 'created_at' => now()]);
            } else {
                $saved = DB::table('contact_center_practices')->where('user_id', $actor->id)
                    ->where('revision', $revision)->update($values);
                abort_unless($saved === 1, 409);
            }

            // Two consecutive callbacks can have the same activity type.
            $served = $session['state']['current'] === null || count($state['history']) > count($session['state']['history']);

            return [
                'revision' => $revision + 1,
                'state' => $state,
                'newCall' => $served && $state['current'] !== null && $state['current'] !== WorkActivity::TextReply->value,
            ];
        });
    }

    /**
     * @param  State  $state
     * @return State
     */
    private function advance(array $state, string $action, string $input): array
    {
        $now = now()->getTimestamp();
        if ($state['mode'] === 'offline' || $state['mode'] === 'caught-up') {
            $this->requireAction($action === 'start');

            return $this->serve($this->initial());
        }

        if ($state['mode'] === 'break') {
            $this->requireAction($action === 'resume');
            $pause = $now - (int) $state['pausedAt'];
            $state['breakSeconds'] += $pause;
            $state['pausedAt'] = null;
            $state['began'] += $pause;
            $state['mode'] = 'online';

            return $state['current'] === null ? $this->serve($state) : $state;
        }

        $dialed = $state['calling'] || isset($state['endedAt']);
        if ($action === 'break') {
            if ($dialed || $state['booked'] !== null) {
                $state['breakAfter'] = ! $state['breakAfter'];
            } else {
                $state['mode'] = 'break';
                $state['pausedAt'] = $now;
            }

            return $state;
        }

        if ($action === 'endCall') {
            $this->requireAction($state['calling']);
            $state['calling'] = false;
            $state['endedAt'] = $now;

            return $state;
        }

        $type = WorkActivity::from((string) $state['current']);
        if ($action === 'pauseDial') {
            $this->requireAction(! $dialed && $state['booked'] === null && $type !== WorkActivity::TextReply);

            return $state;
        }

        $state['first'] ??= $now - $state['began'];

        if (isset($state['heldDay'])) {
            if ($action === 'releaseDay') {
                unset($state['heldDay'], $state['holdUntil']);

                return $state;
            }
            if ($action !== 'deposit') {
                throw ValidationException::withMessages(['workspace' => __('Confirm the practice deposit or release the painter day first.')]);
            }
            if (($state['holdUntil'] ?? 0) <= $now) {
                throw ValidationException::withMessages(['workspace' => __('The practice hold expired. Release it and choose an available day.')]);
            }
            $state['reservation'] = $state['heldDay'];
            $state['booked'] = $state['heldDay'].' · 8 AM – 5 PM MT';
            $state['painter'] = true;
            unset($state['heldDay'], $state['holdUntil']);

            return $state;
        }

        if (in_array($action, ['book', 'holdDay'], true)) {
            $this->requireAction($state['booked'] === null && ($dialed || $type === WorkActivity::TextReply));
            $painter = $action === 'holdDay';
            if ($painter) {
                $issue = PracticeSchedule::painterIssue($type, $state['promise'], $state['job']['size'] ?? null, $state['job']['scopeConfirmed'] ?? false);
                if ($issue !== null) {
                    throw ValidationException::withMessages(['workspace' => $issue]);
                }
            }
            if ($type === WorkActivity::Callback && $state['promise']) {
                foreach ($state['history'] as $event) {
                    $this->requireAction($event['type'] !== WorkActivity::TextReply->value || ! isset($event['booking']));
                }
            }
            $openings = PracticeSchedule::openings($painter, array_column($state['history'], 'reservation'));
            $slots = array_merge(...array_values($openings));
            validator(['slot' => $input], ['slot' => ['required', Rule::in(array_keys($slots))]], [
                'slot.in' => __('Choose an available practice time.'),
            ])->validate();
            if ($painter) {
                $state['heldDay'] = $input;
                $state['holdUntil'] = now()->addMinutes(PracticeSchedule::HOLD_MINUTES)->getTimestamp();
            } else {
                $state['reservation'] = $input;
                $state['booked'] = substr($input, 0, 10).' · '.$slots[$input].' MT';
            }

            return $state;
        }

        $this->requireAction(! $state['calling']);
        if ($state['booked'] !== null) {
            $booking = ($state['painter'] ?? false) ? 'Painter for a Day booked' : 'Estimate booked';
            if ($type === WorkActivity::Callback) {
                $this->requireAction(in_array($action, ['resolve', 'reschedule'], true));
                $state['promise'] = false;

                return $this->complete($state, $booking.' · '.$state['booked'].($action === 'resolve'
                    ? ' · Callback resolved' : ' · Callback moved to tomorrow'), $input);
            }

            $this->requireAction($action === 'next' || ($action === 'resolve' && $type === WorkActivity::TextReply));
            if ($action === 'resolve') {
                $state['promise'] = false;
                $state['waiting'][WorkActivity::Callback->value]--;
            }

            return $this->complete($state, $booking.' · '.$state['booked'].($type === WorkActivity::TextReply
                ? ($state['promise'] ? ' · Callback kept' : ' · Callback resolved') : ''), $input);
        }

        if ($action === 'skip') {
            $this->requireAction(! $dialed && $type !== WorkActivity::TextReply && $type !== WorkActivity::Callback);
            $reason = QueueSkipReason::tryFrom($input);
            $this->requireAction($reason !== null && ! $reason->needsNote());

            return $this->complete($state, 'Skipped · '.$reason->label());
        }

        if ($type === WorkActivity::TextReply) {
            $this->requireAction(in_array($action, ['draft', 'fail', 'reply'], true));
            validator(['message' => $input], ['message' => [$action === 'draft' ? 'nullable' : 'required', 'string', 'max:1000']])->validate();
            if ($action === 'reply') {
                return $this->complete($state, 'Replied · '.$input);
            }
            $state['failed'] = $action === 'fail';
            $state['draft'] = $input;

            return $state;
        }

        if (! $dialed) {
            $this->requireAction($action === 'call');
            $state['calling'] = true;

            return $state;
        }

        $outcome = match ($action) {
            'answered' => $type === WorkActivity::Callback ? 'Callback resolved' : 'Connected',
            'unanswered' => $type !== WorkActivity::Callback ? 'No answer' : null,
            'reschedule' => $type === WorkActivity::Callback ? 'Callback moved to tomorrow' : null,
            default => null,
        };
        $this->requireAction($outcome !== null);
        if ($type === WorkActivity::Callback) {
            $state['promise'] = false;
        }

        return $this->complete($state, $outcome, $input);
    }

    /** @phpstan-assert true $allowed */
    private function requireAction(bool $allowed): void
    {
        if (! $allowed) {
            throw ValidationException::withMessages(['workspace' => __('Choose an action available for the current activity.')]);
        }
    }

    /**
     * @param  State  $state
     * @return State
     */
    private function complete(array $state, string $result, string $note = ''): array
    {
        $now = now()->getTimestamp();
        $event = ['type' => (string) $state['current'], 'result' => $result,
            'at' => $now, 'seconds' => $now - $state['began'], 'response' => $state['first']];
        if (isset($state['endedAt'])) {
            validator(['note' => $note], ['note' => ['string', 'max:1000']])->validate();
            $event['afterCallSeconds'] = max(0, $now - $state['endedAt']);
            $event['note'] = $note;
            unset($state['endedAt']);
        }
        if ($state['booked'] !== null) {
            $event['booking'] = $state['booked'];
            $event['painter'] = $state['painter'] ?? false;
            if (isset($state['reservation'])) {
                $event['reservation'] = $state['reservation'];
            }
            unset($state['reservation'], $state['painter']);
        }
        $state['history'][] = $event;
        unset($state['job']);
        $state['current'] = null;
        $state['calling'] = false;
        $state['booked'] = null;
        $state['draft'] = '';
        $state['failed'] = false;
        if ($state['breakAfter']) {
            $state['breakAfter'] = false;
            $state['mode'] = 'break';
            $state['pausedAt'] = $now;

            return $state;
        }

        return $this->serve($state);
    }

    /**
     * @param  State  $state
     * @return State
     */
    private function serve(array $state): array
    {
        $next = WorkActivity::next($state['waiting']);
        $state['current'] = $next?->value;
        $state['mode'] = $next ? 'online' : 'caught-up';
        $state['began'] = now()->getTimestamp();
        $state['first'] = null;
        if ($next) {
            $state['waiting'][$next->value]--;
        }

        return $state;
    }
}
