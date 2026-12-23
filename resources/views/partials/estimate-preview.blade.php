@use('App\Support\Money')
@php
    $option = $entry['option'];
    $priced = $entry['priced'];
    $rows = $this->rows;
    $added = array_sum(array_column($rows['added'], 'cents'));
    $customerView = isset($delivery);
    $editable = $customerView || ! $entry['stale'] && auth()->user()->can('update', $estimate);
    $property = $estimate->proposal?->property?->address ?? $estimate->lead->property?->address;
    $visit = $customerView ? null : \App\Support\Sales\VisitContext::reportable($estimate->lead, $visitId, auth()->user());
@endphp

<div @class(['quote-preview max-[1350px]:flex max-[1350px]:h-dvh max-[1350px]:flex-col bg-cream wrap-anywhere', 'quote-recipient' => $customerView])
     x-data="{
         terms: location.hash === '#estimate-terms' || location.hash.startsWith('#agreement-section-'),
         changedOption: null,
         syncSection() {
             if (!this.$refs.terms) return
             const bottom = Math.min(innerHeight, this.$refs.pages.getBoundingClientRect().bottom)
             const bounds = this.$refs.terms.getBoundingClientRect()
             this.terms = bounds.top < bottom / 2 || bounds.bottom <= bottom + 1
         },
         navigateTo(hash) {
             this.terms = hash === '#estimate-terms'
             const section = document.getElementById(hash.slice(1))
             if (location.hash === hash) section?.scrollIntoView()
             else location.hash = hash
             this.$nextTick(() => section?.focus({ preventScroll: true }))
         }
     }"
     x-on:estimate-decline-cancelled.window="($refs.mobileDecline?.getClientRects().length ? $refs.mobileDecline : $refs.more)?.focus()"
     x-on:scroll.window.debounce.80ms="syncSection()"
     x-on:hashchange.window="terms = location.hash === '#estimate-terms' || location.hash.startsWith('#agreement-section-')">
    <header class="sticky top-0 z-20 border-b border-zinc-200 bg-card">
        <div class="mx-auto flex min-h-[60px] max-w-[994px] items-center gap-2 px-3 py-2 lg:min-h-[74px] lg:px-5">
            <flux:modal.trigger name="preview-navigation">
                <button type="button" aria-label="{{ __('Estimate navigation') }}" class="-ms-2 grid size-9 shrink-0 place-items-center rounded text-zinc-600 hover:bg-zinc-100" data-test="preview-menu">
                    <flux:icon.bars-3 class="size-5" />
                    @if ($customerView)
                        <span class="sm:hidden">{{ __('Menu') }}</span>
                    @endif
                </button>
            </flux:modal.trigger>
            <img class="hidden h-9 w-16 object-contain min-[390px]:block sm:w-24" src="{{ asset('images/banana-painting-horizontal.png') }}" alt="{{ __('Banana Painting') }}">
            <div class="ms-auto text-end text-xs text-zinc-600" role="status" aria-atomic="true">
                @if ($customerView)<span class="sm:hidden">{{ __('Estimate') }}</span> @endif{{ __('Total') }}
                <span class="block text-base font-semibold text-(--quote-ink) tabular-nums lg:text-xl" data-test="preview-total">{{ Money::format($priced->totalCents, showCents: true) }}</span>
            </div>
            @if (($customerView || ! $composerPreview) && $editable && $this->canSign && $priced->totalCents > 0)
                <button type="button" class="inline-flex min-h-10 items-center justify-center gap-2 rounded-lg bg-banana font-nav px-2 py-2 text-sm font-semibold text-ink hover:bg-banana/85 disabled:opacity-60 sm:px-4 lg:min-h-[42px] lg:text-base"
                        wire:click="{{ $customerView ? 'reviewAgreement' : 'saveSelection(true)' }}" wire:loading.attr="disabled" data-test="accept-{{ $option->id }}">
                    <flux:icon.check variant="micro" class="hidden sm:block" />
                    @if ($customerView)
                        <span class="sm:hidden">{{ __('Accept') }}</span><span class="hidden sm:inline">{{ __('Accept Estimate') }}</span>
                    @else
                        {{ __('Accept Estimate') }}
                    @endif
                </button>
            @endif
            @if ($customerView)
                <flux:dropdown position="bottom" align="end" class="hidden min-[1350px]:block">
                    <button type="button" class="group inline-flex items-center gap-2 rounded-md px-3 py-1.5 text-sm text-zinc-600 hover:bg-zinc-50 aria-expanded:bg-(--quote-pale)" x-ref="more" data-test="guest-more">
                        {{ __('More') }} <flux:icon.chevron-down variant="micro" class="group-aria-expanded:rotate-180" />
                    </button>
                    <flux:menu class="guest-actions min-w-[198px]! rounded-[10px]! shadow-sm!">
                        <flux:menu.item x-on:click="window.print()" data-test="guest-print"><flux:icon.printer class="size-4" /> {{ __('Print Estimate') }}</flux:menu.item>
                        <flux:menu.item wire:click="downloadEstimate" wire:loading.attr="disabled" data-test="guest-download"><flux:icon.document-duplicate class="size-4" /> {{ __('Download Estimate') }}</flux:menu.item>
                        <flux:menu.item variant="danger" wire:click="requestDecline" wire:loading.attr="disabled" data-test="guest-decline"><flux:icon.x-circle class="size-4" /> {{ __('Decline Estimate') }}</flux:menu.item>
                    </flux:menu>
                </flux:dropdown>
            @endif
        </div>
        @if ($entry['stale'] || $errors->any())
            <div role="alert" class="border-t border-amber-200 bg-amber-50 px-4 py-3 text-center text-sm">
                {{ $errors->first() ?: __('This estimate changed. Reopen the preview to review the current scope.') }}
                @unless ($customerView)
                <a class="ms-2 font-medium underline" href="{{ route('leads.estimate.present', [$leadId, $estimateId, 'appointment' => $visitId, ...$returnContext]) }}">{{ __('Reload') }}</a>
                @endunless
            </div>
        @endif
    </header>

    <flux:modal name="preview-navigation" flyout position="left" :closable="false" class="quote-navigation w-[280px] min-w-0! max-w-[90vw] p-3!" aria-label="{{ __('Estimate navigation') }}">
        <nav data-test="preview-navigation" aria-label="{{ __('Estimate navigation') }}">
            @if ($customerView)
                <button type="button" aria-label="{{ __('Close menu') }}" class="absolute end-3 top-3 grid size-10 place-items-center rounded-md text-zinc-600 hover:bg-zinc-100"
                        x-on:click="$flux.modal('preview-navigation').close()">
                    <flux:icon.x-mark class="size-5" />
                </button>
            @endif
            <a x-on:click.prevent="$flux.modal('preview-navigation').close(); navigateTo($el.hash)" href="#estimate" x-bind:aria-current="terms ? null : 'location'" class="block rounded-md px-4 py-2.5 text-base text-zinc-600 hover:bg-zinc-100 aria-[current=location]:font-semibold aria-[current=location]:text-ink aria-[current=location]:bg-banana">{{ __('Estimate') }}</a>
            @if ($this->wording)
                <a x-on:click.prevent="$flux.modal('preview-navigation').close(); navigateTo($el.hash)" href="#estimate-terms" x-bind:aria-current="terms ? 'location' : null" class="block rounded-md px-4 py-2.5 text-base text-zinc-600 hover:bg-zinc-100 aria-[current=location]:font-semibold aria-[current=location]:text-ink aria-[current=location]:bg-banana">{{ __('Terms') }}</a>
            @endif
            @if ($customerView)
                <div class="relative mt-3 ms-1" x-data="{
                        actions: false,
                        moveAction(direction) {
                            this.actions = true
                            this.$nextTick(() => {
                                const choices = [...this.$refs.mobileActions.querySelectorAll('button:enabled')]
                                const current = choices.indexOf(document.activeElement)
                                const next = current < 0 ? (direction > 0 ? 0 : choices.length - 1) : (current + direction + choices.length) % choices.length
                                choices[next]?.focus()
                            })
                        }
                     }"
                     x-on:click.outside="actions = false"
                     x-on:keydown.down.prevent="moveAction(1)" x-on:keydown.up.prevent="moveAction(-1)"
                     x-on:keydown.escape="if (actions) { $event.stopPropagation(); $event.preventDefault(); actions = false; $refs.mobileMore.focus() }">
                    <button type="button" x-ref="mobileMore" x-on:click="actions = !actions" x-bind:aria-expanded="actions" aria-controls="recipient-actions"
                            data-test="guest-more-mobile" class="ms-1 flex items-center gap-1 rounded-md px-2 py-1.5 text-sm text-zinc-600 hover:bg-zinc-100 aria-expanded:bg-zinc-100">
                        {{ __('More') }} <flux:icon.chevron-down variant="micro" x-bind:class="actions && 'rotate-180'" />
                    </button>
                    <div id="recipient-actions" x-ref="mobileActions" x-cloak x-show="actions" class="mt-1 grid w-[200px] max-w-full rounded-xl border border-zinc-300 p-2 text-[15px]">
                        <button type="button" class="flex min-h-11 w-full items-center gap-2 rounded-md px-2 py-2.5 text-zinc-600 hover:bg-zinc-100" x-on:click="$flux.modal('preview-navigation').close(); $nextTick(() => window.print())" data-test="guest-print-mobile">
                            <flux:icon.printer class="size-4" /> {{ __('Print Estimate') }}
                        </button>
                        <button type="button" class="flex min-h-11 w-full items-center gap-2 rounded-md px-2 py-2.5 text-zinc-600 hover:bg-zinc-100" x-on:click="$flux.modal('preview-navigation').close()" wire:click="downloadEstimate" wire:loading.attr="disabled" data-test="guest-download-mobile">
                            <flux:icon.document-duplicate class="size-4" /> {{ __('Download Estimate') }}
                        </button>
                        <button type="button" class="flex min-h-11 w-full items-center gap-2 rounded-md px-2 py-2.5 text-red-600 hover:bg-red-50" wire:click="requestDecline" wire:loading.attr="disabled" x-ref="mobileDecline" data-test="guest-decline-mobile">
                            <flux:icon.x-circle class="size-4" /> {{ __('Decline Estimate') }}
                        </button>
                    </div>
                </div>
            @endif
        </nav>
    </flux:modal>

    @if ($customerView)
        <nav class="recipient-sections" aria-label="{{ __('Estimate sections') }}" data-test="customer-sections">
            <a href="#estimate" x-on:click.prevent="navigateTo($el.hash)" x-bind:aria-current="terms ? null : 'location'">{{ __('Estimate') }}</a>
            @if ($this->wording)
                <a href="#estimate-terms" x-on:click.prevent="navigateTo($el.hash)" x-bind:aria-current="terms ? 'location' : null">{{ __('Terms') }}</a>
            @endif
        </nav>
    @endif
    <div x-ref="pages" x-on:scroll.debounce.80ms="syncSection()"
        class="preview-content mx-auto w-full max-w-[994px] px-3 pt-14 pb-9 max-[1350px]:min-h-0 max-[1350px]:flex-1 max-[1350px]:overflow-y-auto max-[1350px]:pb-6 sm:px-5 lg:pt-[50px]">
        <main class="flex min-w-0 flex-col gap-2 lg:gap-4">
            @if ($customerView && ! $this->canSign)
                <p class="rounded-lg bg-zinc-50 p-4 text-sm" role="status">{{ __('You can review options here. Reply to your estimator to confirm the final price before signing.') }}</p>
            @elseif (! $customerView && ($upcoming = $this->upcomingSigningVisit))
                <div class="flex flex-wrap items-center justify-between gap-3 rounded-lg border border-zinc-200 p-4 text-sm">
                    {{ __('Signing opens at your appointment on :when.', ['when' => $upcoming->starts_at->copy()->timezone($upcoming->timezone)->format('D, M j \a\t g:i A T')]) }}
                    <flux:button size="sm" wire:click="$refresh" icon="arrow-path">{{ __('Check signing availability') }}</flux:button>
                </div>
            @endif

            @if ($customerView)
                <div class="recipient-brand hidden items-center gap-3 px-3 font-nav text-base font-semibold">
                    <img class="w-[38%] max-w-[134px]" src="{{ asset('images/banana-painting-horizontal.png') }}" alt="">
                    {{ __('Banana Painting') }} {{ $estimate->location->name }}
                </div>
            @endif
            <article id="estimate" tabindex="-1" data-test="option-{{ $option->id }}" class="quote-paper scroll-mt-28">
                @if ($customerView)
                    <div class="recipient-info hidden overflow-hidden rounded-xl border border-zinc-300 bg-white text-sm">
                        <div class="flex items-center gap-2 border-b border-zinc-200 bg-card px-4 py-3 text-xs">
                            <h1 class="text-[13px] font-medium">{{ __('Estimate') }}</h1>
                            <span class="text-zinc-600">{{ __('ID :id', ['id' => $estimate->id]) }}</span>
                            <span class="ms-auto text-zinc-600">{{ $estimate->created_at?->timezone(config('app.display_timezone'))->format('M j, Y') }}</span>
                        </div>
                        <div class="grid gap-2 px-4 py-3.5">
                            <p class="font-medium">{{ __('Banana Painting') }} {{ $estimate->location->name }}</p>
                            <p class="flex items-center gap-2"><flux:icon.map-pin variant="micro" /> {{ $estimate->estimate_type->label() }}</p>
                            <p class="flex items-center gap-2"><flux:icon.calendar-days variant="micro" /> {{ __('Link expires :date', ['date' => $delivery->expiresAt()->timezone(config('app.display_timezone'))->format('M j, Y')]) }}</p>
                        </div>
                        <details class="group border-t border-zinc-200" data-test="recipient-details">
                            <summary class="flex cursor-pointer items-center gap-2 px-4 py-3.5">
                                <flux:icon.user variant="micro" />
                                <span class="shrink-0 text-zinc-600">{{ __('Prepared for') }}</span>
                                <span class="min-w-0 wrap-anywhere">
                                    {{ $estimate->recipientName() }}
                                    @if ($property)
                                        <span class="block text-xs text-zinc-600">{{ $property }}</span>
                                    @endif
                                </span>
                                <flux:icon.chevron-right variant="micro" class="ms-auto shrink-0 group-open:rotate-90" />
                            </summary>
                            @unless ($property)
                                <p class="px-4 pb-4">{{ __('Job Address') }} · {{ __('No address on file') }}</p>
                            @endunless
                            @if (filled($estimate->created_by_name))
                                <p class="px-4 pb-4">{{ __('Prepared by') }} · {{ $estimate->created_by_name }}</p>
                            @endif
                        </details>
                    </div>
                @endif
                <div class="preview-heading flex flex-wrap items-start justify-between gap-3 p-5 sm:min-h-[140px] lg:min-h-[172px] lg:p-9">
                    <div class="flex flex-wrap items-start gap-6">
                        <img class="size-24 object-contain" src="{{ asset('images/banana-painting-horizontal.png') }}" alt="{{ __('Banana Painting') }}">
                        <div class="min-w-0 flex-1">
                            <p class="font-nav text-lg font-semibold">{{ __('Banana Painting') }} {{ $estimate->location->name }}</p>
                            <p class="mt-2 flex flex-wrap items-center gap-x-5 gap-y-2 text-sm sm:max-lg:flex-col sm:max-lg:items-start sm:max-lg:gap-4">
                                <span class="inline-flex items-center gap-2">
                                    <flux:icon.home variant="micro" /> {{ $estimate->estimate_type->label() }}
                                </span>
                                <span class="inline-flex items-center gap-2">
                                    <flux:icon.calendar-days variant="micro" />
                                    <span>
                                        {{ $estimate->created_at?->timezone(config('app.display_timezone'))->format('M j') }}
                                        @if ($customerView)
                                            &bull; {{ __('Link expires :date', ['date' => $delivery->expiresAt()->timezone(config('app.display_timezone'))->format('M j, Y')]) }}
                                        @endif
                                    </span>
                                </span>
                            </p>
                        </div>
                    </div>
                    <div class="text-end">
                        <h1 class="text-lg font-medium">{{ __('Estimate') }}</h1>
                        <p class="mt-2 text-xs text-zinc-600">{{ __('ID :id', ['id' => $estimate->id]) }}</p>
                    </div>
                </div>
                <dl @class([
                    'preview-contact grid divide-y divide-zinc-200 border-y border-zinc-200 sm:grid-cols-2 sm:divide-x sm:divide-y-0',
                    'lg:grid-cols-3' => $property && filled($estimate->created_by_name),
                ])>
                    <div @class(['px-3 py-3 lg:px-9 lg:py-4', 'sm:col-span-2' => ! $property && blank($estimate->created_by_name)])>
                        <dt class="flex items-center gap-1.5 text-sm text-zinc-600 before:h-3 before:w-[3px] before:rounded before:bg-banana">{{ __('Prepared for') }}</dt>
                        <dd class="mt-1 font-medium">{{ $estimate->recipientName() }}</dd>
                    </div>
                    @if ($property)
                        <div class="px-3 py-3 lg:px-9 lg:py-4">
                            <dt class="flex items-center gap-1.5 text-sm text-zinc-600 before:h-3 before:w-[3px] before:rounded before:bg-banana">{{ __('Job Address') }}</dt>
                            <dd class="mt-1 font-medium">{{ $property }}</dd>
                        </div>
                    @endif
                    @if (filled($estimate->created_by_name))
                        <div @class(['relative min-w-0 px-3 py-3 lg:px-9 lg:py-4', 'sm:max-lg:col-span-2 sm:max-lg:border-t' => $property])>
                            <dt class="flex items-center gap-1.5 text-sm text-zinc-600 before:h-3 before:w-[3px] before:rounded before:bg-banana">{{ __('Prepared by') }}</dt>
                            <dd class="mt-1 pe-10 font-medium" data-test="prepared-by">
                                <span aria-hidden="true" class="absolute top-4 end-4 grid size-8 place-items-center rounded-full bg-wall-teal text-xs text-white">{{ \Illuminate\Support\Str::substr(\Illuminate\Support\Str::initials($estimate->created_by_name, true), 0, 2) }}</span>
                                {{ $estimate->created_by_name }}
                            </dd>
                        </div>
                    @endif
                </dl>
                <div class="preview-items grid grid-cols-1 gap-5 p-3 pb-9 sm:p-5 sm:pb-9">
                    @if ($scope !== [] || $option->description || isset($reference['reference_url']) || $option->name !== __('Option 1'))
                        <div class="grid gap-4" data-test="homeowner-scope">
                            @if ($option->name !== __('Option 1'))
                                <h2 class="text-xl font-semibold">{{ $option->name }}</h2>
                            @endif
                            @if ($option->description)
                                <div class="estimate-prose whitespace-pre-line">{{ \App\Support\Pricing\EstimateText::html($option->description) }}</div>
                            @endif
                            @foreach (\App\Models\Estimate::PRESENTATION_SCOPE as $field => $label)
                                @if (isset($scope[$field]))
                                    <section wire:key="scope-{{ $field }}">
                                        <h3 class="font-semibold">{{ __($label) }}</h3>
                                        <div class="estimate-prose mt-1 whitespace-pre-line text-zinc-600">{{ \App\Support\Pricing\EstimateText::html($scope[$field]) }}</div>
                                    </section>
                                @endif
                            @endforeach
                            @if (isset($reference['reference_url']) && $referenceLabel !== null)
                                <flux:link :href="$reference['reference_url']" target="_blank" rel="noopener noreferrer" icon:trailing="arrow-top-right-on-square">{{ __($referenceLabel) }}</flux:link>
                            @endif
                        </div>
                    @endif

                    @foreach (['included' => 'Item', 'added' => 'Options Added', 'optional' => 'Options'] as $status => $title)
                        @if ($status === 'optional')
                            <dl class="quote-sum mt-0! mb-4! w-full text-sm sm:max-w-[360px]!" data-test="sums-{{ $option->id }}">
                                <div>
                                    <dt>{{ __('Subtotal') }}</dt>
                                    <dd>{{ Money::format($priced->subtotalCents - $added, showCents: true) }}</dd>
                                </div>
                                @if ($rows['added'] !== [])
                                    <div class="py-1!">
                                        <dt class="text-zinc-600">{{ __('Options Added') }}</dt>
                                        <dd>{{ Money::format($added, showCents: true) }}</dd>
                                    </div>
                                @endif
                                @foreach ($priced->discounts as $discount)
                                    @if ($discount['cents'] > 0)
                                        <div class="py-1! text-wall-teal">
                                            <dt>{{ $discount['discount']->name }}</dt>
                                            <dd>&minus;{{ Money::format($discount['cents'], showCents: true) }}</dd>
                                        </div>
                                    @endif
                                @endforeach
                                @if ($priced->taxCents > 0)
                                    <div class="py-1!">
                                        <dt>{{ __('Tax') }}</dt>
                                        <dd>{{ Money::format($priced->taxCents, showCents: true) }}</dd>
                                    </div>
                                @endif
                                <div>
                                    <dt>{{ __('Total') }}</dt>
                                    <dd data-test="price-{{ $option->id }}">{{ Money::format($priced->totalCents, showCents: true) }}</dd>
                                </div>
                            </dl>
                        @endif
                        @continue($rows[$status] === [] || ($status === 'optional' && $estimate->isSettled()))
                        <section wire:key="items-{{ $status }}" @class(['quote-box overflow-hidden', 'mt-1' => $status === 'added']) data-test="items-{{ $status }}">
                            <header @class(['quote-included' => $status === 'included'])>
                                <h2 class="flex justify-between text-lg font-medium">
                                    {{ __($title) }}
                                    @if ($status === 'included')
                                        <span aria-hidden="true" class="hidden lg:inline">$</span>
                                    @endif
                                </h2>
                                @if ($status === 'added')
                                    <p class="text-sm text-zinc-600">{{ __('These options have been added to your total.') }}</p>
                                @elseif ($status === 'optional')
                                    <p class="text-sm text-zinc-600">{{ $editable ? __('Not included in your total. Add any you’d like and your total updates.') : __('These options are outside the total.') }}</p>
                                @endif
                            </header>
                            <ul class="mx-4 divide-y divide-zinc-200">
                                @foreach ($rows[$status] as $row)
                                    <li wire:key="{{ $status }}-{{ $row['key'] }}" class="grid grid-cols-[minmax(0,1fr)_auto] items-start gap-x-3 gap-y-1 py-4 text-[15px]">
                                        <h3 id="work-{{ $row['key'] }}" class="font-medium">{{ $row['title'] }}</h3>
                                        @if ($row['description'])
                                            <div @class(['estimate-prose row-start-2 whitespace-pre-line text-zinc-600 lg:max-w-[600px]', 'max-lg:col-span-2' => $status === 'included'])>{{ \App\Support\Pricing\EstimateText::html($row['description']) }}</div>
                                        @endif
                                        <span class="col-start-2 row-start-1 text-end font-medium tabular-nums">{{ Money::format($row['cents'], showCents: true) }}</span>
                                        @if ($editable && $status !== 'included')
                                            <button type="button"
                                                aria-describedby="work-{{ $row['key'] }}"
                                                x-on:click="changedOption = $el.getAttribute('aria-describedby')"
                                                x-init="if (changedOption === $el.getAttribute('aria-describedby')) {
                                                    changedOption = null
                                                    $nextTick(() => {
                                                        $el.focus({preventScroll: true})
                                                        $el.scrollIntoView({block: 'nearest'})
                                                    })
                                                }"
                                                aria-label="{{ $status === 'optional' ? __('Add option') : __('Remove') }}"
                                                @class(['group col-start-2 row-start-2 inline-flex min-h-10 scroll-mt-24 scroll-mb-6 items-center justify-center gap-1.5 justify-self-end rounded-lg px-2.5 py-1 text-[13px] font-medium disabled:opacity-60 sm:min-h-7', 'bg-wall-teal/10 text-wall-teal hover:bg-wall-teal/15 sm:min-w-[104px]' => $status === 'optional', 'bg-wall-teal/10 text-wall-teal hover:bg-rose-50 hover:text-rose-700 sm:min-w-[88px]' => $status === 'added'])
                                                wire:click="chooseExtra('{{ $row['key'] }}', {{ $status === 'optional' ? 'true' : 'false' }})"
                                                wire:loading.attr="disabled">
                                                @if ($status === 'optional')
                                                    <flux:icon.plus variant="micro" /> {{ __('Add option') }}
                                                @else
                                                    <span class="inline-flex items-center gap-1 group-hover:hidden"><flux:icon.check variant="micro" /> {{ __('Added') }}</span>
                                                    <span class="hidden items-center gap-1 group-hover:inline-flex"><flux:icon.minus variant="micro" /> {{ __('Remove') }}</span>
                                                @endif
                                            </button>
                                        @endif
                                    </li>
                                @endforeach
                            </ul>
                        </section>
                    @endforeach
                </div>
                @php($customerFiles = \App\Support\Attachments\EstimateMedia::customer($option))
                @if ($customerFiles->isNotEmpty())
                    <div class="border-t border-zinc-200 p-3 sm:p-5">
                        @include('partials.estimate-media-gallery', ['files' => $customerFiles])
                    </div>
                @endif
            </article>
            @if ($this->wording)
                <section id="estimate-terms" tabindex="-1" aria-label="{{ __('Terms') }}" x-ref="terms" class="flex scroll-mt-40 flex-col gap-4 sm:scroll-mt-24">
                    <x-agreement.wording :wording="$this->wording" class="rounded-lg border border-zinc-200 p-5 sm:p-10" />
                    <div class="quote-paper p-5 sm:p-8" data-test="agreement-lines">
                        @foreach ([__('Estimator Signature'), __('Customer Signature')] as $label)
                            <div class="grid max-w-[444px] grid-cols-[2.18fr_1fr] gap-6 pt-[104px] pb-6 text-sm text-(--quote-muted)">
                                <span class="border-t border-zinc-400 pt-2">{{ $label }}</span>
                                <span class="border-t border-zinc-400 pt-2">{{ __('Date') }}</span>
                            </div>
                        @endforeach
                        <p>{{ __('Estimate #:number for :customer', ['number' => $estimate->id, 'customer' => $estimate->recipientName()]) }}</p>
                        <p>{{ __('Total value: :amount', ['amount' => Money::format($priced->totalCents, showCents: true)]) }}</p>
                    </div>
                </section>
            @endif
        </main>
    </div>

    @unless ($composerPreview)
        <footer class="pointer-events-none min-[1350px]:fixed max-[1350px]:border-t max-[1350px]:border-zinc-200 inset-x-0 bottom-0 z-10 flex flex-wrap items-center justify-between gap-2 p-2 text-sm font-medium max-[370px]:text-xs sm:p-4 lg:text-base">
            <a href="{{ route('leads.estimate', [$leadId, $estimateId, 'appointment' => $visitId, ...$returnContext]) }}" wire:navigate class="pointer-events-auto inline-flex min-h-10 items-center gap-2 rounded bg-(--quote-ink) px-3 py-2 text-white shadow-sm hover:bg-zinc-800" data-test="back-to-estimate">
                <flux:icon.arrow-left variant="micro" /> {{ __('Exit Preview') }}
            </a>
            @if ($editable && $entry['changed'])
                <button type="button" class="pointer-events-auto rounded bg-(--quote-ink) px-3 py-2 text-white shadow-sm hover:bg-zinc-800 disabled:opacity-60" wire:click="saveSelection" wire:loading.attr="disabled">{{ __('Save selection') }}</button>
            @elseif ($visit !== null && ! $estimate->isSettled())
                <a href="{{ route('leads.report', [$leadId, $visit, 'estimate' => $estimateId]) }}" wire:navigate class="pointer-events-auto rounded border border-zinc-200 bg-white px-3 py-2 shadow-sm hover:bg-zinc-50" data-test="finish-presentation">{{ __('Finish presentation') }}</a>
            @endif
        </footer>
    @endunless
</div>
