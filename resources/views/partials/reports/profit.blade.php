@php
    use App\Support\Money;
    use App\Support\Reports\ManagementProfit;
    use App\Models\Purchase;

    $profit = $this->management;
    $all = $profit->total();
    $names = $profit->shown->pluck('name','id');
    $margin = fn(int $value, int $revenue) => $revenue > 0 ? number_format(100 * $value / $revenue, 1).'%' : '—';
@endphp
<div class="flex flex-col gap-4" data-test="management-profit">
    <div class="flex flex-wrap items-center justify-between gap-3">
        <div>
            <div class="flex items-center gap-3">
                <flux:heading size="lg" level="2">{{ __('Management profit and loss') }}</flux:heading>
                <flux:badge :color="$profit->status()==='Final' ? 'green' : 'amber'" size="sm">{{ __($profit->status()) }}</flux:badge>
            </div>
            <flux:subheading>{{ $profit->company ? __('Company') : $names->join(', ') }} · {{ __('Whole months') }} · {{ implode(' – ',array_unique([$profit->months[0],last($profit->months)])) }}</flux:subheading>
        </div>
        <flux:button size="sm" icon="arrow-down-tray" wire:click="exportManagement">{{ __('Download P&L') }}</flux:button>
    </div>
    @if ($profit->finalMonths)
        <flux:text>{{ __('Final months') }} · {{ implode(', ', $profit->finalMonths) }}. {{ __('Reported totals are locked. Supporting activity and forecasts show current records.') }}</flux:text>
    @endif
    <div class="grid gap-3 sm:grid-cols-3">
        @foreach (['before','allocated','after'] as $metric)
            <div wire:key="profit-{{ $metric }}" class="rounded-xl border border-zinc-200 bg-card p-4">
                <flux:text>{{ __(ManagementProfit::LINES[$metric]) }}</flux:text>
                <p class="my-1 text-2xl font-semibold tabular-nums {{ $all[$metric] < 0 ? 'text-red-700' : 'text-ink' }}">{{ Money::format($all[$metric]) }}</p>
                <flux:text class="text-xs">{{ __('Prior period') }} · {{ Money::format($profit->previous[$metric]) }}</flux:text>
            </div>
        @endforeach
    </div>
    <flux:text>{{ __('Compared with') }} {{ implode(' – ',array_unique([$profit->priorMonths[0],last($profit->priorMonths)])) }}. {{ __('Each month, locations share corporate expenses in proportion to positive closed revenue. Filtering keeps each share fixed.') }}</flux:text>
    @if ($all['unallocated'])
        <flux:callout color="amber" icon="exclamation-triangle">{{ __('No positive revenue in one or more months. The company absorbs :amount directly.', ['amount'=>Money::format($all['unallocated'])]) }}</flux:callout>
    @endif
    @if ($profit->openAccruals)
        <flux:callout color="amber" icon="exclamation-triangle">{{ __('Open accruals at period end: :count. Check for actual costs before relying on these results.', ['count' => $profit->openAccruals]) }}</flux:callout>
    @endif
    @if ($profit->corporateAccrualCents)
        <flux:text>{{ __('Corporate overhead includes :amount in net accruals and reversals.', ['amount'=>Money::format($profit->corporateAccrualCents,true)]) }}</flux:text>
    @endif
    <div class="overflow-x-auto rounded-xl border border-zinc-200 bg-card px-4">
        <flux:table>
            <flux:table.columns>
                <flux:table.column>{{ __('Operating results') }}</flux:table.column>
                @foreach ($profit->columns as $id => $row)
                    <flux:table.column align="end">{{ $id ? $names[$id] : __('Company') }}</flux:table.column>
                @endforeach
                <flux:table.column align="end">{{ __('Prior period') }}</flux:table.column>
            </flux:table.columns>
            <flux:table.rows>
                @foreach (ManagementProfit::LINES as $key => $label)
                    @continue($key === 'unallocated' && !$profit->company)
                    @php($strong = in_array($key, ['gross','before','after'], true))
                    <flux:table.row :key="'result-'.$key" class="{{ $strong ? 'bg-zinc-50' : '' }}">
                        <flux:table.cell class="{{ $strong ? 'font-semibold text-ink' : '' }}">{{ __($label) }}</flux:table.cell>
                        @foreach ($profit->columns + ['prior'=>$profit->previous] as $id => $row)
                            <flux:table.cell align="end" class="tabular-nums {{ $strong ? 'font-semibold text-ink' : '' }}">
                                {{ $key === 'unallocated' && is_int($id) && $id ? '—' : Money::format($row[$key]) }}
                                @if($strong)<span class="block text-xs font-normal text-zinc-600">{{ $margin($row[$key], $row['revenue']) }}</span>@endif
                            </flux:table.cell>
                        @endforeach
                    </flux:table.row>
                @endforeach
            </flux:table.rows>
        </flux:table>
    </div>
    <flux:text>{{ __('Live Backoffice data. Revenue excludes tax and counts at financial close. Reclosing records only the change. Project pay uses the period due. Approved payroll imports include employer costs. Direct labor counts at job close. Unimported wages and book-only entries may be missing. Current months are still in progress.') }}</flux:text>
    <div class="divide-y divide-zinc-200 rounded-xl border border-zinc-200 bg-card px-4 text-sm text-zinc-700">
        <details class="py-3">
            <summary class="cursor-pointer font-medium text-ink">{{ __('Monthly results') }}</summary>
            <div class="overflow-x-auto">
                <flux:table>
                    <flux:table.columns>
                        <flux:table.column>{{ __('Month') }}</flux:table.column>
                        @foreach(['revenue','before','allocated','after'] as $key)
                            <flux:table.column align="end">{{ __(ManagementProfit::LINES[$key]) }}</flux:table.column>
                        @endforeach
                    </flux:table.columns>
                    <flux:table.rows>
                        @foreach($profit->monthly as $month => $row)
                            <flux:table.row :key="'month-'.$month">
                                <flux:table.cell>{{ $month }}</flux:table.cell>
                                @foreach(['revenue','before','allocated','after'] as $key)
                                    <flux:table.cell align="end" class="tabular-nums">{{ Money::format($row[$key]) }}</flux:table.cell>
                                @endforeach
                            </flux:table.row>
                        @endforeach
                    </flux:table.rows>
                </flux:table>
            </div>
        </details>
        <details class="py-3">
            <summary class="cursor-pointer font-medium text-ink">{{ __('Financial closes and corrections') }} · {{ count($profit->jobs) }}</summary>
            @foreach ($profit->jobs as $job)
                <div wire:key="close-{{ $loop->index }}" class="mt-3 flex flex-wrap justify-between gap-2">
                    <flux:link :href="route('projects.show',$job['id'])" wire:navigate>{{ $job['location'] }} · #{{ $job['id'] }} · {{ $job['month'] }} · {{ $job['correction'] ? __('Correction') : __('Close') }}</flux:link>
                    <span class="tabular-nums">{{ __('Revenue') }} {{ Money::format($job['revenue']) }} · {{ __('Costs') }} {{ Money::format($job['cost']) }} · {{ __('Gross profit') }} {{ Money::format($job['revenue']-$job['cost']) }}</span>
                </div>
            @endforeach
        </details>
        <details class="py-3">
            <summary class="cursor-pointer font-medium text-ink">{{ __('Overhead by category and receipt') }} · {{ count($profit->expenses) }}</summary>
            @foreach ($profit->expenses as $expense)
                <div wire:key="overhead-{{ $expense->id }}" class="mt-3 flex flex-wrap justify-between gap-2">
                    <span>{{ $expense->corporate ? __('Corporate') : $expense->location->name }} · {{ $expense->spent_on->toDateString() }} · {{ __(Purchase::OVERHEAD[$expense->kind]) }} · {{ $expense->vendor }}</span>
                    <span>{{ $expense->number() }} · {{ __(Purchase::LABELS[$expense->state]) }} {{ $expense->quickbooks_id }} · {{ Money::format($expense->amount_cents) }}</span>
                    @foreach ($expense->receipts as $file)
                        <a class="underline" href="{{ route('attachments.open',$file) }}" target="_blank" rel="noopener">{{ __('Receipt') }} {{ $loop->iteration }}</a>
                    @endforeach
                </div>
            @endforeach
            <div class="mt-3"><flux:link :href="route('purchases')" wire:navigate>{{ __('Purchases and expenses') }}</flux:link></div>
        </details>
    </div>
    <details class="rounded-xl border border-zinc-200 bg-card p-4 text-sm">
        <summary class="cursor-pointer font-medium text-ink">{{ __('Open-job forecast today') }} · {{ $profit->forecast['jobs'] }} {{ __('jobs') }}</summary>
        <div class="my-3 grid grid-cols-2 gap-3 sm:grid-cols-4">
            @foreach(['contract'=>'Contract value','costs'=>'Payouts and costs','reserved'=>'Reserved orders','margin'=>'Projected gross profit'] as $key => $name)
                <div><flux:text>{{ __($name) }}</flux:text><strong class="tabular-nums">{{ Money::format($profit->forecast[$key]) }}</strong></div>
            @endforeach
        </div>
        <flux:text>{{ __('Active jobs awaiting their first financial close. Only known costs and reservations are included. Missing payouts or future purchases can reduce the forecast. These figures stay outside closed results.') }}</flux:text>
    </details>
</div>
