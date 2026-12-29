<?php

use App\Enums\Permission;
use App\Models\Location;
use App\Models\Project;
use App\Models\ProjectBalanceAdjustment;
use App\Models\ProjectInvoice;
use App\Models\ProjectPayment;
use App\Support\Access\CurrentLocation;
use App\Support\Money;
use App\Support\Projects\JobJourneyStep;
use App\Support\Projects\OutstandingBalances;
use App\Support\Projects\PaymentExceptions;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * Finance > Receivables (docs/slice-17-customer-payments-plan.md, step 17c;
 * product-architecture.md, 9.2 and 10.6; decision 162): every balance a
 * customer still owes at the Locations this person has Finance for, by how
 * long ago the final invoice went out, with who chases it; and the cash and
 * check payments waiting for Finance's approval.
 *
 * Read only: everything is recorded and approved on each job's page.
 */
return new #[Title('Receivables')] class extends Component
{
    use WithPagination;

    #[Url(as: 'location')]
    public string $locationId = '';

    #[Url(as: 'find', except: '')]
    public string $lookup = '';

    public function boot(): void
    {
        $this->authorize(Permission::FinanceAccess);
    }

    public function mount(): void
    {
        if ($this->locationId === '') {
            $working = app(CurrentLocation::class)->context(Auth::user());
            $this->locationId = $working?->isAllLocations ? 'all' : (string) $working?->location?->id;
        }
    }

    /**
     * The Locations this person has Finance for.
     *
     * @return Collection<int, Location>
     */
    #[Computed]
    public function locations(): Collection
    {
        return Auth::user()->locationsWhere(Permission::FinanceAccess)->sortBy('name')->values();
    }

    /**
     * The Locations shown: the one chosen, or all of them.
     *
     * @return list<int>
     */
    private function shownLocationIds(): array
    {
        $ids = array_values(array_map('intval', $this->locations->modelKeys()));

        return $this->locationId === 'all' ? $ids : array_values(array_filter($ids, fn (int $id): bool => (string) $id === $this->locationId));
    }

    /** @param  Builder<Project>  $jobs */
    private function matchingJobs(Builder $jobs): void
    {
        $jobs->whereIn('location_id', $this->shownLocationIds());
        OutstandingBalances::filterJobs($jobs, $this->lookup);
    }

    /**
     * Credits, refunds and write-offs waiting for someone to decide them, at
     * the Locations shown (slice 24, question 8). Decided on each job.
     *
     * @return LengthAwarePaginator<int, ProjectBalanceAdjustment>
     */
    #[Computed]
    public function adjustmentsWaiting(): LengthAwarePaginator
    {
        return ProjectBalanceAdjustment::query()
            ->where('status', ProjectBalanceAdjustment::STATUS_REQUESTED)
            ->whereHas('project', $this->matchingJobs(...))
            ->with('project')
            ->orderBy('id')
            ->paginate(OutstandingBalances::PER_PAGE, pageName: 'adjustmentsPage');
    }

    /** @return LengthAwarePaginator<int, ProjectPayment> */
    #[Computed]
    public function exceptions(): LengthAwarePaginator
    {
        return PaymentExceptions::forLocations($this->shownLocationIds())
            ->when(trim($this->lookup) !== '', fn (Builder $payments) => $payments->whereHas('project', $this->matchingJobs(...)))
            ->with('project')
            ->paginate(OutstandingBalances::PER_PAGE, pageName: 'exceptionsPage');
    }

    public function updatedLocationId(): void
    {
        $this->resetQueues();
    }

    public function updatedLookup(): void
    {
        $this->resetQueues();
    }

    private function resetQueues(): void
    {
        foreach (OutstandingBalances::sections() as $key) {
            $this->resetPage($key.'Page');
        }
    }

    /** @return array<string, array{total: int, rows: LengthAwarePaginator<int, \App\Support\Projects\Payments>}> */
    #[Computed]
    public function balances(): array
    {
        $pages = [];
        foreach ([...array_keys(OutstandingBalances::AGES), 'deposits'] as $key) {
            $pages[$key] = (int) $this->getPage($key.'Page');
        }

        return OutstandingBalances::pages($this->locations->whereIn('id', $this->shownLocationIds()), $pages, $this->lookup);
    }

    /**
     * Keep processing payments visible without asking Finance to approve them.
     *
     * @return LengthAwarePaginator<int, ProjectPayment>
     */
    #[Computed]
    public function awaitingApproval(): LengthAwarePaginator
    {
        return ProjectPayment::query()
            ->whereHas('project', $this->matchingJobs(...))
            ->where(fn (Builder $payments) => $payments->readyForApproval()
                ->orWhere(fn (Builder $processing) => $processing->where('outcome', ProjectPayment::PENDING)
                    ->whereNull('posting_missing_at')->whereNull('reversed_at')))
            ->with('project')
            ->orderBy('received_on')
            ->orderBy('id')
            ->paginate(OutstandingBalances::PER_PAGE, pageName: 'approvalsPage');
    }
}; ?>

<section class="mx-auto flex w-full max-w-6xl flex-col gap-5" data-test="finance-receivables">
    @php
        $balances = $this->balances;
        $deposits = $balances['deposits']['rows'];
        $queue = ['queue' => 'receivables', 'queue_location' => $locationId];
        $filtering = trim($lookup) !== '';
        if ($filtering) {
            $queue['queue_find'] = trim($lookup);
        }
        foreach (OutstandingBalances::sections() as $section) {
            $page = (int) $this->getPage($section.'Page');
            if ($page > 1) {
                $queue['queue_'.$section.'Page'] = $page;
            }
        }
        $total = array_sum(array_column($balances, 'total'));
        $pending = $this->exceptions->total() + $this->awaitingApproval->total() + $this->adjustmentsWaiting->total();
        $hasScope = $locationId === 'all' ? $this->locations->isNotEmpty() : $this->locations->contains(fn ($location) => (string) $location->id === $locationId);
    @endphp

    <div class="flex flex-wrap items-end justify-between gap-4">
        <div>
            <flux:heading size="xl" level="1">{{ __('Receivables') }}</flux:heading>
            <flux:subheading>{{ $locationId === 'all' ? __('Balances across your finance locations.') : __('Balances for :location.', ['location' => $this->locations->find($locationId)?->name ?? __('a location outside your finance access')]) }}</flux:subheading>
        </div>

        <div class="min-w-0 text-right" role="status">
            <div class="text-sm text-zinc-600">{{ $filtering ? __('Outstanding on matching jobs') : __('Total outstanding') }}</div>
            <div class="text-2xl font-bold tabular-nums text-ink" data-test="receivables-total">{{ Money::format($total) }}</div>
        </div>
    </div>

    @if ($this->locations->isNotEmpty())
        <div class="grid items-end gap-3 rounded-xl border border-zinc-200 bg-card p-4 shadow-sm sm:grid-cols-2">
            <flux:select wire:model.live="locationId" :label="__('Location')" data-test="receivables-location">
                <flux:select.option value="all">{{ __('All my finance locations') }}</flux:select.option>
                @foreach ($this->locations as $option)
                    <flux:select.option :value="$option->id" wire:key="receivables-location-{{ $option->id }}">{{ $option->name }}</flux:select.option>
                @endforeach
            </flux:select>
            <flux:input type="search" wire:model.live.debounce.400ms="lookup" icon="magnifying-glass" clearable :maxlength="ProjectInvoice::NUMBER_LENGTH" :label="__('Job or invoice number')" :placeholder="__('Enter the full number')" data-test="receivables-lookup" />
        </div>
    @endif

    {{-- Match the links to the live filters even during debounce or an earlier response. --}}
    <div
        wire:key="receivables-results-{{ md5(serialize([$locationId, $lookup])) }}"
        x-data="{ get updating() { return $wire.lookup !== @js($lookup) || $wire.locationId !== @js($locationId) } }"
        class="relative"
    >
        <div x-cloak x-show="updating" role="status" class="absolute inset-x-0 top-0 z-10 mx-auto w-fit rounded-lg bg-card px-4 py-2 text-sm font-medium text-ink shadow-sm">
            {{ __('Updating receivables…') }}
        </div>
        <div x-bind:inert="updating" x-bind:aria-busy="updating" class="flex flex-col gap-5 inert:opacity-50">
            @if (! $hasScope)
                <flux:text role="status">{{ __('Choose a location where you have Finance access to see balances.') }}</flux:text>
            @elseif ($filtering && $total === 0 && $pending === 0)
                <div role="status" class="rounded-xl border border-zinc-200 bg-card p-5">
                    <flux:heading size="lg" level="2">{{ __('No open items match this number') }}</flux:heading>
                    <flux:text>{{ __('Check the location and number, or clear the search to see all open items.') }}</flux:text>
                </div>
            @elseif ($total === 0 && $pending === 0)
                <div role="status" class="rounded-xl border border-zinc-200 bg-card p-5" data-test="receivables-clear">
                    <flux:heading size="lg" level="2">{{ __('No outstanding balances') }}</flux:heading>
                    <flux:text>{{ __('No deposits or final balances are owed. There are no pending approvals.') }}</flux:text>
                </div>
            @else
                <nav aria-label="{{ __('Open balances and reviews') }}" class="grid grid-cols-2 gap-3 lg:grid-cols-4">
                    @foreach ([
                        ['exceptions', __('Payment exceptions'), $this->exceptions->total()],
                        ['approvals', __('Awaiting verification'), $this->awaitingApproval->total()],
                        ['adjustments', __('Adjustment requests'), $this->adjustmentsWaiting->total()],
                        ['deposits', __('Unpaid deposits'), $deposits->total()],
                    ] as [$section, $label, $count])
                        <div wire:key="review-{{ $section }}" class="relative flex min-w-0 flex-col justify-between gap-1 rounded-xl border border-zinc-200 bg-card p-4 shadow-sm">
                            @if ($count)
                                <a href="#open-{{ $section }}" class="text-sm font-medium text-wall-teal after:absolute after:inset-0 hover:underline">{{ $label }}</a>
                            @else
                                <span class="text-sm text-zinc-600">{{ $label }}</span>
                            @endif
                            <span class="font-nav text-xl font-semibold tabular-nums text-ink">{{ number_format($count) }}</span>
                        </div>
                    @endforeach
                </nav>
                @if ($total > $balances['deposits']['total'])
                    <nav aria-label="{{ __('Final invoice aging') }}" class="flex flex-wrap gap-x-6 gap-y-3 text-sm">
                        @foreach (OutstandingBalances::AGES as $key => $label)
                            @if ($balances[$key]['total'] > 0)
                                <a wire:key="jump-{{ $key }}" href="#open-{{ $key }}" class="text-wall-teal hover:underline">{{ __($label) }} · <strong class="tabular-nums">{{ Money::format($balances[$key]['total']) }}</strong></a>
                            @endif
                        @endforeach
                    </nav>
                @endif
            @endif

            @if ($this->exceptions->total() > 0)
                <div id="open-exceptions" class="flex scroll-mt-24 flex-col gap-3 rounded-xl border border-red-300 bg-card p-5">
                    <flux:heading size="lg" level="2">{{ __('Payment exceptions') }}</flux:heading>
                    <flux:subheading>{{ __('Check the job balance and the original transaction before requesting another payment.') }}</flux:subheading>
                    @foreach ($this->exceptions as $payment)
                        <div class="flex flex-wrap items-center justify-between gap-2" wire:key="exception-{{ $payment->id }}">
                            <flux:link :href="JobJourneyStep::paymentsUrl($payment->project, $payment, $queue)" wire:navigate>
                                {{ __('Job #:number', ['number' => $payment->project_id]) }} · {{ $payment->project->title }} · {{ $payment->amount() }}
                            </flux:link>
                            <flux:text>{{ PaymentExceptions::action($payment) }}</flux:text>
                        </div>
                    @endforeach
                    {{ $this->exceptions->links() }}
                </div>
            @endif

            @if ($this->awaitingApproval->total() > 0)
                <div id="open-approvals" class="flex scroll-mt-24 flex-col gap-4 rounded-xl border border-amber-300 bg-card p-5" data-test="receivables-awaiting">
                    <div>
                        <flux:heading size="lg" level="2">{{ __('Payments awaiting verification') }}</flux:heading>
                        <flux:subheading>{{ __('Check the status before collecting again. Only payments marked for review need your approval.') }}</flux:subheading>
                    </div>

                    <ul class="flex flex-col divide-y divide-zinc-200">
                        @foreach ($this->awaitingApproval as $payment)
                            <li wire:key="awaiting-{{ $payment->id }}" class="flex flex-wrap items-start justify-between gap-3 py-3 first:pt-0 last:pb-0" data-test="receivables-awaiting-payment">
                                <div class="flex min-w-0 flex-1 basis-64 flex-col wrap-anywhere">
                                    <flux:link :href="JobJourneyStep::paymentsUrl($payment->project, $payment, $queue)" wire:navigate class="font-semibold">{{ __('Job #:number', ['number' => $payment->project->id]) }} · {{ $payment->project->title }} · {{ match (true) {
                                        $payment->outcome === ProjectPayment::PENDING => __('Waiting for Square'),
                                        $payment->requiresOtherApprover(Auth::user()) => __('Waiting for another approver'),
                                        default => __('Review payment'),
                                    } }}</flux:link>
                                    <span class="text-sm text-zinc-700">{{ $payment->amount() }} &middot; {{ __($payment->methodLabel()) }} &middot; {{ __('received :day', ['day' => $payment->received_on->format('M j, Y')]) }} &middot; {{ __('recorded by :name', ['name' => $payment->recorded_by_name ?? __('Unknown')]) }}</span>
                                </div>
                            </li>
                        @endforeach
                    </ul>
                    {{ $this->awaitingApproval->links() }}
                </div>
            @endif

            {{-- Credits, refunds and write-offs to decide (slice 24). Shown only when there are some. --}}
            @if ($this->adjustmentsWaiting->total() > 0)
                <div id="open-adjustments" class="flex scroll-mt-24 flex-col gap-4 rounded-xl border border-amber-300 bg-card p-5" data-test="receivables-adjustments">
                    <div>
                        <flux:heading size="lg" level="2">{{ __('Credits, refunds and write-offs waiting for approval') }}</flux:heading>
                        <flux:subheading>{{ __('Open the job to review the request. A different team member must approve it.') }}</flux:subheading>
                    </div>
                    <ul class="flex flex-col divide-y divide-zinc-200">
                        @foreach ($this->adjustmentsWaiting as $adjustment)
                            <li wire:key="adjustment-waiting-{{ $adjustment->id }}" class="flex flex-wrap items-start justify-between gap-3 py-3 first:pt-0 last:pb-0" data-test="receivables-adjustment">
                                <div class="flex min-w-0 flex-1 basis-64 flex-col wrap-anywhere">
                                    <flux:link :href="JobJourneyStep::panelUrl($adjustment->project, 'adjustments', $queue)" wire:navigate class="font-semibold">{{ __('Job #:number', ['number' => $adjustment->project->id]) }} · {{ $adjustment->project->title }} · {{ __('Review adjustment') }}</flux:link>
                                    <span class="text-sm text-zinc-700">{{ __($adjustment->kindLabel()) }}: {{ $adjustment->reason }}</span>
                                    <span class="text-sm text-zinc-500">{{ __('Asked by :name', ['name' => $adjustment->requested_by_name ?? __('Unknown')]) }}</span>
                                </div>
                                <span class="font-bold tabular-nums text-ink">{{ $adjustment->amount() }}</span>
                            </li>
                        @endforeach
                    </ul>
                    {{ $this->adjustmentsWaiting->links() }}
                </div>
            @endif

            @foreach ($total > $balances['deposits']['total'] ? OutstandingBalances::AGES : [] as $key => $label)
                @php
                    $group = $balances[$key]['rows'];
                @endphp

                <div id="open-{{ $key }}" wire:key="receivables-{{ $key }}" class="flex scroll-mt-24 flex-col rounded-xl border {{ $key === 'collections' && $group->isNotEmpty() ? 'border-rose-300' : 'border-zinc-200' }} bg-card {{ $group->isEmpty() ? 'gap-1 px-5 py-3' : 'gap-4 p-5' }}" data-test="receivables-{{ $key }}">
                    <div class="flex flex-wrap items-start justify-between gap-3">
                        <flux:heading size="lg" level="2">{{ __($label) }}</flux:heading>
                        <span class="font-bold tabular-nums text-ink">{{ Money::format($balances[$key]['total']) }}</span>
                    </div>

                    @if ($group->isEmpty())
                        <flux:text class="text-sm">{{ __('Nothing here.') }}</flux:text>
                    @else
                        <ul class="flex flex-col divide-y divide-zinc-200">
                            @foreach ($group as $owed)
                                @php
                                    $lastContact = $owed->contacts->first();
                                    $final = $owed->final();
                                    $delivery = $final->quickBooksDeliverySummary();
                                @endphp
                                <li wire:key="receivable-{{ $owed->project->id }}" class="flex flex-wrap items-start justify-between gap-3 py-3 first:pt-0 last:pb-0" data-test="receivable">
                                    <div class="flex min-w-0 flex-1 basis-64 flex-col wrap-anywhere">
                                        <flux:link :href="JobJourneyStep::paymentsUrl($owed->project, $final, $queue)" wire:navigate class="font-semibold">{{ __('Job #:number', ['number' => $owed->project->id]) }} · {{ $owed->project->title }} · {{ __('Review balance') }}</flux:link>
                                        <span class="text-sm text-zinc-700">
                                            @if ($delivery !== null)
                                                {{ $delivery }} &middot; {{ __('Due :day', ['day' => $owed->balanceDueOn()->format('M j, Y')]) }}
                                            @else
                                                {{ __('Final invoice #:number · Issued :issued · Due :due', ['number' => $final->number, 'issued' => $final->sent_on->format('M j, Y'), 'due' => $owed->balanceDueOn()->format('M j, Y')]) }}
                                            @endif
                                            @if ($owed->isLate()) &middot; {{ __('late fee applies') }}@endif
                                        </span>
                                        @if ($final->awaitsEmail())
                                            <span class="text-sm font-medium text-ink">{{ __('Sender: :owner', ['owner' => $final->senderLabel($owed->project)]) }}</span>
                                        @endif
                                        <span class="text-sm text-zinc-500">
                                            {{ $owed->project->location->name }} &middot; {{ __('chased by :who', ['who' => __($owed->chasedBy())]) }}
                                            @if ($lastContact !== null)
                                                &middot; {{ __('last contacted :day', ['day' => $lastContact->contacted_on->format('M j')]) }}
                                            @endif
                                        </span>
                                        @if ($owed->awaitingApprovalCents() > 0)
                                            <span class="text-sm font-medium text-amber-800">{{ __(':amount awaiting verification. Check before collecting again.', ['amount' => Money::format($owed->awaitingApprovalCents())]) }}</span>
                                        @elseif ($owed->isToChaseToday())
                                            <span class="text-sm font-medium text-wall-teal">{{ __('Follow up today') }}</span>
                                        @endif
                                    </div>
                                    <span class="font-bold tabular-nums text-ink">{{ $owed->balance() }}</span>
                                </li>
                            @endforeach
                        </ul>
                        {{ $group->links() }}
                    @endif
                </div>
            @endforeach

            @if ($total > 0)
                <div id="open-deposits" class="flex scroll-mt-24 flex-col gap-4 rounded-xl border border-zinc-200 bg-card p-5" data-test="receivables-deposits">
                    <div class="flex flex-wrap items-start justify-between gap-3">
                        <flux:heading size="lg" level="2">{{ __('Deposits not yet paid') }}</flux:heading>
                        <span class="font-bold tabular-nums text-ink">{{ Money::format($balances['deposits']['total']) }}</span>
                    </div>

                    @if ($deposits->isEmpty())
                        <flux:text class="text-sm">{{ __('Nothing here.') }}</flux:text>
                    @else
                        <ul class="flex flex-col divide-y divide-zinc-200">
                            @foreach ($deposits as $owed)
                                <li wire:key="deposit-owed-{{ $owed->project->id }}" class="flex flex-wrap items-start justify-between gap-3 py-3 first:pt-0 last:pb-0" data-test="deposit-owed">
                                    <div class="flex min-w-0 flex-1 basis-64 flex-col wrap-anywhere">
                                        <flux:link :href="JobJourneyStep::paymentsUrl($owed->project, $owed->deposit(), $queue)" wire:navigate class="font-semibold">{{ __('Job #:number', ['number' => $owed->project->id]) }} · {{ $owed->project->title }} · {{ __('Review deposit') }}</flux:link>
                                        <span class="text-sm text-zinc-700">{{ $owed->deposit()->quickBooksDeliverySummary() ?? __('Deposit invoice #:number · Issued :day', ['number' => $owed->deposit()->number, 'day' => $owed->deposit()->sent_on->format('M j, Y')]) }}</span>
                                        <span class="text-sm text-zinc-500">{{ $owed->project->location->name }}</span>
                                        @if ($owed->awaitingApprovalCents() > 0)
                                            <span class="text-sm font-medium text-amber-800">{{ __(':amount awaiting verification. Check before collecting again.', ['amount' => Money::format($owed->awaitingApprovalCents())]) }}</span>
                                        @endif
                                    </div>
                                    <span class="font-bold tabular-nums text-ink">{{ $owed->balance() }}</span>
                                </li>
                            @endforeach
                        </ul>
                        {{ $deposits->links() }}
                    @endif
                </div>
            @endif
        </div>
    </div>
</section>
