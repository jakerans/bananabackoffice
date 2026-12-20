@use('App\Support\Money')
@php
    $option = $entry['option'];
    $priced = $entry['priced'];
    $rows = $this->rows;
    $added = array_sum(array_column($rows['added'], 'cents'));
    $editable = ! $entry['stale'] && auth()->user()->can('update', $estimate);
    $property = $estimate->proposal?->property?->address ?? $estimate->lead->property?->address;
    $visit = \App\Support\Sales\VisitContext::reportable($estimate->lead, $visitId, auth()->user());
@endphp

<div class="min-h-screen bg-white text-slate-800 [overflow-wrap:anywhere]">
    <header class="sticky top-0 z-20 border-b border-slate-200 bg-white">
        <div class="mx-auto flex max-w-[1500px] flex-wrap items-center justify-between gap-3 px-4 py-3 sm:px-8">
            <img class="h-10 w-auto max-w-28 object-contain" src="{{ asset('images/banana-painting-horizontal.png') }}" alt="{{ __('Banana Painting') }}">
            <div class="flex flex-wrap items-center gap-x-5 gap-y-2">
                <div class="text-end text-sm leading-tight text-slate-500" role="status" aria-atomic="true">
                    {{ __('Total') }}
                    <span class="block text-lg font-semibold text-slate-800 tabular-nums" data-test="preview-total">{{ Money::format($priced->totalCents, showCents: true) }}</span>
                </div>
                @if ($editable && $this->canSign && $priced->totalCents > 0)
                    <flux:button variant="primary" wire:click="saveSelection(true)" wire:loading.attr="disabled" data-test="accept-{{ $option->id }}">{{ __('Accept Estimate') }}</flux:button>
                @endif
            </div>
        </div>
        @if ($entry['stale'] || $errors->any())
            <div role="alert" class="border-t border-amber-200 bg-amber-50 px-4 py-3 text-center text-sm">
                {{ $errors->first() ?: __('This estimate changed. Reopen the preview to review the current scope.') }}
                <a class="ms-2 font-medium underline" href="{{ route('leads.estimate.present', [$leadId, $estimateId, 'appointment' => $visitId]) }}">{{ __('Reload') }}</a>
            </div>
        @endif
    </header>

    <div class="mx-auto grid max-w-6xl items-start gap-5 px-3 pt-5 pb-12 sm:px-6 lg:grid-cols-[10rem_minmax(0,1fr)] lg:gap-8 lg:pt-12">
        <nav aria-label="{{ __('Estimate navigation') }}" class="flex gap-3 text-sm font-medium text-slate-600 lg:sticky lg:top-28 lg:flex-col lg:items-start"
            x-data="{ terms: window.location.hash.startsWith('#estimate-terms') || window.location.hash.startsWith('#agreement-section-') }"
            x-on:hashchange.window="terms = window.location.hash.startsWith('#estimate-terms') || window.location.hash.startsWith('#agreement-section-')"
        >
            <a href="#estimate" x-bind:aria-current="terms ? null : 'location'" class="rounded-md px-3 py-2 hover:bg-slate-100 aria-[current=location]:font-semibold aria-[current=location]:text-slate-950">{{ __('Estimate') }}</a>
            @if ($this->wording)
                <a href="#estimate-terms" x-bind:aria-current="terms ? 'location' : null" class="rounded-md px-3 py-2 hover:bg-slate-100 aria-[current=location]:font-semibold aria-[current=location]:text-slate-950">{{ __('Terms') }}</a>
            @endif
        </nav>

        <main class="flex min-w-0 flex-col gap-6">
            @if ($upcoming = $this->upcomingSigningVisit)
                <div class="flex flex-wrap items-center justify-between gap-3 rounded-lg border border-slate-200 p-4 text-sm">
                    {{ __('Signing opens at your appointment on :when.', ['when' => $upcoming->starts_at->copy()->timezone($upcoming->timezone)->format('D, M j \a\t g:i A T')]) }}
                    <flux:button size="sm" wire:click="$refresh" icon="arrow-path">{{ __('Check signing availability') }}</flux:button>
                </div>
            @endif

            <article id="estimate" data-test="option-{{ $option->id }}" class="scroll-mt-40 rounded-lg border border-slate-200 bg-white sm:scroll-mt-24">
                <div class="flex flex-wrap items-start justify-between gap-5 p-5 sm:p-10">
                    <div class="flex flex-wrap items-center gap-5">
                        <img class="h-14 w-auto max-w-36 object-contain" src="{{ asset('images/banana-painting-horizontal.png') }}" alt="{{ __('Banana Painting') }}">
                        <div>
                            <p class="text-lg font-medium">{{ __('Banana Painting') }} · {{ $estimate->location->name }}</p>
                            <p class="mt-2 text-sm text-slate-500">{{ $estimate->estimate_type->label() }} · {{ $estimate->created_at?->format('M j, Y') }}</p>
                        </div>
                    </div>
                    <div class="text-end">
                        <h1 class="text-lg font-medium">{{ __('Estimate') }}</h1>
                        <p class="mt-2 text-sm text-slate-500">{{ __('ID :id', ['id' => $estimateId]) }}</p>
                    </div>
                </div>
                <dl class="grid gap-4 border-y border-slate-200 p-5 sm:grid-cols-2 sm:px-10">
                    <div>
                        <dt class="text-sm text-slate-500">{{ __('Prepared for') }}</dt>
                        <dd class="mt-1">{{ $estimate->lead->displayName() }}</dd>
                    </div>
                    @if ($property)
                        <div>
                            <dt class="text-sm text-slate-500">{{ __('Job Address') }}</dt>
                            <dd class="mt-1">{{ $property }}</dd>
                        </div>
                    @endif
                </dl>
                <div class="grid gap-7 p-4 sm:p-8">
                    @if ($scope !== [] || $option->description || isset($reference['reference_url']) || $option->name !== __('Option 1'))
                        <div class="grid gap-4" data-test="homeowner-scope">
                            @if ($option->name !== __('Option 1'))
                                <h2 class="text-xl font-semibold">{{ $option->name }}</h2>
                            @endif
                            @if ($option->description)
                                <p class="whitespace-pre-line">{{ $option->description }}</p>
                            @endif
                            @foreach (\App\Models\Estimate::PRESENTATION_SCOPE as $field => $label)
                                @if (isset($scope[$field]))
                                    <section wire:key="scope-{{ $field }}">
                                        <h3 class="font-semibold">{{ __($label) }}</h3>
                                        <p class="mt-1 whitespace-pre-line text-slate-600">{{ $scope[$field] }}</p>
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
                            <dl class="ms-auto grid w-full max-w-sm grid-cols-[1fr_auto] gap-x-5 gap-y-2 text-sm tabular-nums" data-test="sums-{{ $option->id }}">
                                <dt>{{ __('Subtotal') }}</dt><dd class="text-end">{{ Money::format($priced->subtotalCents - $added, showCents: true) }}</dd>
                                @if ($rows['added'] !== [])
                                    <dt>{{ __('Options Added') }}</dt><dd class="text-end">{{ Money::format($added, showCents: true) }}</dd>
                                @endif
                                @foreach ($priced->discounts as $discount)
                                    @if ($discount['cents'] > 0)
                                        <dt class="text-teal-700">{{ $discount['discount']->name }}</dt>
                                        <dd class="text-end text-teal-700">&minus;{{ Money::format($discount['cents'], showCents: true) }}</dd>
                                    @endif
                                @endforeach
                                @if ($priced->taxCents > 0)
                                    <dt>{{ __('Tax') }}</dt><dd class="text-end">{{ Money::format($priced->taxCents, showCents: true) }}</dd>
                                @endif
                                <dt class="border-t border-slate-200 pt-3 text-lg font-semibold">{{ __('Total') }}</dt>
                                <dd class="border-t border-slate-200 pt-3 text-end text-lg font-semibold" data-test="price-{{ $option->id }}">{{ Money::format($priced->totalCents, showCents: true) }}</dd>
                            </dl>
                        @endif
                        @continue($rows[$status] === [] || ($status === 'optional' && $estimate->isSettled()))
                        <section wire:key="items-{{ $status }}" class="overflow-hidden rounded-lg border border-slate-200" data-test="items-{{ $status }}">
                            <div class="bg-slate-800 px-4 py-3 text-white">
                                <h2 class="font-medium">{{ __($title) }}</h2>
                                @if ($status === 'optional')
                                    <p class="mt-1 text-sm text-slate-200">{{ $editable ? __('Add any of these options to update your total.') : __('These options are outside the total.') }}</p>
                                @elseif ($status === 'added')
                                    <p class="mt-1 text-sm text-slate-200">{{ __('Your total includes these options.') }}</p>
                                @endif
                            </div>
                            <ul class="divide-y divide-slate-200">
                                @foreach ($rows[$status] as $row)
                                    <li wire:key="{{ $status }}-{{ $row['key'] }}" class="flex flex-wrap items-start justify-between gap-3 p-4">
                                        <div class="min-w-28 flex-1">
                                            <h3 id="work-{{ $row['key'] }}" class="font-medium">{{ $row['title'] }}</h3>
                                            @if ($row['description'])
                                                <p class="mt-1 whitespace-pre-line text-sm leading-6 text-slate-600">{{ $row['description'] }}</p>
                                            @endif
                                        </div>
                                        <div class="flex flex-col items-end gap-2">
                                            <span class="font-medium tabular-nums">{{ Money::format($row['cents'], showCents: true) }}</span>
                                            @if ($editable && $status !== 'included')
                                                <flux:button
                                                    size="sm"
                                                    aria-describedby="work-{{ $row['key'] }}"
                                                    :icon="$status === 'optional' ? 'plus' : 'minus'"
                                                    :variant="$status === 'optional' ? 'primary' : 'outline'"
                                                    wire:click="chooseExtra('{{ $row['key'] }}', {{ $status === 'optional' ? 'true' : 'false' }})"
                                                    wire:loading.attr="disabled"
                                                >{{ $status === 'optional' ? __('Add option') : __('Remove') }}</flux:button>
                                            @endif
                                        </div>
                                    </li>
                                @endforeach
                            </ul>
                        </section>
                    @endforeach
                </div>
            </article>
            @if ($this->wording)
                <section id="estimate-terms" class="scroll-mt-40 sm:scroll-mt-24">
                    <x-agreement.wording :wording="$this->wording" class="rounded-lg border border-slate-200 p-5 sm:p-10" />
                </section>
            @endif
        </main>
    </div>

    <footer class="sticky bottom-0 z-10 border-t border-slate-200 bg-white">
        <div class="mx-auto flex max-w-[1500px] flex-wrap items-center justify-between gap-2 px-3 py-2 sm:px-8">
            <flux:button :href="route('leads.estimate', [$leadId, $estimateId, 'appointment' => $visitId])" wire:navigate variant="ghost" icon="arrow-left" data-test="back-to-estimate">{{ __('Exit Preview') }}</flux:button>
            @if ($editable && $entry['changed'])
                <flux:button wire:click="saveSelection" wire:loading.attr="disabled">{{ __('Save selection') }}</flux:button>
            @elseif ($visit !== null && ! $estimate->isSettled())
                <flux:button :href="route('leads.report', [$leadId, $visit, 'estimate' => $estimateId])" wire:navigate data-test="finish-presentation">{{ __('Finish presentation') }}</flux:button>
            @endif
        </div>
    </footer>
</div>
