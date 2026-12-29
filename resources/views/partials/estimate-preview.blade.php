@use('App\Support\Money')
@php
    $option = $entry['option'];
    $priced = $entry['priced'];
    $rows = $this->rows;
    $added = array_sum(array_column($rows['added'], 'cents'));
    $depositCents = $estimate->depositCentsOn($priced->subtotalCents - $priced->discountCents);
    $customerView = isset($delivery);
    $editable = $customerView || ! $entry['stale'] && auth()->user()->can('update', $estimate);
    $property = $estimate->proposal?->property?->address ?? $estimate->lead->property?->address;
    $visit = $customerView ? null : \App\Support\Sales\VisitContext::reportable($estimate->lead, $visitId, auth()->user());
@endphp

<div @class(['quote-preview homeowner-preview max-[1350px]:flex max-[1350px]:h-dvh max-[1350px]:flex-col bg-cream wrap-anywhere', 'quote-recipient' => $customerView])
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
    <header class="sticky top-0 z-20 border-b border-zinc-200 bg-cream">
        <div class="mx-auto flex min-h-[60px] max-w-[994px] items-center gap-2 px-3 py-2 lg:min-h-[74px] lg:px-5">
            <flux:modal.trigger name="preview-navigation">
                <button type="button" aria-label="{{ __('Estimate navigation') }}" class="-ms-2 grid size-9 shrink-0 place-items-center rounded text-zinc-600 hover:bg-zinc-100" data-test="preview-menu">
                    <flux:icon.bars-3 class="size-5" />
                    @if ($customerView)
                        <span class="sm:hidden">{{ __('Menu') }}</span>
                    @endif
                </button>
            </flux:modal.trigger>
            <img class="hidden max-h-12 w-36 object-contain sm:block" src="{{ asset('images/banana-painting-horizontal.png') }}" alt="{{ __('Banana Painting') }}">
            <div class="hidden text-sm sm:block">
                <p class="font-semibold">{{ __('Estimate #:id', ['id' => $estimate->id]) }}</p>
                <p class="text-xs text-zinc-600">{{ $estimate->created_at?->timezone(config('app.display_timezone'))->format('M j, Y') }}</p>
            </div>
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
        class="preview-content mx-auto w-full max-w-[994px] px-3 pt-0 pb-9 max-[1350px]:min-h-0 max-[1350px]:flex-1 max-[1350px]:overflow-y-auto max-[1350px]:pb-6 sm:px-5">
        <main class="flex min-w-0 flex-col gap-2 lg:gap-4">
            @if ($customerView && ! $this->canSign)
                <p class="rounded-lg bg-zinc-50 p-4 text-sm" role="status">{{ __('You can review options here. Reply to your estimator to confirm the final price before signing.') }}</p>
            @elseif (! $customerView && ($upcoming = $this->upcomingSigningVisit))
                <div class="flex flex-wrap items-center justify-between gap-3 rounded-lg border border-zinc-200 p-4 text-sm">
                    {{ __('Signing opens at your appointment on :when.', ['when' => $upcoming->starts_at->copy()->timezone($upcoming->timezone)->format('D, M j \a\t g:i A T')]) }}
                    <flux:button size="sm" wire:click="$refresh" icon="arrow-path">{{ __('Check signing availability') }}</flux:button>
                </div>
            @endif

            <div id="estimate" tabindex="-1" class="scroll-mt-24">
                <div class="flex items-center justify-between gap-3 border-b border-zinc-200 py-3 sm:hidden print:flex!">
                    <img class="w-32 max-w-[44%]" src="{{ asset('images/banana-painting-horizontal.png') }}" alt="{{ __('Banana Painting') }}">
                    <div class="text-end text-sm">
                        <p class="font-semibold">{{ __('Estimate #:id', ['id' => $estimate->id]) }}</p>
                        <p class="text-xs text-zinc-600">{{ $estimate->created_at?->timezone(config('app.display_timezone'))->format('M j, Y') }}</p>
                    </div>
                </div>
                <x-agreement.steps :step="1" :deposit="$depositCents > 0" />
                @include('partials.estimate-intro')
                @if (! $estimate->isSettled() && ($rows['optional'] !== [] || $rows['added'] !== []))
                    <nav class="homeowner-jumps" aria-label="{{ __('Jump to estimate details') }}">
                        <a href="#estimate-work" x-on:click.prevent="navigateTo($el.hash)">{{ __('Project') }}</a>
                        <a href="{{ $rows['optional'] !== [] ? '#estimate-optional' : '#estimate-added' }}" x-on:click.prevent="navigateTo($el.hash)">{{ __('Options') }}</a>
                        @if ($this->wording)
                            <a href="#estimate-terms" x-on:click.prevent="navigateTo($el.hash)">{{ __('Terms') }}</a>
                        @endif
                    </nav>
                @endif
            </div>
            <article data-test="option-{{ $option->id }}" class="homeowner-offer scroll-mt-24" id="estimate-work" tabindex="-1">
                <div class="grid min-w-0 grid-cols-1 gap-5">
                    <div class="flex flex-wrap items-start justify-between gap-3">
                        <div class="min-w-0 flex-1 basis-52">
                            <p class="homeowner-label">{{ $estimate->estimate_type->label() }}</p>
                            <h2 class="homeowner-heading mt-1">{{ $option->name === __('Option 1') ? __('Your painting project') : $option->name }}</h2>
                        </div>
                        <div class="sm:text-end">
                            <p class="homeowner-price">{{ Money::format($priced->totalCents, showCents: true) }}</p>
                            <p class="text-sm text-zinc-600">{{ $priced->taxCents > 0 ? __('Tax included') : __('Project total') }}</p>
                        </div>
                    </div>
                    @if ($scope !== [] || $option->description || isset($reference['reference_url']))
                        <div class="grid gap-4" data-test="homeowner-scope">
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

                    @foreach (['included' => 'Included in the price', 'added' => 'Options Added', 'optional' => 'Options'] as $status => $title)
                        @if ($status === 'optional')
                            <dl class="homeowner-sum" data-test="sums-{{ $option->id }}">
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
                            @if ($priced->totalCents > 0 && ! $estimate->isSettled())
                                <div class="homeowner-deposit flex flex-wrap items-center justify-between gap-2">
                                    @if ($depositCents > 0)
                                        <span class="font-semibold">{{ __('Deposit due on acceptance') }}</span>
                                        <strong>{{ Money::format($depositCents, showCents: true) }}</strong>
                                        <p class="flex w-full flex-wrap justify-between gap-2 text-sm">
                                            {{ __('Balance after the deposit') }}
                                            <span>{{ Money::format($priced->totalCents - $depositCents, showCents: true) }}</span>
                                        </p>
                                    @else
                                        {{ __('No deposit is due on acceptance.') }}
                                    @endif
                                </div>
                            @endif
                        @endif
                        @continue($rows[$status] === [] || ($status === 'optional' && $estimate->isSettled()))
                        <section wire:key="items-{{ $status }}" id="estimate-{{ $status }}" tabindex="-1" class="homeowner-items scroll-mt-24" data-test="items-{{ $status }}">
                            <header>
                                <h2 class="flex items-center gap-2 text-base font-semibold">
                                    <flux:icon :name="$status === 'optional' ? 'plus-circle' : 'check-circle'" class="size-5 shrink-0 text-wall-teal" />
                                    {{ __($title) }}
                                </h2>
                                @if ($status === 'added')
                                    <p class="text-sm text-zinc-600">{{ __('These options have been added to your total.') }}</p>
                                @elseif ($status === 'optional')
                                    <p class="text-sm text-zinc-600">{{ $editable ? __('Not included in your total. Add any you’d like and your total updates.') : __('These options are outside the total.') }}</p>
                                @endif
                            </header>
                            <ul class="mt-2 divide-y divide-zinc-200">
                                @foreach ($rows[$status] as $row)
                                    <li wire:key="{{ $status }}-{{ $row['key'] }}" class="grid grid-cols-[minmax(0,1fr)_auto] items-start gap-x-3 gap-y-1 py-3 text-[15px] last:pb-0 sm:grid-cols-[auto_minmax(0,1fr)_auto]">
                                        <span class="row-span-2 hidden size-9 place-items-center rounded-lg bg-card text-wall-teal sm:grid" aria-hidden="true">
                                            <flux:icon :name="str_starts_with($row['key'], 'area:') ? 'home' : 'paint-brush'" class="size-4" />
                                        </span>
                                        <h3 id="work-{{ $row['key'] }}" class="font-medium">{{ $row['title'] }}</h3>
                                        @if ($row['description'])
                                            <div @class(['estimate-prose row-start-2 whitespace-pre-line text-sm text-zinc-600 sm:col-start-2', 'max-sm:col-span-2' => $status === 'included'])>{{ \App\Support\Pricing\EstimateText::html($row['description']) }}</div>
                                        @endif
                                        <span class="col-start-2 row-start-1 sm:col-start-3 text-end font-medium tabular-nums">{{ Money::format($row['cents'], showCents: true) }}</span>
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
                                                @class(['group col-start-2 row-start-2 sm:col-start-3 inline-flex min-h-10 scroll-mt-24 scroll-mb-6 items-center justify-center gap-1.5 justify-self-end rounded-lg px-2.5 py-1 text-[13px] font-medium disabled:opacity-60 sm:min-h-7', 'bg-wall-teal/10 text-wall-teal hover:bg-wall-teal/15 sm:min-w-[104px]' => $status === 'optional', 'bg-wall-teal/10 text-wall-teal hover:bg-rose-50 hover:text-rose-700 sm:min-w-[88px]' => $status === 'added'])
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
                    <x-agreement.wording :wording="$this->wording" class="rounded-2xl border border-zinc-200 bg-card p-5 sm:p-8" />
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
