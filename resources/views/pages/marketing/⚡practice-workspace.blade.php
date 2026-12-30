<?php

use App\Actions\ContactCenter\PracticeSession;
use App\Enums\QueueSkipReason;
use App\Enums\WorkActivity;
use App\Models\ContactCenterSettings;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Locked;
use Livewire\Component;

return new class extends Component {
    #[Locked]
    public int $revision = 0;

    #[Locked]
    public int $dialSeconds = 0;

    #[Locked]
    public ?int $dialAt = null;

    public string $message = '';
    public string $note = '';
    public string $slot = '';
    public string $reason = '';

    public function mount(PracticeSession $sessions): void
    {
        $session = $sessions->read(Auth::user() ?? abort(403));
        $this->revision = $session['revision'];
        $this->message = $session['state']['draft'];
    }

    public function autoDial(int $revision, PracticeSession $sessions): void
    {
        if ($revision !== $this->revision || $this->dialAt === null || now()->getTimestampMs() < $this->dialAt) {
            return;
        }

        if (ContactCenterSettings::current()->auto_dial_seconds !== $this->dialSeconds) {
            $this->reset('dialSeconds', 'dialAt');

            return;
        }

        $this->act('call', $sessions);
    }

    public function act(string $action, PracticeSession $sessions): void
    {
        $this->resetValidation();
        $input = match ($action) {
            'reply', 'fail', 'draft' => $this->message,
            'answered', 'unanswered', 'next', 'resolve', 'reschedule' => $this->note,
            'book' => $this->slot,
            'skip' => $this->reason,
            default => '',
        };
        $session = $sessions->apply(Auth::user() ?? abort(403), $this->revision, $action, $input);
        $this->revision = $session['revision'];
        $this->dialSeconds = $session['newCall'] ? ContactCenterSettings::current()->auto_dial_seconds : 0;
        $this->dialAt = $this->dialSeconds ? now()->getTimestampMs() + $this->dialSeconds * 1000 : null;
        if (in_array($action, ['draft', 'fail'], true)) {
            $this->message = $session['state']['draft'];
        } elseif (! in_array($action, ['break', 'resume', 'endCall'], true)) {
            $this->reset('message', 'slot', 'reason');
            if ($action !== 'book') {
                $this->reset('note');
            }
        }
    }

    /** @return array<string,mixed> */
    public function with(): array
    {
        $session = app(PracticeSession::class)->read(Auth::user() ?? abort(403));
        $state = $session['state'];
        $activity = WorkActivity::tryFrom((string) $state['current']);
        $sample = match ($activity) {
            WorkActivity::NewLead => ['Jamie Rivera', 'Exterior repaint', 'Just requested a quote for a two-story stucco home. Mornings work best.'],
            WorkActivity::MissedCall => ['Alex Morgan', 'Kitchen cabinets', 'Two missed calls from the same number. The voicemail asks about cabinet finishes.'],
            WorkActivity::TextReply => ['Taylor Reed', 'Interior walls', 'Can we schedule the estimate for Thursday morning?'],
            WorkActivity::Callback => $state['promise']
                ? ['Taylor Reed', 'Interior walls', 'Call today to discuss trim, even if the visit is booked.']
                : ['Robin Chen', 'Deck staining', 'Call today after the homeowner has chosen a stain.'],
            WorkActivity::Warm => ['Jordan Lee', 'Living room', 'First call went to voicemail. The next attempt is due.'],
            WorkActivity::Cancelled => ['Riley Park', 'Exterior trim', 'Homeowner cancelled because of travel. Offer a new visit.'],
            WorkActivity::Rehash => ['Casey Ellis', 'Interior repaint', 'Previous estimate was $3,200. Budget was the concern. Discuss a smaller scope.'],
            WorkActivity::Aged => ['Sam Brooks', 'Garage', 'Management reopened this older inquiry for follow-up.'],
            null => null,
        };

        $remaining = isset($state['endedAt'])
            ? $state['endedAt'] + PracticeSession::AFTER_CALL_SECONDS - now()->getTimestamp()
            : null;

        return ['state' => $state, 'activity' => $activity, 'sample' => $sample, 'remaining' => $remaining,
            'next' => WorkActivity::next($state['waiting']), 'stale' => $session['revision'] !== $this->revision];
    }
}; ?>

<div class="mx-auto flex w-full max-w-6xl flex-col gap-5" data-test="practice-workspace">
    <header class="flex flex-wrap items-center justify-between gap-3">
        <div>
            <div class="flex flex-wrap items-center gap-2">
                <flux:heading size="xl" level="1">{{ __('Setter workspace') }}</flux:heading>
                <flux:badge color="amber" size="sm">{{ __('Practice') }}</flux:badge>
            </div>
            <flux:subheading>{{ __('Use fictional details only. Calls, messages and bookings stay in practice.') }}</flux:subheading>
        </div>
        <flux:button :href="route('marketing.call_center.queue')" wire:navigate icon="arrow-left" size="sm">{{ __('Call Queue') }}</flux:button>
    </header>
    <flux:error name="workspace" />
    @if ($stale)
        <flux:callout variant="warning"><flux:callout.text>{{ __('This session changed. Refresh before continuing.') }}</flux:callout.text></flux:callout>
    @else
        <div class="grid items-start gap-5 lg:grid-cols-[minmax(0,1fr)_18rem]">
            <section class="min-w-0 overflow-hidden rounded-xl border border-zinc-200 bg-white shadow-xs">
                <div class="flex flex-wrap items-center gap-3 border-b border-zinc-200 bg-card px-5 py-4">
                    <span @class(['size-2.5 rounded-full', 'bg-wall-teal' => $state['mode'] === 'online', 'bg-zinc-400' => $state['mode'] !== 'online'])></span>
                    <h2 class="mr-auto font-semibold text-ink" role="status">{{ $state['mode'] === 'break' ? __('On break') : ($activity?->value ?? ($state['mode'] === 'offline' ? __('Offline') : __('Caught up'))) }}</h2>
                    @if ($state['mode'] === 'online')
                        <span wire:key="timer-{{ $state['began'] }}-{{ count($state['history']) }}" class="font-medium tabular-nums text-wall-teal"
                            x-data="{ seconds: {{ max(0, now()->timestamp - $state['began']) }}, timer: null, init() { this.timer = setInterval(() => this.seconds++, 1000) }, destroy() { clearInterval(this.timer) } }"
                            x-text="Math.floor(seconds / 60) + ':' + String(seconds % 60).padStart(2, '0')"></span>
                        <flux:button x-on:click="$dispatch('stop-practice-dial')" wire:click="act('break')" size="sm" icon="pause">{{ $state['breakAfter'] ? __('Cancel break') : ($state['calling'] || $remaining !== null || $state['booked'] ? __('Break after wrap-up') : __('Take break')) }}</flux:button>
                    @endif
                </div>
                @if ($state['mode'] !== 'online')
                    <div class="flex flex-col items-start gap-4 p-6 sm:p-9">
                        <div class="rounded-xl bg-banana p-3"><flux:icon.phone /></div>
                        @if ($state['mode'] === 'break')
                            <flux:heading size="xl">{{ __('Your place is saved') }}</flux:heading>
                            <flux:button variant="primary" wire:click="act('resume')" icon="play">{{ __('Resume practice') }}</flux:button>
                        @else
                            <flux:heading size="xl">{{ $state['mode'] === 'offline' ? __('Ready for your first call?') : __('All practice activities complete') }}</flux:heading>
                            <flux:text>{{ $state['mode'] === 'offline' ? __('Start with a new inquiry, return a missed call, then handle a text from a homeowner who also has a callback due.') : __('Review your outcomes below. A new run replaces this practice history.') }}</flux:text>
                            <flux:button variant="primary" wire:click="act('start')" icon="play">{{ $state['mode'] === 'offline' ? __('Start practice') : __('Start another run') }}</flux:button>
                        @endif
                    </div>
                @else
                    <div class="space-y-5 p-5 sm:p-6" wire:key="work-{{ count($state['history']) }}">
                        <div class="flex items-center gap-3">
                            <div class="grid size-12 shrink-0 place-items-center rounded-full bg-cream font-semibold text-ink">{{ \Illuminate\Support\Str::initials($sample[0]) }}</div>
                            <div>
                                <flux:heading size="xl">{{ $sample[0] }}</flux:heading>
                                <flux:text>{{ $sample[1] }}</flux:text>
                            </div>
                        </div>
                        <div class="rounded-lg border-l-4 border-wall-teal bg-zinc-50 p-4 text-sm text-ink">
                            <div class="mb-1 font-semibold text-wall-teal">{{ $activity === WorkActivity::TextReply ? __('Customer text') : __('Why this is due') }}</div>
                            {{ $sample[2] }}
                        </div>
                        @if ($activity === WorkActivity::TextReply)
                            <div class="flex items-start gap-2 text-sm text-ink"><flux:icon.clock class="size-5 shrink-0" /> {{ __('Callback due today · Discuss trim even if the visit is booked.') }}</div>
                        @endif
                        @if ($state['booked'])
                            <flux:heading size="lg">{{ __('Practice estimate booked') }} · {{ $state['booked'] }}</flux:heading>
                        @endif
                        @if ($remaining !== null)
                            <div wire:key="wrap-{{ count($state['history']) }}" class="space-y-4">
                                <div class="rounded-lg bg-cream p-4" x-data="{
                                    left: {{ $remaining }},
                                    deadline: Date.now() + {{ $remaining }} * 1000,
                                    timer: null,
                                    init() {
                                        this.timer = setInterval(() => {
                                            this.left = Math.ceil((this.deadline - Date.now()) / 1000)
                                        }, 1000)
                                    },
                                    destroy() { clearInterval(this.timer) }
                                }">
                                    <div class="flex flex-wrap items-center justify-between gap-2 font-semibold text-ink">
                                        <span>{{ __('After-call work') }}</span>
                                        <span role="timer" class="tabular-nums" x-bind:class="{ 'text-amber-800': left <= 0 }">
                                            <span x-text="Math.floor(Math.abs(left) / 60) + ':' + String(Math.abs(left) % 60).padStart(2, '0')"></span>
                                            <span x-show="left < 0" x-cloak>{{ __('over') }}</span>
                                        </span>
                                    </div>
                                    <p class="mt-1 text-sm text-ink">{{ __('Save the outcome when ready. The next activity waits for you, even after the minute ends.') }}</p>
                                </div>
                                <flux:textarea wire:model="note" :label="__('Call notes (optional)')" rows="2" maxlength="1000" />
                            </div>
                        @endif
                        @if ($state['calling'])
                            <div class="flex flex-wrap items-center justify-between gap-3">
                                <flux:heading>{{ __('Practice call in progress') }}</flux:heading>
                                <flux:button variant="danger" icon="phone-x-mark" wire:click="act('endCall')">{{ __('End practice call') }}</flux:button>
                            </div>
                        @elseif ($state['booked'])
                            <div class="flex flex-wrap gap-2">
                                @if ($activity === WorkActivity::TextReply)
                                    <flux:button variant="primary" wire:click="act('next')">{{ __('Keep callback and continue') }}</flux:button>
                                    <flux:button wire:click="act('resolve')">{{ __('Resolve callback and continue') }}</flux:button>
                                @elseif ($activity === WorkActivity::Callback)
                                    <flux:button variant="primary" wire:click="act('resolve')">{{ __('Resolve callback and continue') }}</flux:button>
                                    <flux:button wire:click="act('reschedule')">{{ __('Move callback to tomorrow') }}</flux:button>
                                @else
                                    <flux:button variant="primary" wire:click="act('next')">{{ __('Next activity') }}</flux:button>
                                @endif
                            </div>
                        @else
                            @if ($activity === WorkActivity::TextReply)
                                @if ($state['failed'])
                                    <flux:text role="alert">{{ __('Practice delivery failed. Your draft is saved.') }}</flux:text>
                                @elseif ($state['draft'] !== '')
                                    <flux:text>{{ __('Draft saved') }}</flux:text>
                                @endif
                                <flux:textarea wire:model="message" :label="__('Reply')" rows="3" maxlength="1000" />
                                <div class="flex flex-wrap gap-2">
                                    <flux:button variant="primary" wire:click="act('reply')" icon="paper-airplane">{{ $state['failed'] ? __('Retry practice reply') : __('Send practice reply') }}</flux:button>
                                    <flux:button wire:click="act('draft')">{{ __('Save draft') }}</flux:button>
                                    <flux:button variant="ghost" wire:click="act('fail')">{{ __('Simulate failure') }}</flux:button>
                                </div>
                            @elseif ($remaining !== null)
                                <flux:heading>{{ __('Save the outcome') }}</flux:heading>
                                <div class="flex flex-wrap gap-2">
                                    <flux:button wire:click="act('answered')" variant="primary">{{ $activity === WorkActivity::Callback ? __('Resolve callback') : __('Connected') }}</flux:button>
                                    @if ($activity === WorkActivity::Callback)
                                        <flux:button wire:click="act('reschedule')">{{ __('Move to tomorrow') }}</flux:button>
                                    @else
                                        <flux:button wire:click="act('unanswered')">{{ __('No answer') }}</flux:button>
                                    @endif
                                </div>
                            @else
                                <div wire:key="dial-{{ $revision }}" class="flex flex-wrap items-center gap-3"
                                    x-data="{
                                        left: {{ $dialSeconds }},
                                        timer: null,
                                        init() {
                                            if (document.hidden || !this.left) return this.stop()
                                            this.timer = setInterval(() => {
                                                if (document.hidden || !this.$el.isConnected) return this.stop()
                                                if (--this.left === 0) {
                                                    this.stop()
                                                    this.$wire.autoDial({{ $revision }})
                                                }
                                            }, 1000)
                                        },
                                        stop() { clearInterval(this.timer); this.left = 0 },
                                        destroy() { this.stop() }
                                    }"
                                    x-on:stop-practice-dial.window="stop()"
                                    x-on:visibilitychange.document="if (document.hidden) stop()"
                                    x-on:pagehide.window="stop()"
                                    x-on:livewire:navigating.document="stop()">
                                    @if ($dialSeconds)
                                        <div x-show="left > 0" class="flex items-center gap-3 rounded-lg bg-cream px-3 py-2">
                                            <span class="font-medium tabular-nums text-ink" role="timer">
                                                {{ __('Practice call in') }} <span x-text="left">{{ $dialSeconds }}</span> s
                                            </span>
                                            <flux:button size="sm" icon="pause" x-on:click="stop()" wire:click="act('pauseDial')">{{ __('Pause') }}</flux:button>
                                        </div>
                                    @endif
                                    <flux:button variant="primary" icon="phone" x-on:click="stop()" wire:click="act('call')">{{ __('Start practice call') }}</flux:button>
                                </div>
                                @if ($activity !== WorkActivity::Callback)
                                    <details class="text-sm">
                                        <summary x-on:click="$dispatch('stop-practice-dial')" class="cursor-pointer font-medium">{{ __('Skip with a reason') }}</summary>
                                        <div class="mt-3 flex flex-wrap items-end gap-2">
                                            <flux:select wire:model="reason" :label="__('Reason')">
                                                <flux:select.option value="">{{ __('Choose a reason') }}</flux:select.option>
                                                @foreach (QueueSkipReason::cases() as $option)
                                                    @if (! $option->needsNote())
                                                        <flux:select.option :value="$option->value">{{ $option->label() }}</flux:select.option>
                                                    @endif
                                                @endforeach
                                            </flux:select>
                                            <flux:button wire:click="act('skip')">{{ __('Skip activity') }}</flux:button>
                                        </div>
                                    </details>
                                @endif
                            @endif
                        @endif
                        @if (! $state['booked'] && ($state['calling'] || $remaining !== null || $activity === WorkActivity::TextReply))
                            <form wire:submit="act('book')" class="flex flex-wrap items-end gap-3 border-t border-zinc-200 pt-4">
                                <div class="min-w-0 flex-1 basis-52">
                                    <flux:input wire:model="slot" type="datetime-local" :label="__('Estimate date and time (UTC)')" required />
                                </div>
                                <flux:button type="submit" icon="calendar-days">{{ __('Book practice estimate') }}</flux:button>
                            </form>
                        @endif
                    </div>
                @endif
            </section>
            <aside class="space-y-4 rounded-xl border border-zinc-200 bg-card p-5">
                <div class="flex items-center justify-between">
                    <flux:heading>{{ __('Up next') }}</flux:heading>
                    <flux:badge size="sm">{{ __(':count waiting', ['count' => array_sum($state['waiting'])]) }}</flux:badge>
                </div>
                <ol class="space-y-1">
                    @foreach (WorkActivity::cases() as $type)
                        <li @class(['flex justify-between gap-2 rounded-lg px-2 py-2 text-sm', 'bg-cream font-semibold text-wall-teal' => $type === $next, 'text-zinc-600' => $type !== $next])>
                            <span>{{ $type->value }}</span><span class="tabular-nums">{{ $state['waiting'][$type->value] }}</span>
                        </li>
                    @endforeach
                </ol>
                <div class="border-t border-zinc-200 pt-3 text-sm text-zinc-600">{{ __(':total completed', ['total' => count($state['history'])]) }} · {{ __(':time s on break', ['time' => $state['breakSeconds']]) }}</div>
            </aside>
        </div>
        @if ($state['history'])
            <section class="min-w-0 rounded-xl border border-zinc-200 bg-white p-5">
                <flux:heading size="lg">{{ __('Session history') }}</flux:heading>
                <ol class="mt-3 divide-y divide-zinc-100">
                    @foreach (array_reverse($state['history']) as $event)
                        <li class="grid gap-1 py-3 text-sm sm:grid-cols-[10rem_minmax(0,1fr)_auto]">
                            <strong>{{ $event['type'] }}</strong>
                            <div class="wrap-anywhere">
                                {{ $event['result'] }}
                                @if ($event['note'] ?? '')
                                    <p class="mt-1 whitespace-pre-wrap text-zinc-600">{{ $event['note'] }}</p>
                                @endif
                            </div>
                            <div class="tabular-nums text-zinc-600">
                                {{ __(':first s to act · :total s total', ['first' => $event['response'], 'total' => $event['seconds']]) }}
                                @isset ($event['afterCallSeconds'])
                                    <p>{{ __(':seconds s after-call work', ['seconds' => $event['afterCallSeconds']]) }}</p>
                                @endisset
                            </div>
                        </li>
                    @endforeach
                </ol>
            </section>
        @endif
    @endif
</div>
