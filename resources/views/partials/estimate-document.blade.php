@use('App\Support\Money')
@use('App\Support\Pricing\Decimal')

@php
    $address = $estimate->proposal?->property?->address ?? $estimate->lead->property?->address ?? $estimate->lead->inquiry_address;
    $added = collect($sections['added'])->collapse()->where('excluded', false)->sum('cents');
@endphp

@if ($tab === 'archived')
    <div class="p-4">
        <header class="flex flex-wrap justify-between gap-2 border-b border-slate-200 pb-5 pt-2">
            <div>
                <h2 class="text-lg font-medium">{{ __('Archived') }}</h2>
                <p class="text-slate-500">{{ __('These items won’t show anywhere except here.') }}</p>
            </div>
            <flux:dropdown align="end" position="bottom">
                <flux:button size="sm" icon="cube" icon:trailing="chevron-down">{{ $bySubstrate ? __('Substrate View') : __('Area View') }}</flux:button>
                <flux:menu>
                    <flux:menu.item wire:click="$set('bySubstrate', false)">{{ __('Area View') }}</flux:menu.item>
                    <flux:menu.item wire:click="$set('bySubstrate', true)">{{ __('Substrate View') }}</flux:menu.item>
                </flux:menu>
            </flux:dropdown>
        </header>
        @if (empty($sections['archived']))
            <p class="py-6 text-center text-slate-500">{{ __('There are no archived items on this estimate.') }}<br>{{ __('To archive an item, choose Archive from its actions menu.') }}</p>
        @else
            @include('partials.estimate-items', ['section' => 'archived'])
        @endif
    </div>
@else
    <header class="quote-paper-head hidden items-start justify-between gap-5 lg:flex">
        <div class="flex flex-wrap items-center gap-5">
            <img class="h-24 w-24 object-contain" src="{{ asset('images/banana-painting-horizontal.png') }}" alt="{{ __('Banana Painting') }}">
            <div>
                <div class="text-lg font-medium">{{ __('Banana Painting') }} {{ $estimate->location->name }}</div>
                <div class="mt-2 flex flex-wrap items-center gap-2 text-slate-500">
                    <flux:icon.map-pin variant="micro" />{{ $estimate->location->name }}
                    <flux:icon.calendar-days variant="micro" class="ms-2" />{{ $estimate->created_at?->timezone(config('app.display_timezone'))->format('M j') }}
                </div>
            </div>
        </div>
        <div class="sm:text-end">
            <h2 class="text-lg font-medium">{{ __('Estimate') }}</h2>
            <p class="mt-1 text-slate-500">{{ __('ID :id', ['id' => $estimate->id]) }}</p>
            @include('partials.estimate-status', ['inDetails' => false])
        </div>
    </header>
    <dl class="quote-contact">
        <div class="justify-between lg:hidden">
            <dt>{{ __('Estimate') }}</dt>
            <dd class="flex flex-1 justify-between text-slate-500">{{ __('ID :id', ['id' => $estimate->id]) }} <span>{{ $estimate->created_at?->timezone(config('app.display_timezone'))->format('M j, Y') }}</span></dd>
        </div>
        <div>
            <dt class="border-s-2 border-slate-300 ps-2 text-xs text-slate-500">{{ __('Prepared for') }}</dt>
            <dd class="mt-2 font-medium">@include('partials.estimate-contact', ['placement' => 'document'])</dd>
        </div>
        <div>
            <dt class="border-s-2 border-slate-300 ps-2 text-xs text-slate-500">{{ __('Job Address') }}</dt>
            <dd class="mt-2 font-medium">
                @if ($manageContact && $swapContact && $estimate->lead->property_id)
                    <button type="button" x-on:click="contactTrigger = $el" wire:click="openEstimateContact('address')" class="text-start hover:text-blue-700 hover:underline" data-test="edit-job-address">{{ $address ?: __('Add Address') }}</button>
                @else
                    {{ $address ?: '—' }}
                @endif
            </dd>
        </div>
        <div class="quote-author relative hidden lg:block">
            <dt class="border-s-2 border-slate-300 ps-2 pe-8 text-xs text-slate-500">{{ __('Prepared by') }}</dt>
            <dd class="mt-2 font-medium">
                @if ($estimate->created_by_name)
                    <span aria-hidden="true" class="absolute top-5 end-5 grid size-8 place-items-center rounded-full bg-slate-700 text-xs text-white">{{ \Illuminate\Support\Str::substr(\Illuminate\Support\Str::initials($estimate->created_by_name, true), 0, 2) }}</span>
                @endif
                {{ $estimate->created_by_name ?: '—' }}
            </dd>
        </div>
    </dl>
    <div class="lg:p-5 lg:pb-9" x-data="{ prices: true, optionsVisible: true }">
        @if ($this->option->description)
            <div class="estimate-prose">{{ \App\Support\Pricing\EstimateText::html($this->option->description) }}</div>
        @endif
        <div class="mb-2 flex flex-wrap items-center justify-between gap-2">
            <div class="lg:hidden">
                <flux:dropdown align="start" position="bottom">
                    <flux:button size="sm" icon="cube" icon:trailing="chevron-down" data-test="view-switcher">{{ $bySubstrate ? __('Substrate View') : __('Area View') }}</flux:button>
                    <flux:menu>
                        <flux:menu.item wire:click="$set('bySubstrate', false)">{{ __('Area View') }}</flux:menu.item>
                        <flux:menu.item wire:click="$set('bySubstrate', true)">{{ __('Substrate View') }}</flux:menu.item>
                    </flux:menu>
                </flux:dropdown>
            </div>
            <div class="hidden flex-wrap gap-1 lg:flex">
                @foreach ([0 => __('Area View'), 1 => __('Substrate View')] as $mode => $modeLabel)
                    <button type="button" wire:key="estimate-view-{{ $mode }}" wire:click="$set('bySubstrate', {{ $mode ? 'true' : 'false' }})"
                        aria-pressed="{{ $bySubstrate === (bool) $mode ? 'true' : 'false' }}"
                        @class(['inline-flex items-center gap-2 rounded-lg border px-2 py-1.5 hover:bg-slate-50', 'border-slate-200 shadow-xs' => $bySubstrate === (bool) $mode, 'border-transparent' => $bySubstrate !== (bool) $mode])>
                        <flux:icon :name="$mode ? 'squares-2x2' : 'cube'" variant="micro" />{{ $modeLabel }}
                    </button>
                @endforeach
            </div>
            @if ($editable)
                <div class="ms-auto">@include('partials.estimate-swap')</div>
            @endif
            @if ($editable && $this->closetCount > 0)
                <button class="py-2 text-blue-700 hover:underline" wire:click="setClosetsOut({{ $this->option->closets_out ? 'false' : 'true' }})" data-test="toggle-closets">
                    {{ $this->option->closets_out ? trans_choice('Put the closet back|Put the :count closets back', $this->closetCount) : trans_choice('Take the closet out|Take the :count closets out', $this->closetCount) }}
                </button>
            @endif
        </div>
        @if ($editable)
            @php($optionalKeys = collect($sections['optional'])->collapse()->map(fn ($row) => $row['part']->scopeKey())->values()->all())
            <div x-cloak x-show="$wire.selectedWork.length" class="quote-selection" role="group" aria-label="{{ __('Selected work') }}" data-test="selection-bar"
                wire:key="selection-bar-{{ md5(implode(',', $optionalKeys)) }}"
                x-data="{
                    options: @js($optionalKeys),
                    get onlyOptions() { return this.$wire.selectedWork.every(key => this.options.includes(key)) },
                    removeSelected() {
                        const [kind, id] = this.$wire.selectedWork[0].split(':')
                        this.$wire.confirmRemove(kind === 'item' ? 'line-item' : kind, Number(id))
                    }
                }">
                <span class="shrink-0" aria-live="polite">
                    <span x-text="$wire.selectedWork.length"></span>
                    <span x-text="$wire.selectedWork.length === 1 ? @js(__('Item')) : @js(__('Items'))"></span><br> {{ __('selected') }}
                </span>
                <div class="flex min-w-0 items-center"
                    x-data="{
                        previous: false, next: false,
                        observer: null,
                        init() {
                            this.observer = new ResizeObserver(() => this.measure())
                            this.$nextTick(() => this.observer.observe(this.$refs.strip))
                        },
                        destroy() { this.observer.disconnect() },
                        move(target, step) {
                            const actions = Array.from(this.$refs.strip.children).filter(button => button.getClientRects().length)
                            actions[actions.indexOf(target) + step]?.focus()
                        },
                        scrollActions(direction) {
                            const bar = this.$refs.strip
                            bar.scrollBy({ left: direction * bar.clientWidth * 0.8, behavior: 'instant' })
                            this.measure()
                        },
                        measure() {
                            const bar = this.$refs.strip
                            this.previous = bar.scrollLeft > 1
                            this.next = bar.scrollWidth > bar.scrollLeft + bar.clientWidth + 1
                        }
                    }"
                    x-effect="$wire.selectedWork.length; $nextTick(() => requestAnimationFrame(() => measure()))">
                    <button type="button" class="selection-scroll" aria-label="{{ __('Earlier actions') }}" x-show="previous || next" x-bind:disabled="!previous"
                        x-on:click="scrollActions(-1)"><flux:icon.chevron-left variant="micro" /></button>
                    <div class="flex min-w-0 gap-1 overflow-x-auto [scrollbar-width:none]" x-ref="strip" x-on:scroll="measure()"
                        x-on:keydown.right.prevent="move($event.target, 1)" x-on:keydown.left.prevent="move($event.target, -1)">
                        <button type="button" x-show="$wire.selectedWork.length === 1" x-on:click="$wire.duplicateWork($wire.selectedWork[0])"><flux:icon.document-duplicate variant="micro" />{{ __('Copy') }}</button>
                        <button type="button" wire:click="moveWork('included')"><flux:icon.plus variant="micro" />{{ __('Move to Estimate') }}</button>
                        <button type="button" wire:click="moveWork('optional')" x-show="!onlyOptions"><flux:icon.plus variant="micro" />{{ __('Make Option') }}</button>
                        <button type="button" wire:click="moveWork('added')"><flux:icon.plus variant="micro" />{{ __('Move to Added Options') }}</button>
                        <button type="button" wire:click="openProductSwap(true)" data-test="swap-selected-products"><flux:icon.arrows-right-left variant="micro" />{{ __('Swap Products') }}</button>
                        <button type="button" wire:click="moveWork('archived')"><flux:icon.archive-box variant="micro" />{{ __('Archive') }}</button>
                        <button type="button" x-show="$wire.selectedWork.length === 1" x-on:click="removeSelected"><flux:icon.trash variant="micro" />{{ __('Delete') }}</button>
                    </div>
                    <button type="button" class="selection-scroll" aria-label="{{ __('More actions') }}" x-show="previous || next" x-bind:disabled="!next"
                        x-on:click="scrollActions(1)"><flux:icon.chevron-right variant="micro" /></button>
                </div>
                <button type="button" x-on:click="$wire.selectedWork = []" data-test="deselect-work">{{ __('Deselect All') }}</button>
            </div>
        @endif
        <section class="quote-box" data-test="included-work">
            <header class="quote-included flex items-center gap-2">
                @include('partials.estimate-select-work', ['section' => 'included'])
                <h3>{{ __('Item') }}</h3>
                <button type="button" class="ms-auto inline-flex items-center gap-1" x-on:click="prices = !prices" data-test="toggle-prices">
                    <flux:icon.eye-slash variant="micro" x-show="prices" />
                    <flux:icon.eye variant="micro" x-show="!prices" x-cloak />
                    <span x-text="prices ? @js(__('Hide price')) : @js(__('Show price'))">{{ __('Hide price') }}</span>
                </button>
            </header>
            @include('partials.estimate-items', ['section' => 'included'])
        </section>
        @if ($editable)
            <button type="button" wire:click="chooseItem" class="quote-add" data-test="add-work">
                <flux:icon.plus variant="mini" />{{ __('Add Area or Line Item') }}
            </button>
        @endif
        @if ($sections['added'])
            <section class="quote-box mt-6" data-test="added-options">
                <header><h3>{{ __('Options Added') }}</h3><p>{{ __('These options have been added to your total.') }}</p></header>
                @include('partials.estimate-items', ['section' => 'added'])
            </section>
        @endif
        <dl class="quote-sum" x-show="showTotal" aria-live="polite">
            <div><dt>{{ __('Subtotal') }}</dt><dd>{{ Money::format($priced->subtotalCents - $added, showCents: true) }}</dd></div>
            @if ($sections['added'])
                <div><dt>{{ __('Options Added') }}</dt><dd>{{ Money::format($added, showCents: true) }}</dd></div>
            @endif
            @foreach ($priced->discounts as $given)
                <div><dt>{{ $given['discount']->name }}</dt><dd>−{{ Money::format($given['cents'], showCents: true) }}</dd></div>
            @endforeach
            @if ($estimate->tax_name)
                <div><dt>{{ $estimate->tax_name }} ({{ Decimal::plain($estimate->tax_percent) }}%)</dt><dd>{{ Money::format($priced->taxCents, showCents: true) }}</dd></div>
            @endif
            <div><dt>{{ __('Total') }}</dt><dd>{{ Money::format($priced->totalCents, showCents: true) }}</dd></div>
        </dl>
        <section class="quote-box overflow-hidden bg-(--quote-backdrop)!" data-test="estimate-extras">
            <header class="flex items-center gap-2">
                @include('partials.estimate-select-work', ['section' => 'optional'])
                <div class="min-w-0">
                    <h3>{{ __('Options') }}</h3>
                    <p class="text-slate-600">{{ __('Your customer can add these to the estimate. They’re not in the total until added.') }}</p>
                </div>
                @if ($sections['optional'])
                    <button type="button" class="ms-auto inline-flex shrink-0 items-center gap-1 py-2" data-test="toggle-options"
                        x-on:click="optionsVisible = !optionsVisible" x-bind:aria-expanded="optionsVisible" aria-controls="estimate-option-rows">
                        <flux:icon.eye-slash variant="micro" x-show="optionsVisible" />
                        <flux:icon.eye variant="micro" x-show="!optionsVisible" x-cloak />
                        <span x-text="optionsVisible ? @js(__('Hide')) : @js(__('Show'))">{{ __('Hide') }}</span>
                    </button>
                @endif
            </header>
            <div id="estimate-option-rows" x-show="optionsVisible">
                @include('partials.estimate-items', ['section' => 'optional'])
            </div>
        </section>
        @if ($editable)
            <button type="button" wire:click="chooseItem(true)" x-show="optionsVisible || @js(empty($sections['optional']))" x-on:click="optionsVisible = true" class="quote-add" data-test="add-option">
                <flux:icon.plus variant="mini" />{{ __('Add Option') }}
            </button>
        @endif
        @include('partials.estimate-media')
    </div>
@endif
