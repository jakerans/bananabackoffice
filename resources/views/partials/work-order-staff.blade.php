@use('App\Models\WorkPackageWindow')
@use('App\Support\Money')

@php
    $crew = $order->award->subcontractor;
    $matched = $order->award->matches($package);
@endphp

<div class="production-split print:hidden" x-show="panel === 'staff'">
    <div class="min-w-0 space-y-4">
        <section class="production-card space-y-4">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <h2 class="production-title">{{ __('Site & crew') }}</h2>
                @if ($this->mayRecord && ! $package->hasFinished())
                    <button type="button" wire:click="openArrival" class="cursor-pointer font-medium text-wall-teal hover:underline">
                        {{ $package->arrival_from === null && $package->arrival_contact_name === null ? __('Set arrival details') : __('Edit arrival details') }}
                    </button>
                @endif
            </div>
            <dl class="production-facts">
                <div class="sm:col-span-2">
                    <dt>{{ __('Job site') }}</dt>
                    <dd>{{ $order->project->property->address }}</dd>
                </div>
                <div>
                    <dt>{{ $package->isScheduled() ? __('Scheduled dates') : __('Proposed dates') }}</dt>
                    <dd>{{ WorkPackageWindow::describe($order->firstDay, $order->lastDay) }}</dd>
                </div>
                <div>
                    <dt>{{ __('First-day arrival · site local time') }}</dt>
                    <dd>{{ $package->arrivalWindowForCrew() ?? __('Time not confirmed') }}</dd>
                </div>
                <div>
                    <dt>{{ __('Assigned crew') }}</dt>
                    <dd>{{ $crew->business_name }} · {{ trans_choice(':count person minimum|:count people minimum', $package->minimum_crew) }}</dd>
                    <dd class="text-zinc-600">{{ $crew->contact_name }} @if ($crew->phoneForDisplay()) · {{ $crew->phoneForDisplay() }} @endif</dd>
                </div>
                <div>
                    <dt>{{ __('Arrival contact') }}</dt>
                    <dd>{{ $package->arrival_contact_name ?? __('Contact not confirmed') }}</dd>
                    @if ($package->arrival_contact_phone)
                        <dd>{{ $package->arrival_contact_phone }}</dd>
                    @endif
                </div>
            </dl>
            @if (filled($order->project->handoff?->access))
                <p class="production-note whitespace-pre-line"><strong class="mr-2">{{ __('Access') }}</strong>{{ $order->project->handoff->access }}</p>
            @endif
            @if ($this->mayRecord && ! $package->hasFinished() && ($package->arrival_from === null || $package->arrival_contact_name === null))
                <flux:text size="sm">{{ __('Give the crew an arrival window and someone to call for access.') }}</flux:text>
            @endif
        </section>

        <section class="production-card space-y-4">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <h2 class="production-title">{{ __('Scope & colors') }}</h2>
                <flux:badge size="sm" :color="$order->colors ? 'emerald' : 'amber'">{{ $order->colors ? __('Colors approved') : __('Awaiting colors') }}</flux:badge>
            </div>
            <div>
                <h3 class="font-semibold">{{ $package->name }}</h3>
                <p class="mt-1 whitespace-pre-line">{{ $package->scope }}</p>
            </div>
            @if ($exclusions = $order->handoffExclusions())
                <p class="production-note whitespace-pre-line"><strong class="mr-2">{{ __('Not included') }}</strong>{{ $exclusions }}</p>
            @endif
            @if ($order->colors)
                <dl class="divide-y divide-zinc-200 border-y border-zinc-200">
                    @foreach ($order->colors->lines as $line)
                        <div class="grid gap-1 py-3 sm:grid-cols-2" wire:key="staff-color-{{ $line->id }}">
                            <dt><strong>{{ $line->area }}</strong><span class="block text-xs text-zinc-600">{{ $line->surface }}</span></dt>
                            <dd>
                                <span class="font-medium">{{ $line->color() }}</span>
                                <span class="block text-xs text-zinc-600">{{ implode(' · ', array_filter([$line->manufacturer, $line->product, __($line->sheen->label())])) }}</span>
                            </dd>
                        </div>
                    @endforeach
                </dl>
                @if ($this->mayRecord)
                    <a href="{{ $colorsUrl }}" wire:navigate class="inline-block font-medium text-wall-teal hover:underline">{{ __('View approved colors') }} →</a>
                @endif
            @endif
        </section>

        @can('managePhotos', $package)
            <details class="production-card" data-test="manage-work-order-photos">
                <summary class="cursor-pointer text-sm font-medium">{{ __('Add or remove work order photos') }}</summary>
                <div class="mt-3 flex flex-col gap-3">
                    <flux:text size="sm">{{ __('Photos on this package appear in the crew’s printed and downloaded work order.') }}</flux:text>
                    <livewire:pages::projects.photos :attachable="$package" :journey-account-id="$journeyAccountId" :key="'order-photos-'.$package->id" />
                </div>
            </details>
        @endcan
    </div>

    <aside class="min-w-0 space-y-4">
        <section class="production-card space-y-4">
            <div class="flex items-center justify-between gap-2">
                <h2 class="production-title">{{ __('Delivery') }}</h2>
                <flux:badge size="sm" :color="$delivered ? 'emerald' : 'amber'">{{ $delivered ? __('Delivered') : __('Pending') }}</flux:badge>
            </div>
            <ul class="space-y-3">
                @foreach ([
                    [$order->colors !== null, __('Colors approved'), $order->colors?->approved_on?->format('M j, Y')],
                    [$package->isScheduled(), __('Schedule confirmed'), trans_choice(':count working day|:count working days', $package->working_days)],
                    [$matched, __('Scope and payout accepted'), $matched ? $order->award->accepted_by.' · '.$order->award->accepted_on->format('M j, Y') : null],
                ] as [$done, $label, $detail])
                    <li class="flex gap-2">
                        @if ($done)
                            <flux:icon.check-circle class="mt-0.5 size-4 shrink-0 text-emerald-700" />
                            <span class="sr-only">{{ __('Done') }}</span>
                        @else
                            <flux:icon.clock class="mt-0.5 size-4 shrink-0 text-amber-700" />
                            <span class="sr-only">{{ __('Pending') }}</span>
                        @endif
                        <div>
                            <div class="font-semibold">{{ $label }}</div>
                            @if ($detail)<div class="text-xs text-zinc-600">{{ $detail }}</div>@endif
                        </div>
                    </li>
                @endforeach
            </ul>
            <div class="border-t border-zinc-200 pt-3">
                <p class="font-semibold">{{ $copy->label() }}</p>
                <p class="text-xs text-zinc-600">{{ $copy->issuedAt->format('M j, Y · g:i A T') }}</p>
                @if ($order->lastSent !== null)
                    <flux:text class="mt-2 text-sm" data-test="work-order-last-sent">
                        {{ __('Sent :how on :day by :name.', ['how' => mb_strtolower(__($order->lastSent->method->label())), 'day' => $order->lastSent->sent_on->format('M j, Y'), 'name' => $order->lastSent->sent_by_name ?? __('Unknown')]) }}
                        {{ $order->lastSent->crew_copy_number === null ? __('That delivery was an unnumbered copy.') : __('Delivered crew copy :number.', ['number' => $order->lastSent->crew_copy_number]) }}
                        @if ($order->lastSent->crew_copy_number !== $copy->number)
                            <span>{{ __('Current crew copy :number has no recorded delivery.', ['number' => $copy->number]) }}</span>
                        @endif
                        @if ($order->changedSinceSent())
                            <span class="font-medium text-amber-700" data-test="work-order-changed">{{ $order->canBeSent() ? __('The order has changed. Send the updated copy to the crew.') : __('The order has changed since that delivery.') }}</span>
                        @endif
                    </flux:text>
                @else
                    <flux:text class="mt-2 text-sm" data-test="work-order-not-sent">{{ __('Not sent yet.') }}</flux:text>
                @endif
            </div>
            @if ($this->mayRecord)
                <flux:button class="w-full" wire:click="openSent({{ $copy->number }})" :disabled="! $order->canBeSent()" data-test="record-work-order-sent">{{ __('Record delivery') }}</flux:button>
            @endif
        </section>

        <section class="production-card space-y-3">
            <h2 class="production-title">{{ __('Crew payout') }}</h2>
            <div>
                <p class="text-sm text-zinc-600">{{ $crew->business_name }}</p>
                <p class="font-nav text-2xl font-semibold tabular-nums">{{ Money::format($order->payoutCents) }}</p>
            </div>
            <dl class="divide-y divide-zinc-200 tabular-nums">
                <div class="flex justify-between gap-2 py-2"><dt>{{ __('Insurance deduction') }}</dt><dd>{{ Money::format($order->deductionCents) }}</dd></div>
                <div class="flex justify-between gap-2 pt-2 font-semibold"><dt>{{ __('Net payout') }}</dt><dd>{{ Money::format($order->payoutAfterDeduction()) }}</dd></div>
            </dl>
        </section>

        <section class="production-card">
            <h2 class="production-title mb-2">{{ __('Production manager') }}</h2>
            <p class="font-medium">{{ $project->production_manager_name ?? __('Unassigned') }}</p>
            @if ($walkthrough === null)
                <flux:text class="mt-2 text-sm" data-test="work-order-walkthrough-missing">
                    {{ __('No walkthrough QR yet. Ask :salesperson to add a shareable video or project link to the Sales handoff.', ['salesperson' => $project->salesperson_name ?: __('Sales')]) }}
                    @can('completeHandoff', $project)
                        <flux:link :href="route('projects.handoff', $project)" wire:navigate>{{ __('Open Sales handoff') }}</flux:link>
                    @endcan
                </flux:text>
            @endif
        </section>
    </aside>
</div>
