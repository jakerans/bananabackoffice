<?php

namespace App\Actions\ContactCenter;

use App\Enums\QueueSkipReason;
use App\Enums\WorkActivity;
use App\Models\User;
use App\Support\Queue\QueueEligibility;
use App\Support\Queue\QueueTransaction;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * A private, restartable rehearsal. Only a setter's current run is retained.
 * No customer identifiers, telephony clients or calendar actions enter this path.
 *
 * @phpstan-type State array{mode:string, waiting:array<string,int>, current:?string, began:int, first:?int,
 *   breakAfter:bool, pausedAt:?int, breakSeconds:int, calling:bool, endedAt?:int, failed:bool, draft:string,
 *   booked:?string, promise:bool, history:list<array{type:string, result:string, at:int, seconds:int,
 *   response:?int, afterCallSeconds?:int, note?:string}>}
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

    /** @return array{revision:int, state:State, newCall:bool} */
    public function apply(User $user, int $revision, string $action, string $input = ''): array
    {
        return $this->transaction->run(function () use ($user, $revision, $action, $input): array {
            $actor = User::query()->lockForUpdate()->findOrFail($user->id);
            $session = $this->read($actor);
            if ($session['revision'] !== $revision) {
                throw ValidationException::withMessages(['workspace' => __('This practice session changed in another tab. Refresh to see the current activity.')]);
            }

            $state = $this->advance($session['state'], $action, trim($input));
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

        if ($state['calling'] && $action !== 'book') {
            $this->requireAction($action === 'endCall');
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

        if ($state['booked'] !== null) {
            if ($type === WorkActivity::Callback) {
                $this->requireAction(in_array($action, ['resolve', 'reschedule'], true));
                $state['promise'] = false;

                return $this->complete($state, 'Estimate booked · '.$state['booked'].($action === 'resolve'
                    ? ' · Callback resolved' : ' · Callback moved to tomorrow'), $input);
            }

            $this->requireAction($action === 'next' || ($action === 'resolve' && $type === WorkActivity::TextReply));
            if ($action === 'resolve') {
                $state['promise'] = false;
                $state['waiting'][WorkActivity::Callback->value]--;
            }

            return $this->complete($state, 'Estimate booked · '.$state['booked'].($type === WorkActivity::TextReply
                ? ($state['promise'] ? ' · Callback kept' : ' · Callback resolved') : ''), $input);
        }

        if ($action === 'book') {
            $this->requireAction($dialed || $type === WorkActivity::TextReply);
            validator(['slot' => $input], ['slot' => ['required', 'date_format:Y-m-d\TH:i', 'after:now']])->validate();
            $state['booked'] = str_replace('T', ' ', $input);

            return $state;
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
        $state['history'][] = $event;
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
