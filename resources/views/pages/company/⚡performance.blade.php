<?php

use App\Enums\Permission;
use App\Enums\ReportRange;
use App\Livewire\PerformanceBoard;
use App\Models\Location;
use App\Support\Money;
use App\Support\Performance\ExecutiveBoard;
use App\Support\Performance\MarketingRow;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;

/**
 * Company > Executive Board (docs/slice-25-marketing-and-executive-boards-plan.md,
 * step 25c; decision 183, questions 6 to 8; product-architecture.md, 18):
 * each Location's key numbers for a month side by side, and the company's,
 * each KPI with its own status; the leaderboard's top three. Each links to
 * its own board. For Company Overview access. Read only.
 */
return new #[Title('Executive Board')] class extends PerformanceBoard
{
    public function boot(): void
    {
        $this->authorize(Permission::CompanyOverviewAccess);
    }

    protected function boardPermission(): Permission
    {
        return Permission::CompanyOverviewAccess;
    }

    /** @return list<int> */
    #[Computed]
    public function financeLocations(): array
    {
        $viewer = Auth::user();

        return array_values($this->locations->filter(fn (Location $location): bool => $viewer->hasPermissionAt(Permission::FinanceAccess, $location))->modelKeys());
    }

    #[Computed]
    public function board(): ExecutiveBoard
    {
        return ExecutiveBoard::for($this->locations, $this->chosenMonth);
    }

    public function reportsUrl(): string
    {
        abort_if($this->locationId !== null && ! $this->locations->contains($this->locationId), 403);
        $first = CarbonImmutable::parse($this->chosenMonth.'-01');

        return route('company.performance.reports', [
            'range' => ReportRange::Custom->value,
            'from' => $first->toDateString(),
            'to' => $first->endOfMonth()->toDateString(),
            'location' => $this->locationId,
        ]);
    }
}; ?>

<section class="mx-auto flex w-full max-w-6xl min-w-0 flex-col gap-5" data-test="executive-board">
    @php
        $columns = $this->board->columns();
        $company = last($columns);
        $summary = $locationId === null ? $company : collect($columns)->firstWhere('locationId', $locationId);
        $boardFilters = ['month' => $this->chosenMonth, 'location' => $locationId];
        $canOpenFinance = fn (?int $id): bool => $id === null
            ? Auth::user()->hasPermissionAcrossAllLocations(Permission::FinanceAccess)
            : in_array($id, $this->financeLocations, true);
        $leaders = $this->board->leaders();
        $percent = fn (?float $value): string => $value === null ? '—' : rtrim(rtrim(number_format($value, 1), '0'), '.').'%';
        $paceWords = [ExecutiveBoard::ON_PACE => __('On pace'), ExecutiveBoard::BEHIND => __('Behind'), ExecutiveBoard::NO_TARGET => __('No target')];
        $paceColors = [ExecutiveBoard::ON_PACE => 'emerald', ExecutiveBoard::BEHIND => 'rose', ExecutiveBoard::NO_TARGET => 'zinc'];
    @endphp

    <div class="flex flex-wrap items-end justify-between gap-4">
        <div class="min-w-0 flex-1 basis-72">
            <flux:heading size="xl" level="1">{{ __('Executive Board') }}</flux:heading>
            <flux:subheading>{{ __(':location · :month', ['location' => $summary['name'] ?? __('Company'), 'month' => $this->chosenMonthWords()]) }}</flux:subheading>
        </div>
        <div class="flex min-w-0 flex-wrap items-end gap-3">
            <flux:select wire:model.live="month" :label="__('Month')" class="max-w-xs" data-test="executive-month">
                @foreach ($this->months as $option)
                    <flux:select.option :value="$option['value']" wire:key="month-{{ $option['value'] }}">{{ $option['label'] }}</flux:select.option>
                @endforeach
            </flux:select>
            @if (count($columns) > 1)
                <flux:select wire:model.live="locationId" :label="__('Compare locations')" data-test="executive-location">
                    <flux:select.option value="">{{ __('Company') }}</flux:select.option>
                    @foreach ($this->locations as $location)
                        <flux:select.option :value="$location->id" wire:key="select-column-{{ $location->id }}">{{ $location->name }}</flux:select.option>
                    @endforeach
                </flux:select>
            @endif
            <flux:button variant="primary" :href="$this->reportsUrl()" wire:navigate wire:loading.attr="inert" wire:target="locationId, month" data-test="explore-reports">{{ __('Explore reports') }}</flux:button>
            <flux:button icon="tv" :href="route('company.performance.tv')" data-test="enter-tv">{{ __('Enter TV Mode') }}</flux:button>
        </div>
    </div>

    @if ($summary)
        <dl aria-label="{{ __(':location in :month', ['location' => $summary['name'], 'month' => $this->chosenMonthWords()]) }}" class="grid grid-cols-2 gap-3 lg:grid-cols-4">
            @foreach ([
                __('Sold revenue') => Money::format($summary['sold']),
                __('Completed revenue') => Money::format($summary['completed']),
                __('Gross margin') => $percent($summary['marginPercent']),
                __('Cash collected') => Money::format($summary['cash']),
            ] as $label => $value)
                <div wire:key="summary-{{ $loop->index }}" class="min-w-0 rounded-xl border border-zinc-200 bg-card p-4 shadow-sm">
                    <dt class="text-sm text-zinc-600">{{ $label }}</dt>
                    <dd class="mt-1 font-nav text-lg font-bold tabular-nums wrap-anywhere sm:text-2xl">{{ $value }}</dd>
                </div>
            @endforeach
        </dl>
    @endif

    <div class="w-full min-w-0 rounded-xl border border-zinc-200 bg-card p-4 shadow-sm sm:p-5" data-test="executive-kpis">
        <flux:heading size="lg" level="2">{{ __('Location comparison') }}</flux:heading>
        <p class="mb-3 text-sm text-zinc-700" id="executive-period">
            {{ __('Revenue, margin and cash use :month. Late balances and jobs at risk reflect today.', ['month' => $this->chosenMonthWords()]) }}
            {{ __('Net profit uses the latest QuickBooks reports for that month.') }}
            @if (count($columns) > 1 && $company['netIncome'] !== null && in_array(null, array_column($columns, 'netIncome'), true))
                <strong>{{ __('Company net profit includes only locations with QuickBooks reports.') }}</strong>
            @endif
        </p>
        <div class="w-full min-w-0 overflow-x-auto" role="region" aria-label="{{ __('Location comparison') }}" aria-describedby="executive-period" tabindex="0">
            <table class="w-full table-fixed text-sm wrap-anywhere sm:min-w-[40rem] sm:table-auto">
                <thead>
                    <tr class="border-b border-zinc-200 text-left text-zinc-600">
                        <th scope="col" class="py-2 pe-4 font-medium">{{ $this->chosenMonthWords() }}</th>
                        @foreach ($columns as $column)
                            <th scope="col" wire:key="executive-head-{{ $loop->index }}" class="{{ $column['locationId'] !== $summary['locationId'] ? 'max-sm:hidden' : '' }} py-2 pe-4 text-right font-semibold {{ $loop->last && count($columns) > 1 ? 'text-ink' : 'text-zinc-700' }}">{{ __($column['name']) }}</th>
                        @endforeach
                    </tr>
                </thead>
                <tbody class="divide-y divide-zinc-100 tabular-nums">
                    <tr data-test="executive-sold">
                        <td class="py-2 pe-4"><flux:link :href="route('sales.performance', $boardFilters)" wire:navigate>{{ __('Sold revenue') }}</flux:link></td>
                        @foreach ($columns as $column)
                            <td wire:key="executive-sold-{{ $loop->index }}" class="{{ $column['locationId'] !== $summary['locationId'] ? 'max-sm:hidden' : '' }} py-2 pe-4 text-right">
                                <span class="block font-semibold text-ink">{{ Money::format($column['sold']) }}</span>
                                <span class="block text-xs text-zinc-500">{{ $column['target'] === null ? '' : __('of :target', ['target' => Money::format($column['target'])]) }}</span>
                                <flux:badge size="sm" :color="$paceColors[$column['pace']]">{{ $paceWords[$column['pace']] }}</flux:badge>
                            </td>
                        @endforeach
                    </tr>
                    @foreach ([['quarter', __('Sold this quarter')], ['year', __('Sold this year')]] as [$span, $label])
                        <tr wire:key="executive-{{ $span }}" data-test="executive-{{ $span }}">
                            <td class="py-2 pe-4">{{ $label }}</td>
                            @foreach ($columns as $column)
                                <td wire:key="executive-{{ $span }}-{{ $loop->index }}" class="{{ $column['locationId'] !== $summary['locationId'] ? 'max-sm:hidden' : '' }} py-2 pe-4 text-right">
                                    <span class="block font-semibold text-ink">{{ Money::format($column[$span.'Sold']) }}</span>
                                    <span class="block text-xs text-zinc-500">{{ $column[$span.'Goal'] === null ? '' : __('of :goal', ['goal' => Money::format($column[$span.'Goal'])]) }}</span>
                                </td>
                            @endforeach
                        </tr>
                    @endforeach
                    <tr data-test="executive-completed">
                        <td class="py-2 pe-4"><flux:link :href="route('production.performance', $boardFilters)" wire:navigate>{{ __('Completed revenue') }}</flux:link></td>
                        @foreach ($columns as $column)
                            <td wire:key="executive-completed-{{ $loop->index }}" class="{{ $column['locationId'] !== $summary['locationId'] ? 'max-sm:hidden' : '' }} py-2 pe-4 text-right font-semibold text-ink">{{ Money::format($column['completed']) }}</td>
                        @endforeach
                    </tr>
                    <tr data-test="executive-margin">
                        <td class="py-2 pe-4">{{ __('Gross margin') }}</td>
                        @foreach ($columns as $column)
                            @php
                                $belowTarget = $column['marginPercent'] !== null && $column['targetMargin'] !== null && $column['marginPercent'] < $column['targetMargin'];
                            @endphp
                            <td wire:key="executive-margin-{{ $loop->index }}" class="{{ $column['locationId'] !== $summary['locationId'] ? 'max-sm:hidden' : '' }} py-2 pe-4 text-right">
                                <span class="block font-semibold {{ $belowTarget ? 'text-rose-700' : 'text-ink' }}">{{ $percent($column['marginPercent']) }}</span>
                                @if ($belowTarget)
                                    <span class="block text-xs font-semibold text-rose-700">{{ __('Below target') }}</span>
                                @endif
                                @if ($column['targetMargin'] !== null)
                                    <span class="block text-xs text-zinc-500">{{ __('target :percent%', ['percent' => $column['targetMargin']]) }}</span>
                                @endif
                            </td>
                        @endforeach
                    </tr>
                    <tr data-test="executive-net-profit">
                        <td class="py-2 pe-4">{{ __('Net profit, from QuickBooks') }}</td>
                        @foreach ($columns as $column)
                            <td wire:key="executive-net-{{ $loop->index }}" class="{{ $column['locationId'] !== $summary['locationId'] ? 'max-sm:hidden' : '' }} py-2 pe-4 text-right">
                                <span class="block font-semibold {{ ($column['netProfit'] ?? 0) < 0 ? 'text-rose-700' : 'text-ink' }}">{{ $column['netProfit'] === null ? '—' : $percent($column['netProfit'] / 100) }}</span>
                                @if ($column['netIncome'] !== null)
                                    <span class="block text-xs text-zinc-500">{{ Money::format($column['netIncome']) }}</span>
                                @endif
                            </td>
                        @endforeach
                    </tr>
                    <tr data-test="executive-cash">
                        <td class="py-2 pe-4">{{ __('Cash collected') }}</td>
                        @foreach ($columns as $column)
                            <td wire:key="executive-cash-{{ $loop->index }}" class="{{ $column['locationId'] !== $summary['locationId'] ? 'max-sm:hidden' : '' }} py-2 pe-4 text-right font-semibold text-ink">
                                @if ($canOpenFinance($column['locationId']))
                                    <flux:link :href="route('finance.performance', ['location' => $column['locationId'], 'month' => $this->chosenMonth])" wire:navigate>
                                        <span class="sr-only">{{ __('Finance performance for :location', ['location' => $column['name']]) }}</span>
                                        {{ Money::format($column['cash']) }}
                                    </flux:link>
                                @else
                                    {{ Money::format($column['cash']) }}
                                @endif
                            </td>
                        @endforeach
                    </tr>
                    <tr data-test="executive-late">
                        <td class="py-2 pe-4">{{ __('Balances late / with Collections, now') }}<span class="block text-xs text-zinc-700">{{ __('Jobs 7–29 days / 30+ days from final invoice') }}</span></td>
                        @foreach ($columns as $column)
                            <td wire:key="executive-late-{{ $loop->index }}" class="{{ $column['locationId'] !== $summary['locationId'] ? 'max-sm:hidden' : '' }} py-2 pe-4 text-right font-semibold {{ $column['late'] + $column['collections'] > 0 ? 'text-rose-700' : 'text-ink' }}">
                                {{ $column['late'] }} / {{ $column['collections'] }}
                                @if ($column['late'] + $column['collections'] > 0 && $canOpenFinance($column['locationId']))
                                    <flux:link class="block" :href="route('finance.receivables', ['location' => $column['locationId'] ?? 'all'])" wire:navigate>
                                        {{ __('Review balances') }}<span class="sr-only"> {{ $column['name'] }}</span>
                                    </flux:link>
                                @endif
                            </td>
                        @endforeach
                    </tr>
                    <tr data-test="executive-leads">
                        <td class="py-2 pe-4"><flux:link :href="route('marketing.performance', $boardFilters)" wire:navigate>{{ __('Leads, cost per lead') }}</flux:link></td>
                        @foreach ($columns as $column)
                            <td wire:key="executive-leads-{{ $loop->index }}" class="{{ $column['locationId'] !== $summary['locationId'] ? 'max-sm:hidden' : '' }} py-2 pe-4 text-right">
                                <span class="block font-semibold text-ink">{{ $column['leads'] }}</span>
                                <span class="block text-xs text-zinc-500">{{ MarketingRow::money($column['costPerLead']) }}</span>
                            </td>
                        @endforeach
                    </tr>
                    <tr data-test="executive-at-risk">
                        <td class="py-2 pe-4">{{ __('Jobs at risk, now') }}</td>
                        @foreach ($columns as $column)
                            <td wire:key="executive-risk-{{ $loop->index }}" class="{{ $column['locationId'] !== $summary['locationId'] ? 'max-sm:hidden' : '' }} py-2 pe-4 text-right font-semibold {{ $column['atRisk'] > 0 ? 'text-rose-700' : 'text-ink' }}">
                                @if ($column['atRisk'] > 0)
                                    <flux:link :href="route('production.performance', ['location' => $column['locationId'], 'month' => $this->chosenMonth]).'#jobs-at-risk'" wire:navigate>
                                        {{ trans_choice('Review :count job|Review :count jobs', $column['atRisk']) }}<span class="sr-only"> {{ $column['name'] }}</span>
                                    </flux:link>
                                @else
                                    0
                                @endif
                            </td>
                        @endforeach
                    </tr>
                </tbody>
            </table>
        </div>
    </div>

    <div class="flex flex-col gap-3 rounded-xl border border-zinc-200 bg-card p-5" data-test="executive-leaders">
        <div class="flex flex-wrap items-baseline justify-between gap-2">
            <flux:heading size="lg" level="2">{{ __('Company Leaderboard, :month', ['month' => $this->chosenMonthWords()]) }}</flux:heading>
            <flux:link :href="route('sales.leaderboard')" wire:navigate class="text-sm">{{ __('Leaderboard') }}</flux:link>
        </div>
        @if ($leaders->isEmpty())
            <flux:text class="text-sm">{{ __('Nothing sold yet.') }}</flux:text>
        @else
            <ol class="flex flex-col divide-y divide-zinc-200">
                @foreach ($leaders as $row)
                    <li wire:key="executive-leader-{{ $row['id'] }}" class="flex items-center justify-between gap-3 py-2 first:pt-0 last:pb-0">
                        <span class="flex items-center gap-3"><span class="w-5 text-right font-nav font-bold text-zinc-500">{{ $loop->iteration }}</span><span class="text-ink">{{ $row['name'] }}</span></span>
                        <span class="font-nav font-bold tabular-nums text-ink">{{ Money::format($row['cents']) }}</span>
                    </li>
                @endforeach
            </ol>
        @endif
    </div>
</section>
