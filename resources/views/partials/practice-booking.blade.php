<aside class="min-w-0 space-y-4 rounded-xl border border-zinc-200 bg-white p-4 shadow-xs" x-data="{ tool: 'booking' }">
    <div class="flex flex-wrap gap-4 border-b border-zinc-200 text-sm font-semibold">
        @foreach (['booking' => __('Book'), 'script' => __('Script'), 'today' => __('My shift')] as $key => $label)
            <button type="button" class="cursor-pointer border-b-3 pb-2 focus-visible:outline-wall-teal"
                x-on:click="tool = '{{ $key }}'" x-bind:aria-pressed="tool === '{{ $key }}'"
                x-bind:class="tool === '{{ $key }}' ? 'border-banana text-ink' : 'border-transparent text-zinc-600'">
                {{ $label }}
            </button>
        @endforeach
    </div>
    <div x-show="tool === 'booking'" class="space-y-3">
        @if ($state['booked'] || isset($thread['booking']))
            <flux:badge color="teal" size="sm">{{ __('Practice booking') }}</flux:badge>
            <flux:heading>{{ ($state['painter'] ?? $thread['painter'] ?? false) ? __('Painter for a Day') : __('Estimate visit') }}</flux:heading>
            <flux:text>{{ $state['booked'] ?? $thread['booking'] }}</flux:text>
            @if ($state['painter'] ?? $thread['painter'] ?? false)
                <flux:text>{{ __('75% deposit simulated. No charge made.') }}</flux:text>
            @endif
        @elseif (isset($state['heldDay']))
            <flux:heading>{{ __('Painter for a Day') }}</flux:heading>
            <div class="rounded-lg bg-cream p-3 text-sm" x-data="{
                seconds: {{ max(0, $state['holdUntil'] - now()->timestamp) }},
                timer: null,
                init() {
                    const deadline = Date.now() + this.seconds * 1000
                    this.timer = setInterval(() => {
                        this.seconds = Math.max(0, Math.ceil((deadline - Date.now()) / 1000))
                        if (!this.seconds) clearInterval(this.timer)
                    }, 1000)
                },
                destroy() { clearInterval(this.timer) }
            }">
                <strong>{{ $state['heldDay'] }} · {{ __('8 AM – 5 PM MT') }}</strong>
                <p x-show="seconds > 0">{{ __('Practice hold') }} · <span class="tabular-nums" x-text="Math.floor(seconds / 60) + ':' + String(seconds % 60).padStart(2, '0')"></span></p>
                <p x-show="seconds === 0" x-cloak>{{ __('Hold expired. Release the day to select again.') }}</p>
            </div>
            <flux:text>{{ __('Simulate the 75% deposit to confirm. No payment will be taken.') }}</flux:text>
            <div class="flex flex-col gap-2">
                <flux:button variant="primary" wire:click="act('deposit')">{{ __('Simulate deposit') }}</flux:button>
                <flux:button wire:click="act('releaseDay')">{{ __('Release day') }}</flux:button>
            </div>
        @else
            <div>
                <flux:heading size="lg">{{ $painter ? __('Painter for a Day') : __('Book an estimate') }}</flux:heading>
                <flux:text size="sm">{{ __('Sample openings · Mountain time') }}</flux:text>
            </div>
            @if ($painterEligible)
                <flux:select wire:model.live="service" :label="__('Booking type')" :disabled="! $canBook">
                    <flux:select.option value="estimate">{{ __('Standard · Estimate') }}</flux:select.option>
                    <flux:select.option value="painter">{{ __('Small · Painter for a Day') }}</flux:select.option>
                </flux:select>
            @endif
            @if ($painter)
                <p class="rounded-lg bg-cream p-3 text-sm text-ink">{{ __('Brush work only. Sell the day, with no guarantee of completion. Paint pickup counts toward the day.') }}</p>
            @endif
            <form wire:submit="act('{{ $painter ? 'holdDay' : 'book' }}')" wire:key="schedule-{{ $painter ? 'day' : 'estimate' }}" class="space-y-3">
                @forelse ($openings as $day => $times)
                    <fieldset @disabled(! $canBook)>
                        <legend class="mb-1 text-sm font-semibold text-ink">{{ $day }}</legend>
                        <div @class(['grid gap-1.5', 'grid-cols-2' => ! $painter])>
                            @foreach ($times as $value => $time)
                                <label class="flex min-h-9 cursor-pointer items-center justify-center rounded-lg border border-zinc-200 px-1 text-sm tabular-nums hover:bg-cream has-checked:border-wall-teal has-checked:bg-teal-50 has-checked:font-semibold has-checked:text-wall-teal has-focus-visible:ring-2 has-focus-visible:ring-wall-teal has-disabled:cursor-default">
                                    <input type="radio" class="sr-only" wire:model="slot" name="practice-slot" value="{{ $value }}" aria-label="{{ $day }} {{ $time }}" />
                                    {{ $time }}
                                </label>
                            @endforeach
                        </div>
                    </fieldset>
                @empty
                    <flux:text>{{ __('No sample openings left in this run.') }}</flux:text>
                @endforelse
                <flux:error name="slot" />
                @if ($canBook && $openings)
                    <flux:button type="submit" variant="primary" class="w-full">
                        {{ $painter ? __('Hold painter day') : __('Book practice estimate') }}
                    </flux:button>
                @elseif (! $ready)
                    <flux:text size="sm">{{ __('Confirm address, coverage and project size to select a time.') }}</flux:text>
                @elseif (! $canBook)
                    <flux:text size="sm">{{ __('Start the practice call to select a time.') }}</flux:text>
                @endif
            </form>
        @endif
    </div>
    <div x-show="tool === 'script'" x-cloak class="space-y-3">
        <flux:heading>{{ $sample['project'] }}</flux:heading>
        <p class="border-l-3 border-wall-teal pl-3">{{ $sample['script'] }}</p>
        @if ($painterEligible)
            <flux:heading>{{ __('Painter for a Day') }}</flux:heading>
            <flux:text>{{ __('Confirm brush work only, no ladder above 14 feet, no spraying, cabinets, limewash, specialty stain or primer. Standard prep is included. Paint is supplied by the customer or billed at retail.') }}</flux:text>
        @endif
    </div>
    <div x-show="tool === 'today'" x-cloak class="space-y-3">
        <flux:heading>{{ __('Practice run') }}</flux:heading>
        @foreach ([__('Calls') => $callCount, __('Estimates') => $estimateCount, __('Painter days') => $painterCount, __('Completed') => count($state['history'])] as $label => $count)
            <div class="flex justify-between border-b border-zinc-100 pb-2 text-sm"><span>{{ $label }}</span><strong>{{ $count }}</strong></div>
        @endforeach
        <flux:text size="sm">{{ __('Practice does not award points or loot boxes.') }}</flux:text>
    </div>
</aside>
