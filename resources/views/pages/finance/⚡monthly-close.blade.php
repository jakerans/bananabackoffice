<?php

use App\Models\MonthlyClose;
use App\Models\User;
use App\Support\Compensation\PayPeriods;
use App\Support\Money;
use App\Support\Reports\CloseMonth;
use App\Support\Reports\CloseReview;
use App\Support\Reports\Reconciliation;
use Flux\Flux;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

return new #[Title('Monthly close')] class extends Component {
    public string $month = '';
    public string $step = 'cutoff';
    public string $note = '';
    public string $due = '';
    public int $office = 0;
    public string $books = '';
    public string $explained = '0';
    public string $explanation = '';
    public bool $noPayroll = false;

    /** @var array<string,string> */
    public array $coverage = [];

    #[Locked]
    public string $digest = '';

    #[Locked]
    public int $revision = 0;

    /** @var array{month:string,revision:int,digest:string,amount:int}|null */
    #[Locked]
    public ?array $confirmation = null;

    private function reviewer(): User
    {
        $actor = Auth::user();
        abort_unless($actor instanceof User,403);
        Reconciliation::authorize($actor);

        return $actor;
    }

    public function mount(): void
    {
        $this->reviewer();
        $this->month = PayPeriods::previous(PayPeriods::now());
        $this->due = CloseMonth::deadline($this->month);
    }

    public function updatedMonth(): void
    {
        $this->resetValidation();
        $this->reset('step','note','confirmation','office','books','explained','explanation','noPayroll','coverage');
        if (PayPeriods::isPeriod($this->month)) {
            $this->due = CloseMonth::deadline($this->month);
        }
    }

    public function updatedStep(): void
    {
        $this->resetValidation();
        $this->reset('note','office');
    }

    public function saveReview(CloseMonth $action): void
    {
        $action->review($this->reviewer(),$this->month,$this->revision,[
            'step'=>$this->step,'note'=>$this->note,'due'=>$this->due,'office'=>$this->office,'books'=>$this->books,
            'explained'=>$this->explained,'explanation'=>$this->explanation,'noPayroll'=>$this->noPayroll,'coverage'=>$this->coverage,
        ],$this->digest);
        $this->reset('note','office','confirmation','coverage');
        $steps=CloseMonth::latest(MonthlyClose::query()->where('month',$this->month)->first());
        $this->step = array_key_first(array_diff_key(CloseMonth::STEPS,$steps)) ?? 'profit';
        Flux::toast(text: __('Review recorded.'));
    }

    public function askLock(): void
    {
        $actor = $this->reviewer();
        $row = MonthlyClose::query()->where('month',$this->month)->firstOrFail();
        $trial = CloseReview::read($actor,$this->month);
        if ($row->locked_at || $this->revision !== $row->revision || $trial['digest'] !== $this->digest || CloseMonth::remaining($row,$trial)) {
            $this->addError('close',__('Review the latest checks before locking.'));
            return;
        }
        $this->confirmation = ['month'=>$this->month,'revision'=>$this->revision,'digest'=>$this->digest,'amount'=>$trial['columns'][0]['after']];
        Flux::modal('lock-month')->show();
    }

    public function finalizeMonth(CloseMonth $action): void
    {
        $actor = $this->reviewer();
        $target = $this->confirmation ?? abort(403);
        abort_unless($target['month']===$this->month,403);
        $action->lock($actor,$target['month'],$target['revision'],$target['digest']);
        $this->reset('confirmation');
        Flux::modal('lock-month')->close();
        Flux::toast(text: __('Monthly results are final.'));
    }

    /** @return array<string,mixed> */
    public function with(): array
    {
        $actor = $this->reviewer();
        $valid = PayPeriods::isPeriod($this->month) && $this->month >= '2000-01' && $this->month < PayPeriods::now();
        $row = $valid ? MonthlyClose::query()->where('month',$this->month)->first() : null;
        $locked = $row?->locked_at !== null;
        $trial = $valid ? ($row->snapshot ?? CloseReview::read($actor,$this->month)) : null;
        $this->revision = $row->revision ?? 0;
        $this->digest = $trial['digest'] ?? '';
        $steps = CloseMonth::latest($row);
        $pending = CloseMonth::pending($row);
        $remaining = $trial && !$locked ? CloseMonth::remaining($row,$trial) : [];
        $lastMonth = PayPeriods::previous(PayPeriods::now());

        return compact('trial','row','steps','pending','locked','remaining','lastMonth');
    }
}; ?>

<section class="mx-auto flex w-full max-w-6xl flex-col gap-5" data-test="monthly-close">
    <div class="flex flex-wrap items-center justify-between gap-4">
        <div>
            <flux:heading size="xl" level="1">{{ __('Monthly close') }}</flux:heading>
            <flux:subheading>{{ __('Review all locations together. Selecting a completed month runs the checks without saving or locking it.') }}</flux:subheading>
        </div>
        <flux:button :href="route('finance.reports')" wire:navigate>{{ __('Back to reports') }}</flux:button>
    </div>
    <div class="flex flex-wrap items-end gap-4">
        <div><flux:input type="month" :max="$lastMonth" min="2000-01" wire:model.live="month" :label="__('Reporting month')" /></div>
        @if ($trial)
            <flux:badge :color="$locked ? 'green' : 'amber'">{{ $locked ? __('Final') : __('Preliminary') }}</flux:badge>
            <flux:text>{{ __('Review due') }} {{ CloseMonth::deadline($month) }}</flux:text>
            @unless($locked)
                <flux:button wire:click="$refresh" icon="arrow-path" size="sm">{{ __('Run checks again') }}</flux:button>
            @endunless
        @endif
    </div>
    <flux:error name="close" />
    <flux:error name="statement" />
    @if (!$trial)
        <flux:callout color="amber">{{ __('Choose a completed month.') }}</flux:callout>
    @else
        <div class="overflow-x-auto rounded-xl border border-zinc-200 bg-card px-4">
            <flux:table>
                <flux:table.columns>
                    <flux:table.column>{{ __('Location') }}</flux:table.column>
                    @foreach (['Revenue','Gross profit','Before corporate','After corporate'] as $label)
                        <flux:table.column align="end">{{ __($label) }}</flux:table.column>
                    @endforeach
                </flux:table.columns>
                <flux:table.rows>
                    @foreach ($trial['columns'] as $id=>$column)
                        <flux:table.row :key="'close-'.$month.'-'.$id">
                            <flux:table.cell>{{ $trial['offices'][$id] ?? __('Company') }}</flux:table.cell>
                            @foreach (['revenue','gross','before','after'] as $key)
                                <flux:table.cell align="end" class="tabular-nums">{{ Money::format($column[$key],true) }}</flux:table.cell>
                            @endforeach
                        </flux:table.row>
                    @endforeach
                </flux:table.rows>
            </flux:table>
        </div>
        @if ($locked)
            <flux:callout color="green" icon="lock-closed">{{ __('Locked by Finance') }} #{{ $row->locked_by }} · {{ $row->locked_at }} UTC. {{ __('These figures are final. Later corrections belong in the current period.') }}</flux:callout>
        @elseif ($trial['issues'])
            <flux:callout color="amber" icon="exclamation-triangle">
                <flux:heading>{{ __('Resolve before locking') }}</flux:heading>
                <ul class="mt-2 list-disc space-y-1 ps-4 text-sm">
                    @foreach ($trial['issues'] as $issue)<li>{{ $issue }}</li>@endforeach
                </ul>
            </flux:callout>
        @endif

        <div class="grid items-start gap-5 lg:grid-cols-2">
            <div class="flex flex-col gap-4 rounded-xl border border-zinc-200 bg-card p-5">
                <flux:heading size="lg">{{ __('Month-end checks') }}</flux:heading>
                @foreach ($trial['stats'] as $label=>$count)
                    <div class="flex justify-between gap-3 text-sm"><span>{{ __($label) }}</span><strong>{{ $count }}</strong></div>
                @endforeach
                @foreach ($trial['late'] as $late)
                    <flux:text>{{ __('Late adjustment from') }} {{ $late['original'] }} · {{ $late['purchase_id'] ? __('Purchase').' #'.$late['purchase_id'] : __('Payroll allocation').' #'.$late['payroll_allocation_id'] }} · {{ Money::format($late['amount_cents'],true) }}</flux:text>
                @endforeach
                <div class="flex flex-wrap gap-3 text-sm">
                    @foreach (['finance.reconciliation'=>'Reconciliation','finance.quickbooks-history'=>'QuickBooks history','finance.job-costing'=>'Job costing','finance.receivables'=>'Receivables','purchases'=>'Purchases','finance.accruals'=>'Accruals','finance.payroll'=>'Payroll'] as $route=>$title)
                        <flux:link :href="route($route)" wire:navigate>{{ __($title) }}</flux:link>
                    @endforeach
                </div>
                <flux:separator />
                <flux:heading size="lg">{{ __('Close checklist') }}</flux:heading>
                @foreach (CloseMonth::STEPS as $key=>$label)
                    @php($item = $steps[$key] ?? null)
                    <div class="flex items-start justify-between gap-2">
                        <div class="text-sm">
                            {{ __($label) }}
                            @if ($item)<flux:text size="sm">{{ $item['name'] }} · {{ __('Due') }} {{ $item['due'] }}</flux:text>@endif
                        </div>
                        @if ($item && !$locked && in_array($key,['finance','profit'],true) && ($item['digest']!==$digest || ($key==='profit' && $item['revision']!==$revision)))
                            <flux:badge color="amber" size="sm">{{ __('Recheck') }}</flux:badge>
                        @elseif ($item)
                            <flux:badge color="green" size="sm">{{ __('Done') }}</flux:badge>
                        @else
                            <flux:badge size="sm">{{ __('Open') }}</flux:badge>
                        @endif
                    </div>
                @endforeach
                @foreach ($pending as $request)
                    <flux:text>{{ __('Waiting for GM approval') }} · {{ $trial['offices'][$request['office']] ?? '' }} · {{ $request['due'] }}</flux:text>
                @endforeach
            </div>

            <div class="flex flex-col gap-4">
                @unless ($locked)
                    <form wire:submit="saveReview" class="flex flex-col gap-4 rounded-xl border border-zinc-200 bg-card p-5">
                        <flux:heading size="lg">{{ __('Record a review') }}</flux:heading>
                        <flux:select wire:model.live="step" :label="__('Check')">
                            @foreach (CloseMonth::STEPS + ['request'=>'Request GM exception approval'] as $key=>$label)
                                <option value="{{ $key }}">{{ __($label) }}</option>
                            @endforeach
                        </flux:select>
                        @if ($step==='request')
                            <flux:select wire:model="office" :label="__('Location')" required>
                                <option value="0">{{ __('Choose location') }}</option>
                                @foreach($trial['offices'] as $id=>$name)<option value="{{ $id }}">{{ $name }}</option>@endforeach
                            </flux:select>
                            <flux:text>{{ __('This note goes to the location manager under Location profitability. Omit private payroll, banking and customer details.') }}</flux:text>
                        @elseif ($step==='exceptions')
                            <flux:text>{{ __('Request GM approval for each exception first. If there are none, record how you verified that.') }}</flux:text>
                        @elseif ($step==='profit')
                            <flux:text>{{ __('Backoffice after corporate overhead') }} · {{ Money::format($trial['columns'][0]['after'],true) }}</flux:text>
                            @if ($trial['books']!==null)
                                <flux:text>{{ __('QuickBooks shared net income') }} · {{ Money::format($trial['books'],true) }} · {{ $trial['bookDate'] }} UTC</flux:text>
                                <flux:text>{{ __('Difference') }} · {{ Money::format($trial['columns'][0]['after']-$trial['books'],true) }}</flux:text>
                            @else
                                <flux:input wire:model="books" :label="__('QuickBooks net income ($)')" :description="__('No current shared snapshot. Use the company accrual P&L for this month and cite it below.')" required />
                            @endif
                            <flux:input wire:model="explained" :label="__('Explained difference ($)')" :description="__('Backoffice minus QuickBooks, including the sign. Use 0 for an exact match.')" required />
                            <flux:textarea wire:model="explanation" :label="__('Difference breakdown and evidence')" rows="2" maxlength="500" />
                            @if ($trial['needsPayroll'])
                                <flux:checkbox wire:model="noPayroll" :label="__('I verified there was no employee payroll for this month.')" />
                            @endif
                        @elseif ($step==='cash')
                            <flux:text>{{ __('Check all bank and processor accounts, deposits, pending ACH and receivables. Include evidence for every item in transit.') }}</flux:text>
                            @foreach ($trial['unlinked'] as $key=>$label)
                                <flux:input wire:model="coverage.{{ $key }}" :label="$label" :description="__('Document this unmatched item or its grouped settlement.')" maxlength="500" required />
                            @endforeach
                        @elseif ($step==='accruals')
                            <flux:text>{{ __('Verify all pay runs, signed costs, payroll accruals and unpaid bills. Check each outstanding estimate for a missing reversal.') }}</flux:text>
                        @endif
                        <flux:input type="date" wire:model="due" :label="__('Due date')" required />
                        <flux:textarea wire:model="note" :label="__('Evidence and source reference')" :description="__('Your name and the review time will be recorded. Include the responsible team and supporting record.')" maxlength="500" rows="3" required />
                        <flux:button type="submit" variant="primary">{{ $step==='request' ? __('Request approval') : __('Record review') }}</flux:button>
                    </form>
                @endunless
                @if (isset($steps['profit']))
                    <div class="rounded-xl border border-zinc-200 bg-card p-4">
                        <flux:heading>{{ __('Reviewed comparison') }}</flux:heading>
                        <flux:text>{{ __('QuickBooks') }} {{ Money::format($steps['profit']['books'],true) }} · {{ __('Explained difference') }} {{ Money::format($steps['profit']['difference'],true) }}</flux:text>
                        <flux:text>{{ $steps['profit']['explanation'] }}</flux:text>
                        <flux:text>{{ $trial['bookDate'] ? __('Shared snapshot').' · '.$trial['bookDate'].' UTC' : __('Entered by Finance from the company report') }}</flux:text>
                        @if ($steps['profit']['noPayroll'])<flux:text>{{ __('No employee payroll confirmed') }}</flux:text>@endif
                    </div>
                @endif
                <details class="rounded-xl border border-zinc-200 bg-card p-4 text-sm">
                    <summary class="cursor-pointer font-semibold">{{ __('Review history') }} · {{ count($row->reviews ?? []) }}</summary>
                    @foreach (array_reverse($row->reviews ?? []) as $event)
                        <div class="mt-3 border-t border-zinc-200 pt-3 wrap-anywhere">
                            <strong>{{ __(CloseMonth::STEPS[$event['step']] ?? ($event['step']==='request' ? 'GM approval requested' : 'GM approved')) }}</strong>
                            {{ $trial['offices'][$event['office'] ?? 0] ?? '' }}
                            <flux:text>{{ $event['name'] }} · {{ $event['at'] }} UTC · {{ __('Due') }} {{ $event['due'] }}</flux:text>
                            <flux:text>{{ $event['note'] }}</flux:text>
                            @foreach ($event['coverage'] ?? [] as $key=>$reason)
                                <flux:text>{{ $event['bankItems'][$key] }} · {{ $reason }}</flux:text>
                            @endforeach
                        </div>
                    @endforeach
                </details>
                @unless ($locked)
                    <div class="flex flex-col gap-3 rounded-xl border border-zinc-200 bg-card p-5">
                        <flux:heading>{{ __('Finalize company P&L') }}</flux:heading>
                        @if ($remaining)<flux:text>{{ $remaining[0] }}</flux:text>@endif
                        <flux:button variant="primary" icon="lock-closed" :disabled="count($remaining)>0" wire:click="askLock">{{ __('Lock month') }}</flux:button>
                    </div>
                @endunless
            </div>
        </div>
    @endif
    <x-confirmation-modal name="lock-month" :title="__('Lock the company P&L?')" :description="($confirmation['month'] ?? '').' · '.Money::format($confirmation['amount'] ?? 0,true)" action="finalizeMonth" :confirm-label="__('Lock month')" error="close">
        <flux:text>{{ __('This permanently freezes the company and location totals. Record later adjustments in the current month. QuickBooks is unchanged.') }}</flux:text>
    </x-confirmation-modal>
</section>
