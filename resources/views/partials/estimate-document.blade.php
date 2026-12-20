@use('App\Support\Money')
@use('App\Support\Pricing\Decimal')

@php
    $address = $estimate->proposal?->property?->address ?? $estimate->lead->property?->address ?? $estimate->lead->inquiry_address;
    $added = collect($sections['added'])->collapse()->where('excluded', false)->sum('cents');
@endphp

@if ($tab === 'archived')
    <div class="space-y-4 p-5 sm:p-8">
        <h2 class="text-lg font-semibold">{{ __('Archived') }}</h2>
        @if (empty($sections['archived']))
            <p class="text-slate-500">{{ __('No archived work on this estimate.') }}</p>
        @else
            @include('partials.estimate-items', ['section' => 'archived'])
        @endif
    </div>
@else
    <header class="flex flex-wrap items-start justify-between gap-5 border-b border-slate-200 p-5 sm:p-10">
        <div class="flex flex-wrap items-center gap-5">
            <img class="h-14 w-auto max-w-36 object-contain" src="{{ asset('images/banana-painting-horizontal.png') }}" alt="{{ __('Banana Painting') }}">
            <div>
                <div class="text-lg font-medium">{{ __('Banana Painting') }} · {{ $estimate->location->name }}</div>
                <div class="mt-2 flex flex-wrap items-center gap-2 text-slate-500">
                    {{ $estimate->estimate_type->label() }}
                    <flux:icon.calendar-days variant="micro" class="ms-2" />{{ $estimate->created_at?->timezone(config('app.display_timezone'))->format('M j, Y') }}
                </div>
            </div>
        </div>
        <div class="sm:text-end">
            <h2 class="text-lg font-medium">{{ __('Estimate') }}</h2>
            <p class="mt-1 text-slate-500">{{ __('ID :id', ['id' => $estimate->id]) }}</p>
            <span class="mt-2 inline-flex items-center gap-1.5 rounded-full bg-slate-100 px-3 py-1 text-xs"><span class="size-1.5 rounded-full bg-slate-400"></span>{{ $status }}</span>
        </div>
    </header>
    <dl class="grid gap-5 border-b border-slate-200 p-5 sm:grid-cols-2 sm:px-10 sm:py-7">
        <div>
            <dt class="border-s-2 border-slate-300 ps-2 text-xs text-slate-500">{{ __('Prepared for') }}</dt>
            <dd class="mt-2 font-medium">{{ $customer }}</dd>
        </div>
        <div>
            <dt class="border-s-2 border-slate-300 ps-2 text-xs text-slate-500">{{ __('Job Address') }}</dt>
            <dd class="mt-2 font-medium">{{ $address ?: '—' }}</dd>
        </div>
    </dl>
    <div class="space-y-4 p-3 sm:p-5" x-data="{ prices: true }">
        @if ($this->option->description)
            <p class="whitespace-pre-line">{{ $this->option->description }}</p>
        @endif
        <div class="flex flex-wrap items-center justify-between gap-2">
            <div class="flex flex-wrap gap-1">
                @foreach ([0 => __('Area View'), 1 => __('Substrate View')] as $mode => $modeLabel)
                    <button type="button" wire:key="estimate-view-{{ $mode }}" wire:click="$set('bySubstrate', {{ $mode ? 'true' : 'false' }})"
                        aria-pressed="{{ $bySubstrate === (bool) $mode ? 'true' : 'false' }}"
                        @class(['inline-flex items-center gap-2 rounded-lg border px-2 py-2 hover:bg-slate-50', 'border-slate-200 shadow-xs' => $bySubstrate === (bool) $mode, 'border-transparent' => $bySubstrate !== (bool) $mode])>
                        <flux:icon :name="$mode ? 'squares-2x2' : 'cube'" variant="micro" />{{ $modeLabel }}
                    </button>
                @endforeach
            </div>
            @if ($editable)
                @include('partials.estimate-swap')
            @endif
            @if ($editable && $this->closetCount > 0)
                <button class="py-2 text-blue-700 hover:underline" wire:click="setClosetsOut({{ $this->option->closets_out ? 'false' : 'true' }})" data-test="toggle-closets">
                    {{ $this->option->closets_out ? trans_choice('Put the closet back|Put the :count closets back', $this->closetCount) : trans_choice('Take the closet out|Take the :count closets out', $this->closetCount) }}
                </button>
            @endif
        </div>
        @if ($editable)
            <div x-cloak x-show="$wire.selectedWork.length" class="sticky top-1 z-10 flex flex-wrap items-center gap-2 rounded-lg bg-slate-100 p-2">
                <span class="me-auto px-2"><span x-text="$wire.selectedWork.length"></span> {{ __('selected') }}</span>
                @foreach (['included' => __('Move to Estimate'), 'optional' => __('Make Option'), 'added' => __('Move to Added Options'), 'archived' => __('Archive')] as $action => $label)
                    <flux:button size="sm" wire:key="bulk-{{ $action }}" wire:click="moveWork('{{ $action }}')">{{ $label }}</flux:button>
                @endforeach
                <flux:button variant="ghost" size="sm" x-on:click="$wire.selectedWork = []">{{ __('Clear') }}</flux:button>
            </div>
        @endif
        <section class="rounded-xl border border-slate-200" data-test="included-work">
            <div class="flex items-center justify-between gap-2 rounded-t-xl bg-slate-700 px-4 py-3 font-medium text-white">
                <h3>{{ __('Item') }}</h3>
                <button type="button" class="inline-flex items-center gap-2 text-xs" x-on:click="prices = !prices">
                    <flux:icon.eye-slash variant="micro" />
                    <span x-text="prices ? @js(__('Hide price')) : @js(__('Show price'))">{{ __('Hide price') }}</span>
                </button>
            </div>
            @include('partials.estimate-items', ['section' => 'included'])
            @if ($editable)
                <button type="button" wire:click="chooseItem" class="flex min-h-14 w-full items-center justify-center gap-2 rounded-b-xl border-t border-slate-200 font-medium text-blue-700 hover:bg-blue-50">
                    <flux:icon.plus variant="mini" />{{ __('Add Area or Line Item') }}
                </button>
            @endif
        </section>
        @if ($sections['added'])
            <section class="rounded-xl border border-slate-200" data-test="added-options">
                <h3 class="rounded-t-xl bg-slate-100 px-4 py-3 font-semibold">{{ __('Options Added') }}</h3>
                @include('partials.estimate-items', ['section' => 'added'])
            </section>
        @endif
        <dl class="ms-auto grid max-w-sm grid-cols-[1fr_auto] gap-x-5 gap-y-2 px-4 py-3 text-end tabular-nums" aria-live="polite">
            <dt>{{ __('Subtotal') }}</dt><dd>{{ Money::format($priced->subtotalCents - $added, showCents: true) }}</dd>
            @if ($sections['added'])
                <dt>{{ __('Options Added') }}</dt><dd>{{ Money::format($added, showCents: true) }}</dd>
            @endif
            @foreach ($priced->discounts as $given)
                <dt>{{ $given['discount']->name }}</dt><dd>−{{ Money::format($given['cents'], showCents: true) }}</dd>
            @endforeach
            @if ($estimate->tax_name)
                <dt>{{ $estimate->tax_name }} ({{ Decimal::plain($estimate->tax_percent) }}%)</dt><dd>{{ Money::format($priced->taxCents, showCents: true) }}</dd>
            @endif
            <dt class="text-lg font-semibold">{{ __('Total') }}</dt><dd class="text-lg font-semibold">{{ Money::format($priced->totalCents, showCents: true) }}</dd>
        </dl>
        <section class="rounded-xl border border-slate-200" data-test="estimate-extras">
            <div class="rounded-t-xl bg-slate-100 px-4 py-3">
                <h3 class="font-semibold">{{ __('Options') }}</h3>
                <p class="mt-1 text-xs text-slate-600">{{ __('Your customer can add these to the estimate. They’re not in the total until added.') }}</p>
            </div>
            @include('partials.estimate-items', ['section' => 'optional'])
            @if ($editable)
                <button type="button" wire:click="chooseItem(true)" class="flex min-h-14 w-full items-center justify-center gap-2 rounded-b-xl border-t border-slate-200 font-medium text-blue-700 hover:bg-blue-50" data-test="add-option">
                    <flux:icon.plus variant="mini" />{{ __('Add Option') }}
                </button>
            @endif
        </section>
    </div>
@endif
