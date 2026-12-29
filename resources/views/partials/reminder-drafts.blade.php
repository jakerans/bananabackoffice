@php
    $events = \App\Support\Queue\ReminderDrafts::EVENTS;
    $event = $events[$reminderEvent];
    $drafts = $this->current->reminder_drafts ?? [];
@endphp

<div class="grid items-start gap-5 lg:grid-cols-[minmax(0,1fr)_19rem]">
    <form wire:submit="saveDraft" class="flex min-w-0 flex-col gap-5 rounded-xl border border-zinc-200 bg-card p-4 sm:p-6">
        <div>
            <div class="flex flex-wrap items-center justify-between gap-2">
                <h2 class="font-nav text-lg font-semibold">{{ __('Customer reminders') }}</h2>
                <flux:badge color="amber" size="sm">{{ __('Delivery off') }}</flux:badge>
            </div>
            <p class="mt-2 text-sm text-zinc-600">{{ __('Saving a draft does not contact customers or change the call queue. Use general wording without customer details.') }}</p>
        </div>
        <flux:select wire:model.live="reminderEvent" :label="__('Trigger')">
            @foreach ($events as $key => $example)
                <option value="{{ $key }}">{{ __($example['label']) }}{{ isset($drafts[$key]) ? ' · '.__('Saved') : '' }}</option>
            @endforeach
        </flux:select>
        <div wire:key="draft-{{ $reminderEvent }}" class="flex min-w-0 flex-col gap-4">
            <div>
                <flux:input type="number" min="0" max="720" step="1" required wire:model="hours.{{ $reminderEvent }}"
                    :label="__('Hours :timing', ['timing' => __($event['timing'])])" class="max-w-40" />
                <flux:error name="reminderHours" />
            </div>
            <div>
                <flux:textarea wire:model="messages.{{ $reminderEvent }}" rows="4" maxlength="1000" required
                    :label="__('Message')" :description="__('Use {first_name} for the customer’s first name.')" />
                <flux:error name="reminderMessage" />
            </div>
            <div class="rounded-lg bg-wall-teal/5 p-4">
                <h3 class="text-sm font-semibold text-wall-teal">{{ __('Preview for Alex') }}</h3>
                <p class="mt-1 whitespace-pre-line wrap-anywhere" x-text="String($wire.messages['{{ $reminderEvent }}'] ?? '').replaceAll('{first_name}', 'Alex')"></p>
            </div>
        </div>
        <div class="flex flex-wrap items-center justify-between gap-3 border-t border-zinc-200 pt-4">
            <p class="text-sm text-zinc-600">{{ isset($drafts[$reminderEvent]) ? __('Saved draft') : __('Example wording') }}
                <span wire:dirty wire:target="hours.{{ $reminderEvent }},messages.{{ $reminderEvent }}">{{ __(' · Unsaved changes') }}</span>
            </p>
            <flux:button type="submit" variant="primary" wire:loading.attr="disabled">{{ __('Save draft') }}</flux:button>
        </div>
    </form>
    <aside class="grid gap-4">
        <section class="rounded-xl border border-zinc-200 bg-card p-5">
            <h2 class="font-nav font-semibold">{{ __('Call queue') }}</h2>
            <p class="mt-1 text-sm text-zinc-600">{{ $this->lastTick ? __('Last timer run :time', ['time' => $this->lastTick]) : __('No timer run recorded.') }}</p>
            <p class="mt-4 text-sm font-medium">{{ __('If an unrouted inquiry arrived now') }}</p>
            <ol class="my-2 divide-y divide-zinc-200 text-sm tabular-nums">
                @foreach ($this->nextCalls as $time)
                    <li class="flex items-center gap-3 py-2">
                        <span class="grid size-6 place-items-center rounded-full bg-wall-teal/10 font-semibold text-wall-teal">{{ $loop->iteration }}</span>
                        {{ $time }}
                    </li>
                @endforeach
            </ol>
            <p class="text-sm text-zinc-600">{{ __('First :shown of :total attempts in Eastern time if each call is made when due. Routed leads follow local hours and eligibility.', ['shown' => count($this->nextCalls), 'total' => $this->current->totalAttempts()]) }}</p>
        </section>
        <section class="rounded-xl border border-zinc-200 bg-card p-5">
            <h2 class="font-nav font-semibold">{{ __('Staff notices') }}</h2>
            <p class="my-2 text-sm text-zinc-600">{{ __('Review your appointment changes, handoffs, deposit updates and urgent items.') }}</p>
            <a href="{{ route('notices') }}" wire:navigate class="inline-flex min-h-10 items-center gap-2 text-sm font-semibold text-wall-teal hover:underline">
                {{ __('My notice history') }} <flux:icon.arrow-right variant="mini" />
            </a>
        </section>
    </aside>
</div>
