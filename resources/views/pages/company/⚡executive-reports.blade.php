<?php

use App\Enums\Permission;
use App\Enums\ProjectProductionState;
use App\Enums\ReportRange;
use App\Livewire\ReportPage;
use App\Models\Location;
use App\Models\Project;
use App\Models\Subcontractor;
use App\Models\SubcontractorScorecard;
use App\Support\Money;
use App\Support\Performance\MarketingRow;
use App\Support\Projects\OutstandingBalances;
use App\Support\Reports\FinanceReport;
use App\Support\Reports\MarketingReport;
use App\Support\Reports\SalesReport;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;

return new #[Title('Executive reports')] class extends ReportPage
{
    #[Url(except: 'estimators')]
    public string $breakdown = 'estimators';

    public function boot(): void
    {
        $this->authorize(Permission::CompanyOverviewAccess);
        $this->authorize(Permission::ViewReports);
    }

    protected function centerPermission(): Permission
    {
        return Permission::CompanyOverviewAccess;
    }

    /** @return Collection<int, Location> */
    #[Computed]
    public function locations(): Collection
    {
        return parent::locations()->filter(fn (Location $location): bool => $this->user->hasPermissionAt(Permission::SalesAccess, $location)
            && $this->user->hasPermissionAt(Permission::MarketingAccess, $location)
            && $this->user->hasPermissionAt(Permission::ProductionAccess, $location))->values();
    }

    /** @return Collection<int, Location> */
    #[Computed]
    public function shown(): Collection
    {
        $shown = parent::shown();
        abort_if($this->locationId !== '' && (string) $shown->first()?->id !== $this->locationId, 403);

        return $shown;
    }

    /** @return array<string, string> */
    #[Computed]
    public function filters(): array
    {
        $filters = ['range' => $this->chosenRange->value];
        if ($this->chosenRange === ReportRange::Custom) {
            [$first, $last] = $this->customDays;
            $filters += ['from' => $first->toDateString(), 'to' => $last->toDateString()];
        }

        return $this->locationId === '' ? $filters : $filters + ['location' => $this->locationId];
    }

    #[Computed]
    public function sales(): SalesReport
    {
        return SalesReport::for($this->shown, $this->bounds);
    }

    #[Computed]
    public function marketing(): MarketingReport
    {
        return MarketingReport::for($this->shown, $this->bounds);
    }

    /** @return array<int, array<string, int>> */
    #[Computed]
    public function production(): array
    {
        $counts = Project::query()->standing()->releasedToProduction()->whereIn('location_id', $this->shown->modelKeys())
            ->selectRaw('location_id, production_state, count(*) as jobs')
            ->groupBy('location_id', 'production_state')->toBase()->get();

        $states = [];
        foreach ($counts as $row) {
            $states[(int) $row->location_id][(string) $row->production_state] = (int) $row->jobs;
        }

        return $states;
    }

    /**
     * Crew ratings use the overall score on each submitted scorecard.
     * Only load figures from the selected locations and their local days.
     *
     * @return list<array{name: string, url: string, cards: int, rating: string}>
     */
    #[Computed]
    public function crews(): array
    {
        if ($this->shown->isEmpty() || ! $this->shown->every(fn (Location $location): bool => $this->user->hasPermissionAt(Permission::ViewSubcontractors, $location))) {
            return [];
        }

        $scores = SubcontractorScorecard::query()
            ->where(function (Builder $query): void {
                foreach ($this->bounds as $locationId => [$from, $until]) {
                    $query->orWhere(fn (Builder $cards) => $cards
                        ->whereHas('project', fn (Builder $job) => $job->where('location_id', $locationId))
                        ->where('created_at', '>=', $from)->where('created_at', '<', $until));
                }
            })
            ->selectRaw('subcontractor_id, count(*) as cards, avg(overall) as rating')
            ->groupBy('subcontractor_id')->toBase()->get()->keyBy('subcontractor_id');

        $crews = Subcontractor::query()->whereKey($scores->keys()->all())->with('locations')->orderBy('business_name')->get();
        $rows = [];
        foreach ($crews as $crew) {
            if ($this->user->can('view', $crew)) {
                $score = $scores->get($crew->id);
                $rows[] = [
                    'name' => $crew->business_name,
                    'url' => route('production.subcontractors.show', $crew),
                    'cards' => (int) $score->cards,
                    'rating' => number_format((float) $score->rating, 1),
                ];
            }
        }

        return $rows;
    }

    /** @return array{jobs: int, cost: int, profit: int, outstanding: int, period: string}|null */
    #[Computed]
    public function finance(): ?array
    {
        if ($this->shown->isEmpty() || ($this->locationId === '' && ! $this->user->hasPermissionAcrossAllLocations(Permission::FinanceAccess))
            || ! $this->shown->every(fn (Location $location): bool => $this->user->hasPermissionAt(Permission::FinanceAccess, $location))) {
            return null;
        }

        [$from, $to] = $this->chosenRange->days(CarbonImmutable::now((string) config('app.display_timezone'))) ?? $this->customDays;
        $jobs = FinanceReport::for($this->shown, $from, $to)->jobCosts();
        $balances = OutstandingBalances::amounts(Project::query()->whereIn('location_id', $this->shown->modelKeys()));

        return [
            'jobs' => (int) $jobs->sum('jobs'),
            'cost' => (int) $jobs->sum('cost'),
            'profit' => (int) $jobs->sum('profit'),
            'outstanding' => (int) $balances->sum('cents'),
            'period' => $from->format('M j, Y').' – '.$to->format('M j, Y'),
        ];
    }
}; ?>

<section class="mx-auto flex w-full max-w-6xl min-w-0 flex-col gap-5" data-test="executive-reports">
    <header class="flex flex-wrap items-end justify-between gap-3">
        <div>
            <flux:heading size="xl" level="1">{{ __('Executive reports') }}</flux:heading>
            <flux:subheading>{{ __('Review sales, crews and current production work.') }}</flux:subheading>
        </div>
        <flux:button :href="route('company.performance', ['month' => $this->days()[1]->format('Y-m'), 'location' => $locationId ?: null])" icon="arrow-left" wire:navigate>{{ __('Monthly board') }}</flux:button>
    </header>

    @if ($this->shown->isEmpty())
        <flux:text>{{ __('No active locations are available for reporting.') }}</flux:text>
    @else
        @php
            $sales = $this->sales->figures();
            $marketing = $this->marketing->total();
            $percent = fn (?int $value): string => $value === null ? '—' : $value.'%';
            $filters = $this->filters;
            $finance = $this->finance;
            $source = in_array($breakdown, [MarketingReport::BY_LEAD_SOURCE, MarketingReport::BY_MARKETING_SOURCE], true);
        @endphp
        <div class="grid min-w-0 gap-3 rounded-xl border border-zinc-200 bg-card p-4 shadow-sm">
            @include('partials.reports.filters')
        </div>

        <div class="grid min-w-0 grid-cols-2 gap-3 lg:grid-cols-4">
            @foreach ([
                [__('Sold revenue'), Money::format($sales->netSoldCents()), __('After corrections')],
                [__('Average job size'), MarketingRow::money($sales->averageJobSizeCents()), __('Net sales per job sold')],
                [__('Booking rate'), $percent($marketing->bookingRate()), __(':issued issued / :leads leads received', ['issued' => $marketing->appointments, 'leads' => $marketing->leads])],
                [__('Close rate'), $percent($sales->closeRate()), __(':sold won / :demoed first demos', ['sold' => $sales->netWins(), 'demoed' => $sales->leadsDemoed])],
            ] as [$label, $value, $detail])
                <div wire:key="result-{{ $loop->index }}" class="flex min-w-0 flex-col gap-1 rounded-xl border border-zinc-200 bg-card p-4 shadow-sm">
                    <p class="text-sm font-medium text-zinc-600">{{ $label }}</p>
                    <p class="font-nav text-xl font-bold tabular-nums wrap-anywhere sm:text-2xl">{{ $value }}</p>
                    <p class="text-sm text-zinc-600">{{ $detail }}</p>
                </div>
            @endforeach
        </div>

        <section class="flex min-w-0 flex-col gap-4 rounded-xl border border-zinc-200 bg-card p-4 shadow-sm sm:p-5">
            <div class="flex flex-wrap items-center justify-between gap-3">
                <flux:heading size="lg" level="2">{{ __('Performance breakdown') }}</flux:heading>
                <div class="min-w-0">
                    <flux:select wire:model.live="breakdown" aria-label="{{ __('Group results by') }}">
                        @foreach (['estimators' => __('Estimators'), MarketingReport::BY_LEAD_SOURCE => __('Lead sources'), MarketingReport::BY_MARKETING_SOURCE => __('Marketing sources'), 'crews' => __('Crew scorecards')] as $key => $label)
                            <flux:select.option :value="$key" wire:key="breakdown-{{ $key }}">{{ $label }}</flux:select.option>
                        @endforeach
                    </flux:select>
                </div>
            </div>
            @if ($breakdown === 'crews')
                <flux:text class="text-sm">{{ __('Average overall rating out of five, based on scorecards submitted in this period. Open a crew for its complete history.') }}</flux:text>
                <ul class="divide-y divide-zinc-200">
                    @forelse ($this->crews as $crew)
                        <li wire:key="score-{{ $loop->index }}" class="flex flex-wrap items-center justify-between gap-3 py-3">
                            <flux:link :href="$crew['url']" class="wrap-anywhere" wire:navigate>{{ $crew['name'] }}</flux:link>
                            <span class="tabular-nums">{{ trans_choice(':count scorecard|:count scorecards', $crew['cards']) }} · <strong>{{ $crew['rating'] }} / 5</strong></span>
                        </li>
                    @empty
                        <li class="text-sm text-zinc-600">{{ __('No crew scorecards in this period.') }}</li>
                    @endforelse
                </ul>
            @else
                @php
                    $rows = $source ? $this->marketing->rows($breakdown) : $this->sales->bySalesperson();
                    $headings = $source
                        ? [__('Source'), __('Received'), __('Booking rate'), __('Close rate'), __('Sold revenue')]
                        : [__('Estimator'), __('Issued'), __('Close rate'), __('Average job'), __('Sold revenue')];
                @endphp
                <div class="min-w-0">
                    <div class="hidden gap-3 border-b border-zinc-200 pb-2 text-sm text-zinc-600 sm:grid sm:grid-cols-[minmax(0,1.5fr)_repeat(4,minmax(0,1fr))]">
                        @foreach ($headings as $heading)
                            <span wire:key="heading-{{ $loop->index }}" class="{{ $loop->first ? '' : 'text-right' }}">{{ $heading }}</span>
                        @endforeach
                    </div>
                    <ul class="divide-y divide-zinc-200">
                        @forelse ($rows as $id => $row)
                            @php
                                $metrics = $source
                                    ? [$row->leads, $percent($row->bookingRate()), $percent($row->closeRate()), Money::format($row->soldCents)]
                                    : [$row['figures']->netLeadsIssued(), $percent($row['figures']->closeRate()), MarketingRow::money($row['figures']->averageJobSizeCents()), Money::format($row['figures']->netSoldCents())];
                            @endphp
                            <li wire:key="detail-{{ $breakdown }}-{{ $id }}" class="grid min-w-0 grid-cols-2 items-baseline gap-3 py-3 text-sm wrap-anywhere sm:grid-cols-[minmax(0,1.5fr)_repeat(4,minmax(0,1fr))]">
                                <strong class="col-span-2 text-base sm:col-span-1">{{ $source ? $row->source : $row['name'] }}</strong>
                                @foreach ($metrics as $value)
                                    <span wire:key="value-{{ $breakdown }}-{{ $id }}-{{ $loop->index }}" class="tabular-nums sm:text-right">
                                        <span class="block text-xs text-zinc-600 sm:sr-only">{{ $headings[$loop->index + 1] }}</span>
                                        {{ $value }}
                                    </span>
                                @endforeach
                            </li>
                        @empty
                            <li class="pt-4 text-sm text-zinc-600">{{ __('No activity for this breakdown in the selected period.') }}</li>
                        @endforelse
                    </ul>
                </div>
                <flux:text class="text-sm">{{ __('Rates compare activity within these dates. A sale can come from an earlier visit. A dash means there was no activity to divide by.') }}</flux:text>
                <div class="flex flex-wrap gap-x-5 gap-y-2 text-sm">
                    <flux:link :href="route('sales.reports', $filters)" wire:navigate>{{ __('Appointments') }}</flux:link>
                    <flux:link :href="route('sales.reports.figures', $filters)" wire:navigate>{{ __('Sales figures') }}</flux:link>
                    <flux:link :href="route('marketing.reports', $filters + ($source ? ['by' => $breakdown] : []))" wire:navigate>{{ __('Marketing performance') }}</flux:link>
                </div>
            @endif
        </section>

        <section class="flex min-w-0 flex-col gap-3 rounded-xl border border-zinc-200 bg-card p-4 shadow-sm sm:p-5">
            <div>
                <flux:heading size="lg" level="2">{{ __('Production backlog today') }}</flux:heading>
                <flux:text class="text-sm">{{ __('Open jobs released to Production, regardless of the report dates. Select a location to review its jobs.') }}</flux:text>
            </div>
            <ul class="divide-y divide-zinc-200">
                @foreach ($this->shown as $location)
                    <li wire:key="backlog-{{ $location->id }}" class="grid gap-3 py-3 sm:grid-cols-[minmax(0,1fr)_minmax(0,3fr)]">
                        <flux:link :href="route('production.workspace', ['location' => $location->id])" class="font-semibold wrap-anywhere" wire:navigate>{{ $location->name }}</flux:link>
                        <dl class="grid grid-cols-2 gap-3 text-sm sm:grid-cols-4">
                            @foreach ([ProjectProductionState::NewFromSales, ProjectProductionState::PreProduction, ProjectProductionState::Scheduled, ProjectProductionState::InProgress] as $state)
                                <div wire:key="state-{{ $location->id }}-{{ $state->value }}">
                                    <dt class="text-zinc-600">{{ __($state->label()) }}</dt>
                                    <dd class="font-nav text-lg font-semibold tabular-nums">{{ $this->production[$location->id][$state->value] ?? 0 }}</dd>
                                </div>
                            @endforeach
                        </dl>
                    </li>
                @endforeach
            </ul>
        </section>

        @if ($finance)
            <section class="flex min-w-0 flex-col gap-4 rounded-xl border border-zinc-200 bg-card p-4 shadow-sm sm:p-5" data-test="executive-finance">
                <div>
                    <flux:heading size="lg" level="2">{{ __('Job costs and receivables') }}</flux:heading>
                    <flux:text class="text-sm">{{ __('Jobs with current margin approval from :dates, in company time. Outstanding balances include deposits and final invoices as of today.', ['dates' => $finance['period']]) }}</flux:text>
                </div>
                <dl class="grid grid-cols-2 gap-4 text-sm sm:grid-cols-4">
                    @foreach ([__('Approved jobs') => $finance['jobs'], __('Job costs') => Money::format($finance['cost']), __('Gross profit') => Money::format($finance['profit']), __('Outstanding today') => Money::format($finance['outstanding'])] as $label => $value)
                        <div wire:key="finance-{{ $loop->index }}" class="min-w-0">
                            <dt class="text-zinc-600">{{ $label }}</dt>
                            <dd class="font-nav text-lg font-semibold tabular-nums wrap-anywhere">{{ $value }}</dd>
                        </div>
                    @endforeach
                </dl>
                <div class="flex flex-wrap gap-x-5 gap-y-2 text-sm">
                    <flux:link :href="route('finance.reports', $filters)" wire:navigate>{{ __('Finance reports and profitability') }}</flux:link>
                    <flux:link :href="route('finance.job-costing', ['location' => $this->locationId ?: null])" wire:navigate>{{ __('Job costing') }}</flux:link>
                    <flux:link :href="route('finance.receivables', ['location' => $this->locationId ?: 'all'])" wire:navigate>{{ __('Review receivables') }}</flux:link>
                </div>
            </section>
        @endif
    @endif
</section>
