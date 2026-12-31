<?php

use App\Actions\ContactCenter\PracticeSession;
use App\Enums\QueueSkipReason;
use App\Enums\WorkActivity;
use App\Models\ContactCenterSettings;
use App\Support\Queue\PracticeSchedule;
use App\Support\ServiceAreas\TerritoryCoverage;
use App\Models\Territory;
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
    public string $service = 'estimate';
    public string $reason = '';
    public string $street = '';
    public string $zip = '';
    public string $size = '';
    public bool $scopeConfirmed = false;

    public function mount(PracticeSession $sessions): void
    {
        $session = $sessions->read(Auth::user() ?? abort(403));
        $this->revision = $session['revision'];
        $this->message = $session['state']['draft'];
        $this->restoreJob($session['state']);
    }

    /** @param array<string,mixed> $state */
    private function restoreJob(array $state): void
    {
        $known = $state['current'] && $state['current'] !== WorkActivity::NewLead->value;
        $activity = WorkActivity::tryFrom((string) $state['current']);
        $sample = $this->sample($activity, $state['promise']);
        $this->street = $state['job']['street'] ?? $sample['address'] ?? '';
        $this->zip = $state['job']['zip'] ?? ($known ? '87110' : '');
        $this->size = $state['job']['size'] ?? ($known && $activity ? (PracticeSchedule::hasSmallBrushScope($activity, $state['promise']) ? 'small' : 'medium') : '');
        $this->scopeConfirmed = $state['job']['scopeConfirmed'] ?? false;
    }

    public function updatedZip(): void
    {
        $this->reset('slot', 'scopeConfirmed');
        $this->resetValidation('slot');
    }

    public function updatedSize(): void
    {
        $this->updatedZip();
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

    public function updatedService(): void
    {
        $this->reset('slot');
        $this->resetValidation('slot');
    }

    public function act(string $action, PracticeSession $sessions): void
    {
        $this->resetValidation();
        $input = match ($action) {
            'reply', 'fail', 'draft' => $this->message,
            'answered', 'unanswered', 'next', 'resolve', 'reschedule' => $this->note,
            'book', 'holdDay' => $this->slot,
            'skip' => $this->reason,
            default => '',
        };
        $job = ['street'=>mb_substr(trim($this->street),0,180), 'zip'=>trim($this->zip), 'size'=>$this->size, 'scopeConfirmed'=>$this->scopeConfirmed];
        $session = $sessions->apply(Auth::user() ?? abort(403), $this->revision, $action, $input, $job);
        $this->restoreJob($session['state']);
        $this->revision = $session['revision'];
        $this->dialSeconds = $session['newCall'] ? ContactCenterSettings::current()->auto_dial_seconds : 0;
        $this->dialAt = $this->dialSeconds ? now()->getTimestampMs() + $this->dialSeconds * 1000 : null;
        if (in_array($action, ['draft', 'fail'], true)) {
            $this->message = $session['state']['draft'];
        } elseif (in_array($action, ['book', 'holdDay', 'releaseDay', 'deposit'], true)) {
            $this->reset('slot');
        } elseif (! in_array($action, ['break', 'resume', 'endCall', 'call', 'pauseDial'], true)) {
            $this->reset('message', 'slot', 'reason', 'note', 'service');
        }
    }

    /** @return array<string,string>|null */
    private function sample(?WorkActivity $activity, bool $promise): ?array
    {
        $customer = $activity === WorkActivity::Callback && $promise ? WorkActivity::TextReply : $activity;
        return match ($customer) {
            WorkActivity::NewLead => [
                'name' => 'Jamie Rivera', 'phone' => '(505) 555-0100', 'email' => 'jamie@example.test',
                'address' => '', 'project' => 'Project to confirm', 'origin' => 'Facebook',
                'scope' => 'Ask what needs painting and how much work is involved.',
                'why' => 'The form only supplied a name, phone and email. Confirm the job address and scope.',
                'event' => 'Facebook inquiry',
                'message' => 'Requested a call about painting.',
                'script' => 'What would you like painted? What is the job address and ZIP? How many rooms or surfaces are involved?',
            ],
            WorkActivity::MissedCall => [
                'name' => 'Alex Morgan', 'phone' => '(505) 555-0101', 'email' => 'alex@example.test',
                'address' => '22 Example Drive', 'project' => 'Kitchen cabinets', 'origin' => 'Phone',
                'scope' => 'Cabinet doors and frames',
                'why' => 'Two missed calls from the same number. The voicemail asks about cabinet finishes.',
                'event' => 'Two missed calls · Voicemail',
                'message' => 'We’re looking to brighten up our oak cabinets. Can someone call me back?',
                'script' => 'How many doors and drawers do you have? What finish are you looking for?',
            ],
            WorkActivity::TextReply => [
                'name' => 'Taylor Reed', 'phone' => '(505) 555-0102', 'email' => 'taylor@example.test',
                'address' => '14 Demo Court', 'project' => 'Interior walls', 'origin' => 'Referral',
                'scope' => 'Bedroom walls and trim touch-ups',
                'why' => 'Call today to discuss trim, even if the visit is booked.',
                'event' => 'Customer text',
                'message' => 'Can we schedule the estimate for Thursday morning?',
                'script' => 'Which trim pieces need work? Is the paint already on site?',
            ],
            WorkActivity::Callback => [
                'name' => 'Robin Chen', 'phone' => '(505) 555-0103', 'email' => 'robin@example.test',
                'address' => '6 Sample Lane', 'project' => 'Deck staining', 'origin' => 'Website',
                'scope' => 'Deck cleaning and stain',
                'why' => 'Call today after the homeowner has chosen a stain.',
                'event' => 'Previous call · Stain selection',
                'message' => 'We picked a cedar tone. I’d like to review the prep before we set a date.',
                'script' => 'Which stain did you choose, and when was the deck last treated?',
            ],
            WorkActivity::Warm => [
                'name' => 'Jordan Lee', 'phone' => '(505) 555-0104', 'email' => 'jordan@example.test',
                'address' => '45 Example Circle', 'project' => 'Living room', 'origin' => 'Website',
                'scope' => 'Living room baseboards and door trim',
                'why' => 'First call went to voicemail. The next attempt is due.',
                'event' => 'First attempt · Left voicemail',
                'message' => 'I just need some trim touched up. Can you send someone this week?',
                'script' => 'How much trim needs attention? Do you already have the paint?',
            ],
            WorkActivity::Cancelled => [
                'name' => 'Riley Park', 'phone' => '(505) 555-0105', 'email' => 'riley@example.test',
                'address' => '8 Demo Place', 'project' => 'Exterior trim', 'origin' => 'Referral',
                'scope' => 'Fascia and exterior window trim',
                'why' => 'Homeowner cancelled because of travel. Offer a new visit.',
                'event' => 'Estimate cancelled by customer',
                'message' => 'I’ll be out of town. Can we find another time for the walkthrough?',
                'script' => 'Are you back in town? What day works for a new visit?',
            ],
            WorkActivity::Rehash => [
                'name' => 'Casey Ellis', 'phone' => '(505) 555-0106', 'email' => 'casey@example.test',
                'address' => '30 Sample Road', 'project' => 'Interior repaint', 'origin' => 'Past estimate',
                'scope' => 'Interior repaint or a smaller brush touch-up',
                'why' => 'Previous estimate was $3,200. Budget was the concern. Discuss a smaller scope.',
                'event' => 'Estimate presented · $3,200',
                'message' => 'Could we do just the doors and baseboards for now? I’d like to keep the cost down.',
                'script' => 'Which areas matter most if we reduce the scope?',
            ],
            WorkActivity::Aged => [
                'name' => 'Sam Brooks', 'phone' => '(505) 555-0107', 'email' => 'sam@example.test',
                'address' => '17 Example Way', 'project' => 'Garage', 'origin' => 'Past inquiry',
                'scope' => 'Garage walls and ceiling',
                'why' => 'Management reopened this older inquiry for follow-up.',
                'event' => 'Earlier inquiry · Garage',
                'message' => 'We put the project off until we could clear the garage. It’s empty now.',
                'script' => 'Are you still considering painting the garage?',
            ],
            null => null,
        };
    }

    /** @return array<string,mixed> */
    public function with(): array
    {
        $session = app(PracticeSession::class)->read(Auth::user() ?? abort(403));
        $state = $session['state'];
        $activity = WorkActivity::tryFrom((string) $state['current']);
        $sample = $this->sample($activity, $state['promise']);
        $thread = $activity === WorkActivity::Callback && $state['promise']
            ? collect($state['history'])->firstWhere('type', WorkActivity::TextReply->value)
            : null;
        $configured = Territory::query()->exists();
        $coverage = TerritoryCoverage::lookup($this->zip, $this->size);
        $ready = ! $configured || ($coverage->issue === null && trim($this->street) !== '' && $this->size !== '');
        $painter = $this->service === 'painter' || isset($state['heldDay']);
        $restricted = $coverage->territory->large_only ?? false;
        $needsScope = $activity && ! $restricted && $activity !== WorkActivity::MissedCall && ! PracticeSchedule::hasSmallBrushScope($activity, $state['promise']);
        $painterIssue = $restricted ? __('Large jobs only. This territory does not offer painter days.')
            : ($activity ? PracticeSchedule::painterIssue($activity, $state['promise'], $this->size, $this->scopeConfirmed) : null);
        $painterEligible = $activity && $painterIssue === null && $ready;
        $openings = PracticeSchedule::openings($painter, array_column($state['history'], 'reservation'));
        $bookings = collect($state['history'])->whereNotNull('booking');
        $painterCount = $bookings->where('painter', true)->count() + (int) ($state['painter'] ?? false);
        $estimateCount = $bookings->count() + (int) ($state['booked'] !== null) - $painterCount;
        $remaining = isset($state['endedAt'])
            ? $state['endedAt'] + PracticeSession::AFTER_CALL_SECONDS - now()->getTimestamp()
            : null;

        return ['state' => $state, 'activity' => $activity, 'sample' => $sample, 'remaining' => $remaining,
            'thread' => $thread, 'painterEligible' => $painterEligible, 'painter' => $painter,
            'needsScope' => $needsScope, 'painterIssue' => $painterIssue,
            'openings' => $openings, 'estimateCount' => $estimateCount, 'painterCount' => $painterCount,
            'callCount' => collect($state['history'])->filter(fn ($event) => $event['type'] !== WorkActivity::TextReply->value && ! str_starts_with($event['result'], 'Skipped ·'))->count() + (int) ($state['calling'] || $remaining !== null),
            'coverage'=>$coverage, 'ready'=>$ready, 'configured'=>$configured,
            'canBook' => $ready && (! $painter || $painterEligible) && ($state['calling'] || $remaining !== null || $activity === WorkActivity::TextReply),
            'next' => WorkActivity::next($state['waiting']), 'stale' => $session['revision'] !== $this->revision];
    }
}; ?>

<div class="@container mx-auto flex w-full max-w-[96rem] flex-col gap-4" data-test="practice-workspace"
    x-data="{ expanded: false }" x-bind:data-setter-focus="expanded ? 'on' : null" x-on:keydown.escape.window="expanded = false">
    <header class="flex flex-wrap items-center justify-between gap-3">
        <div class="flex flex-wrap items-center gap-2">
            <flux:heading size="xl" level="1">{{ __('Setter workspace') }}</flux:heading>
            <flux:badge color="amber" size="sm">{{ __('Practice') }}</flux:badge>
        </div>
        <div class="flex flex-wrap gap-2">
            <flux:button size="sm" x-on:click="expanded = !expanded" x-bind:aria-pressed="expanded">
                <span x-text="expanded ? 'Exit focus mode' : 'Focus mode'">{{ __('Focus mode') }}</span>
            </flux:button>
            <flux:button :href="route('marketing.call_center.queue')" wire:navigate icon="arrow-left" size="sm">{{ __('Call Queue') }}</flux:button>
        </div>
    </header>
    <flux:error name="workspace" />
    @if ($stale)
        <flux:callout variant="warning"><flux:callout.text>{{ __('This session changed. Refresh before continuing.') }}</flux:callout.text></flux:callout>
    @else
        <div class="flex flex-wrap items-center gap-3 rounded-xl bg-ink px-4 py-3 text-white">
            <span class="flex items-center gap-2 text-sm">
                <span @class(['size-2 rounded-full', 'bg-emerald-300' => $state['mode'] === 'online', 'bg-zinc-400' => $state['mode'] !== 'online'])></span>
                {{ $state['mode'] === 'online' ? __('Online') : __('Practice') }}
            </span>
            <h2 class="mr-auto font-semibold text-white" role="status">{{ $state['mode'] === 'break' ? __('On break') : ($activity?->value ?? ($state['mode'] === 'offline' ? __('Offline') : __('Caught up'))) }}</h2>
            @if ($state['mode'] === 'online')
                <span wire:key="timer-{{ $state['began'] }}-{{ count($state['history']) }}" class="font-medium tabular-nums text-banana"
                    x-data="{ seconds: {{ max(0, now()->timestamp - $state['began']) }}, timer: null, init() { this.timer = setInterval(() => this.seconds++, 1000) }, destroy() { clearInterval(this.timer) } }"
                    x-text="Math.floor(seconds / 60) + ':' + String(seconds % 60).padStart(2, '0')"></span>
                <flux:button x-on:click="$dispatch('stop-practice-dial')" wire:click="act('break')" size="sm" icon="pause">{{ $state['breakAfter'] ? __('Cancel break') : ($state['calling'] || $remaining !== null || $state['booked'] ? __('Break after wrap-up') : __('Take break')) }}</flux:button>
            @endif
        </div>
        <div class="flex flex-wrap items-center justify-between gap-x-4 gap-y-2 rounded-xl border border-zinc-200 bg-card px-4 py-2.5 text-sm tabular-nums @min-[54rem]:sticky @min-[54rem]:top-0 @min-[54rem]:z-10">
            <div class="flex flex-wrap items-center gap-2">
                <span class="text-zinc-600">{{ __('Up next') }}</span>
                <strong>{{ $next?->value ?? __('None') }}</strong>
                <span class="text-zinc-600">{{ __(':count waiting', ['count' => array_sum($state['waiting'])]) }}</span>
            </div>
            <div class="flex flex-wrap items-center gap-x-4 gap-y-2">
                <span class="flex items-center gap-2">
                    {{ __(':count completed', ['count' => count($state['history'])]) }}
                    <progress class="h-2 w-16 accent-wall-teal" aria-label="{{ __('Practice progress') }}"
                        value="{{ count($state['history']) }}" max="{{ count($state['history']) + array_sum($state['waiting']) + (int) ($activity !== null) }}"></progress>
                </span>
                <span>{{ __('Calls') }} <strong>{{ $callCount }}</strong></span>
                <span>{{ __('Estimates') }} <strong>{{ $estimateCount }}</strong></span>
                <span>{{ __('Painter days') }} <strong>{{ $painterCount }}</strong></span>
                <span class="flex items-center gap-1.5 text-wall-teal"><flux:icon.trophy class="size-4" /> {{ __('0 XP') }}</span>
                <span class="flex items-center gap-1.5"><flux:icon.gift class="size-4" /> {{ __('0 boxes') }}</span>
            </div>
        </div>
        @if ($state['mode'] !== 'online')
            <div class="flex flex-col items-start gap-4 rounded-xl border border-zinc-200 bg-white p-6 sm:p-9">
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
            <div class="grid items-start gap-3 @min-[54rem]:grid-cols-[minmax(12rem,0.85fr)_minmax(0,1.65fr)_minmax(15rem,1fr)]"
                wire:key="work-{{ count($state['history']) }}">
                <aside class="min-w-0 space-y-4 rounded-xl border border-zinc-200 bg-white p-4 shadow-xs">
                    <div class="flex flex-wrap items-center gap-3">
                        <span class="grid size-11 shrink-0 place-items-center rounded-full bg-cream font-semibold text-ink">{{ \Illuminate\Support\Str::initials($sample['name']) }}</span>
                        <div>
                            <flux:heading size="lg">{{ $sample['name'] }}</flux:heading>
                            <flux:text size="sm">{{ $sample['origin'] }}</flux:text>
                        </div>
                    </div>
                    <div class="space-y-1 text-sm">
                        <strong class="tabular-nums">{{ $sample['phone'] }}</strong>
                        <p class="wrap-anywhere">{{ $sample['email'] }}</p>
                        @unless ($configured)
                            <p>{{ $sample['address'] }}</p>
                        @endunless
                        <flux:text size="sm">{{ __('Mountain time') }}</flux:text>
                    </div>
                    @if ($configured || $activity === WorkActivity::NewLead)
                        <fieldset class="space-y-3 border-t border-zinc-200 pt-3" @disabled($state['booked'] || isset($state['heldDay']))>
                            <flux:input size="sm" wire:model.blur="street" label="Job address" maxlength="180" autocomplete="off" />
                            <flux:input size="sm" wire:model.live.debounce.300ms="zip" label="Job ZIP" inputmode="numeric" maxlength="10" autocomplete="off" />
                            <flux:select size="sm" wire:model.live="size" label="Project size">
                                <flux:select.option value="">{{ __('Ask about scope') }}</flux:select.option>
                                @foreach (['small','medium','large'] as $choice)
                                    <flux:select.option :value="$choice">{{ ucfirst($choice) }}</flux:select.option>
                                @endforeach
                            </flux:select>
                            <div role="status" @class(['rounded-lg p-3 text-sm', 'bg-amber-50 text-amber-900'=>$coverage->issue, 'bg-teal-50 text-teal-900'=>!$coverage->issue])>
                                <strong>{{ $coverage->label }}</strong>
                                @if ($coverage->issue)<p>{{ $coverage->issue }}</p>@endif
                            </div>
                        </fieldset>
                    @endif
                    <div class="space-y-1 border-t border-zinc-200 pt-4">
                        <flux:heading>{{ $sample['project'] }}</flux:heading>
                        <p class="text-sm">{{ $sample['scope'] }}</p>
                    </div>
                    <div class="space-y-1 rounded-lg bg-cream p-3 text-sm">
                        @if ($activity === WorkActivity::TextReply)
                            <strong>{{ __('Callback due today') }}</strong>
                            <p>{{ __('Discuss trim even if the visit is booked.') }}</p>
                        @else
                            <strong>{{ $activity === WorkActivity::Callback ? __('Callback promise') : __('Why this is due') }}</strong>
                            <p>{{ $sample['why'] }}</p>
                        @endif
                    </div>
                </aside>
                <section class="flex min-w-0 flex-col gap-4 rounded-xl border border-zinc-200 bg-white p-4 shadow-xs @min-[54rem]:self-stretch">
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <flux:heading size="lg">{{ __('Conversation') }}</flux:heading>
                        <flux:badge color="teal" size="sm">{{ $remaining !== null ? __('Wrap-up') : ($state['calling'] ? __('On call') : $activity->value) }}</flux:badge>
                    </div>
                    @if ($activity === WorkActivity::TextReply || $thread)
                        <div class="max-w-[92%] rounded-xl rounded-bl-sm bg-zinc-100 p-3 text-sm">
                            <div class="mb-1 font-semibold text-wall-teal">{{ __('Customer text') }}</div>
                            {{ $sample['message'] }}
                        </div>
                        @if ($thread)
                            <div class="max-w-[92%] self-end rounded-xl rounded-br-sm bg-teal-50 p-3 text-sm wrap-anywhere">
                                <strong>{{ __('Previous activity') }}</strong>
                                <p>{{ $thread['result'] }}</p>
                            </div>
                        @endif
                    @else
                        <div class="flex items-center justify-center gap-2 text-xs text-zinc-600">
                            <flux:icon.clock class="size-4" />
                            {{ $sample['event'] }}
                        </div>
                        <div class="max-w-[92%] rounded-xl rounded-bl-sm bg-zinc-100 p-3 text-sm">
                            <strong class="text-wall-teal">{{ $sample['name'] }}</strong>
                            <p class="mt-1">{{ $sample['message'] }}</p>
                        </div>
                    @endif
                    <div class="mt-auto space-y-4 border-t border-zinc-200 pt-4">
                        @if ($state['booked'])
                            <flux:heading size="lg">{{ ($state['painter'] ?? false) ? __('Painter for a Day booked') : __('Practice estimate booked') }} · {{ $state['booked'] }}</flux:heading>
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
                            </div>
                        @endif
                        @if ($state['calling'] || $remaining !== null)
                            <flux:textarea wire:model="note" :label="__('Call notes (optional)')" rows="2" maxlength="1000" />
                        @endif
                        @if ($state['calling'])
                            <div class="flex flex-wrap items-center justify-between gap-3">
                                <flux:heading>{{ __('Practice call in progress') }}</flux:heading>
                            </div>
                            <div class="flex flex-wrap items-center gap-2" x-data="{ muted: false, held: false }">
                                <flux:button x-on:click="muted = !muted" x-bind:aria-pressed="muted" icon="microphone"><span x-text="muted ? 'Unmute' : 'Mute'"></span></flux:button>
                                <flux:button x-on:click="held = !held" x-bind:aria-pressed="held" icon="pause"><span x-text="held ? 'Resume' : 'Hold'"></span></flux:button>
                                <flux:button variant="danger" icon="phone-x-mark" wire:click="act('endCall')">{{ __('End practice call') }}</flux:button>
                            </div>
                        @elseif (isset($state['heldDay']))
                            <flux:text>{{ __('Confirm or release the painter day in Book before finishing this activity.') }}</flux:text>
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
                    </div>
                </section>
                @include('partials.practice-booking')
            </div>
        @endif
        <p class="text-sm text-zinc-600">{{ __('Use fictional details only. Calls, messages and bookings stay in practice. No points or loot boxes are awarded.') }}</p>
        <details class="rounded-xl border border-zinc-200 bg-card p-4">
            <summary class="cursor-pointer text-sm font-semibold">{{ __('Queue details') }} · {{ __(':total completed', ['total' => count($state['history'])]) }} · {{ __(':time s on break', ['time' => $state['breakSeconds']]) }}</summary>
            <ol class="mt-3 grid gap-1 sm:grid-cols-2">
                @foreach (WorkActivity::cases() as $type)
                    <li @class(['flex justify-between gap-2 rounded-lg px-2 py-2 text-sm', 'bg-cream font-semibold text-wall-teal' => $type === $next, 'text-zinc-600' => $type !== $next])>
                        <span>{{ $type->value }}</span><span class="tabular-nums">{{ $state['waiting'][$type->value] }}</span>
                    </li>
                @endforeach
            </ol>
        </details>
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
