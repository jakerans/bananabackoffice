<?php

use App\Models\Accrual;
use App\Models\Location;
use App\Models\ProjectJobCostingStep;
use App\Models\User;
use App\Support\Compensation\PayPeriods;
use App\Support\Money;
use App\Support\Reports\ManageAccruals;
use App\Support\Reports\Reconciliation;
use Flux\Flux;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithPagination;

return new #[Title('Accruals and reversals')] class extends Component {
    use WithPagination;

    public string $month = '';
    public string $scope = 'job';
    public string $kind = 'materials';
    public string $target = '';
    public string $amount = '';
    public string $reference = '';
    public string $evidence = '';
    public string $offset = '';
    public string $reason = '';
    public string $history = '0';

    #[Locked]
    public int $reversing = 0;

    #[Locked]
    public string $digest = '';

    /** @var array<string,mixed> */
    #[Locked]
    public array $review = [];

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
    }

    public function updatedScope(): void
    {
        $this->target = '';
        $this->kind = $this->scope === 'job' ? 'materials' : 'overhead';
    }

    public function updatedMonth(): void
    {
        $this->resetPage();
    }

    public function updatedHistory(): void
    {
        $this->resetPage();
    }

    /** @return array{month:string,scope:string,kind:string,target:string,amount:string,reference:string,evidence:string} */
    private function details(): array
    {
        return ['month'=>$this->month,'scope'=>$this->scope,'kind'=>$this->kind,'target'=>$this->target,
            'amount'=>$this->amount,'reference'=>$this->reference,'evidence'=>$this->evidence];
    }

    public function inspect(ManageAccruals $ledger): void
    {
        $this->resetValidation();
        $this->reset('digest','review');
        $preview = $ledger->preview($this->reviewer(),$this->details());
        $this->digest = ManageAccruals::digest($preview);
        $this->review = $preview;
        Flux::modal('approve-accrual')->show();
    }

    public function approve(ManageAccruals $ledger): void
    {
        $actor = $this->reviewer();
        abort_if($this->digest === '',403);
        $entry = $ledger->approve($actor,$this->details(),$this->digest);
        $this->reset('review','digest','amount','reference','evidence','history');
        if ($entry->reversal_month) {
            $this->history = '1';
        }
        $this->resetPage();
        Flux::modal('approve-accrual')->close();
        Flux::toast(text: $entry->reversal_month ? __('Accrual and reversal recorded.') : __('Accrual added to management profit.'));
    }

    public function askReverse(int $id): void
    {
        $this->reviewer();
        $this->resetValidation();
        $this->reset('offset','reason');
        $this->reversing = Accrual::query()->whereNull('reversal_month')->findOrFail($id)->id;
        Flux::modal('reverse-accrual')->show();
    }

    public function reverse(ManageAccruals $ledger): void
    {
        $actor = $this->reviewer();
        abort_unless($this->reversing > 0,403);
        $ledger->reverse($actor,$this->reversing,$this->offset,$this->reason);
        $this->month = $this->offset;
        $this->history = '1';
        $this->reset('offset','reason','reversing','digest','review');
        $this->resetPage();
        Flux::modal('reverse-accrual')->close();
        Flux::toast(text: __('Reversal recorded. The original accrual stays in history.'));
    }

    /** @return array<string,mixed> */
    public function with(): array
    {
        $this->reviewer();
        $offices = Location::query()->active()->orderBy('name')->pluck('name','id');
        $open = Accrual::query()->whereNull('reversal_month');
        $outstanding = (int) (clone $open)->sum('amount_cents');
        $count = (clone $open)->count();
        $month = PayPeriods::isPeriod($this->month) ? $this->month : '';
        $approved = (int) Accrual::query()->where('month',$month)->sum('amount_cents');
        $reversed = (int) Accrual::query()->where('reversal_month',$month)->sum('amount_cents');
        $query = $this->history ? Accrual::query()->where(fn($q)=>$q->where('month',$month)->orWhere('reversal_month',$month)) : $open;
        $entries = $query->with(['location','approver','reverser'])->orderBy('month')->latest('id')->paginate(12);
        $selected = $this->reversing ? Accrual::query()->findOrFail($this->reversing) : null;
        $hints = [];
        foreach ($entries as $entry) {
            if ($entry->reversal_month) {
                continue;
            }
            if ($entry->project_id) {
                $close = ProjectJobCostingStep::query()->where('project_id',$entry->project_id)
                    ->where('kind',ProjectJobCostingStep::KIND_CLOSED)->latest('id')->first();
                if ($close?->created_at) {
                    $hints[$entry->id] = __('Check job close in :month for the actual cost.', ['month'=>PayPeriods::of($close->created_at,$entry->location)]);
                }
            } elseif ($match = ManageAccruals::recognizedMonth($entry->kind,$entry->location_id,$entry->reference)) {
                $hints[$entry->id] = __('Matching reference in :month. Verify the actual cost.', ['month'=>$match]);
            }
        }

        return compact('offices','count','outstanding','approved','reversed','entries','selected','hints');
    }
}; ?>

<section class="mx-auto flex w-full max-w-6xl flex-col gap-6" data-test="accruals">
    <div class="flex flex-wrap items-center justify-between gap-3">
        <div>
            <flux:heading size="xl" level="1">{{ __('Accruals and reversals') }}</flux:heading>
            <flux:subheading>{{ __('Record costs missing from management profit. Reverse each estimate when the actual cost appears.') }}</flux:subheading>
        </div>
        <flux:button :href="route('finance.reports')" wire:navigate>{{ __('Back to reports') }}</flux:button>
    </div>
    <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
        <flux:input wire:model.live="month" type="month" :label="__('Reporting month')" required />
        @foreach (['Approved this month'=>$approved,'Reversed this month'=>-$reversed,'Net cost this month'=>$approved-$reversed] as $label=>$value)
            <div class="rounded-xl border border-zinc-200 bg-card px-4 py-3" wire:key="metric-{{ $loop->index }}">
                <flux:text>{{ __($label) }}</flux:text>
                <p class="text-xl font-semibold tabular-nums text-ink">{{ Money::format($value,true) }}</p>
            </div>
        @endforeach
    </div>
    <div class="grid items-start gap-5 lg:grid-cols-2">
        <form wire:submit="inspect" class="flex flex-col gap-4 rounded-xl border border-zinc-200 bg-card p-5">
            <div>
                <flux:heading size="lg">{{ __('New accrual') }} · {{ $month }}</flux:heading>
                <flux:text>{{ __('Check the P&L first. Approved bills, imported payroll and closed job costs can already be included even if unpaid.') }}</flux:text>
            </div>
            <div class="grid gap-3 sm:grid-cols-2">
                <flux:select wire:model.live="scope" :label="__('Charge to')">
                    <option value="job">{{ __('Project') }}</option>
                    <option value="office">{{ __('Location') }}</option>
                    <option value="corporate">{{ __('Corporate') }}</option>
                </flux:select>
                <flux:select wire:model="kind" wire:key="kind-{{ $scope }}" :label="__('Cost type')">
                    @foreach ($scope === 'job' ? Accrual::DIRECT : Accrual::OVERHEAD as $code=>$name)
                        <option value="{{ $code }}">{{ __($name) }}</option>
                    @endforeach
                </flux:select>
                @if ($scope === 'job')
                    <flux:input wire:model="target" inputmode="numeric" :label="__('Project ID')" required />
                @elseif ($scope === 'office')
                    <flux:select wire:model="target" :label="__('Location')" required>
                        <option value="">{{ __('Choose location') }}</option>
                        @foreach ($offices as $id=>$name)<option value="{{ $id }}">{{ $name }}</option>@endforeach
                    </flux:select>
                @endif
                <flux:input wire:model="amount" inputmode="decimal" :label="__('Estimated cost ($)')" required />
            </div>
            @if ($scope === 'corporate')
                <flux:text>{{ __('Only shared corporate costs belong here. Revenue determines the split in each month.') }}</flux:text>
            @endif
            <flux:input wire:model="reference" :label="__('Unique source reference')" :description="__('Use a work order, receipt, bill or payroll run ID. Give separate items distinct references.')" maxlength="100" required />
            <flux:textarea wire:model="evidence" :label="__('Evidence and calculation')" :description="__('Explain when the cost was incurred and how you estimated it. Omit names and personal payroll details.')" rows="3" maxlength="500" required />
            <flux:error name="accrual" />
            <flux:error name="month" />
            <flux:button variant="primary" type="submit">{{ __('Review accrual') }}</flux:button>
            <flux:text size="sm">{{ __('This affects the Backoffice P&L only. It does not authorize spending, change job budgets or send a journal to QuickBooks.') }}</flux:text>
        </form>
        <div class="flex flex-col gap-4 rounded-xl border border-zinc-200 bg-card p-5">
            <div>
                <flux:heading size="lg">{{ __('Outstanding across all months') }}</flux:heading>
                <p class="text-2xl font-semibold tabular-nums text-ink">{{ Money::format($outstanding,true) }}</p>
                <flux:text>{{ __('Open estimates') }} · {{ $count }}</flux:text>
            </div>
            <flux:radio.group wire:model.live="history" variant="segmented" :aria-label="__('Show entries')">
                <flux:radio value="0">{{ __('All open') }}</flux:radio>
                <flux:radio value="1">{{ __('Month activity') }}</flux:radio>
            </flux:radio.group>
            @forelse ($entries as $entry)
                <div wire:key="accrual-{{ $entry->id }}" class="flex flex-col gap-2 border-t border-zinc-200 pt-4 wrap-anywhere">
                    <div class="flex flex-wrap items-start justify-between gap-2">
                        <div>
                            <flux:heading>{{ $entry->reference }}</flux:heading>
                            <flux:text>{{ $entry->location->name ?? __('Corporate') }} @if ($entry->project_id) · {{ __('Job') }} #{{ $entry->project_id }} @endif</flux:text>
                        </div>
                        <div class="font-semibold tabular-nums text-ink">{{ Money::format($entry->amount_cents,true) }}</div>
                    </div>
                    <flux:text>{{ __(Accrual::DIRECT[$entry->kind] ?? Accrual::OVERHEAD[$entry->kind]) }} · {{ __('Accrued') }} {{ $entry->month }}</flux:text>
                    @if ($entry->reversal_month)
                        <div><flux:badge size="sm">{{ __('Reversed') }} {{ $entry->reversal_month }} · {{ Money::format(-$entry->amount_cents,true) }}</flux:badge></div>
                    @elseif (isset($hints[$entry->id]))
                        <flux:callout color="amber">{{ $hints[$entry->id] }}</flux:callout>
                    @endif
                    <details class="text-sm text-zinc-700">
                        <summary class="cursor-pointer font-medium">{{ __('Evidence and history') }}</summary>
                        <flux:text class="mt-2">{{ __('Approved by') }} {{ $entry->approver->name }} · {{ $entry->created_at }} UTC</flux:text>
                        <flux:text>{{ $entry->evidence }}</flux:text>
                        @if ($entry->reversal_month)
                            <flux:text class="mt-2">{{ __('Reversed by') }} {{ $entry->reverser?->name }} · {{ $entry->reversed_at }} UTC</flux:text>
                            <flux:text>{{ $entry->reversal_evidence }}</flux:text>
                        @endif
                    </details>
                    @unless ($entry->reversal_month)
                        <div><flux:button size="sm" wire:click="askReverse({{ $entry->id }})">{{ __('Reverse accrual') }}</flux:button></div>
                    @endunless
                </div>
            @empty
                <flux:text>{{ $history ? __('No accruals or reversals for this month.') : __('No outstanding accruals.') }}</flux:text>
            @endforelse
            {{ $entries->links() }}
        </div>
    </div>

    <x-confirmation-modal name="approve-accrual" :title="__('Approve this accrual?')" :description="($review['destination'] ?? '').' · '.($review['month'] ?? '').' · '.Money::format($review['amount_cents'] ?? 0,true)" action="approve" :confirm-label="isset($review['match']) ? __('Approve both entries') : __('Approve accrual')" confirm-variant="primary" error="accrual">
        <flux:text>{{ $review['reference'] ?? '' }} · {{ $review['evidence'] ?? '' }}</flux:text>
        @if ($review['material'] ?? false)
            <flux:callout color="amber">{{ __('Material late cost. This exceeds the larger of $250 or 2% of closed revenue. Verify the evidence before approving.') }}</flux:callout>
        @endif
        @if (isset($review['match']))
            <flux:callout color="amber">{{ __('Purchase #:id for :cost already appears in :month. Confirm this is the same expense. Approval also reverses the full estimate in that month.', ['id'=>$review['match']['id'],'cost'=>Money::format($review['match']['cents'],true),'month'=>$review['match']['month']]) }}</flux:callout>
        @else
            <flux:text>{{ __('Confirm that this cost is missing from the P&L. It stays open until Finance records a reversal.') }}</flux:text>
        @endif
    </x-confirmation-modal>
    <x-confirmation-modal name="reverse-accrual" :title="__('Reverse this accrual?')" :description="($selected->reference ?? '').' · '.($selected->month ?? '').' · '.Money::format(-($selected->amount_cents ?? 0),true)" action="reverse" :confirm-label="__('Reverse accrual')" error="accrual">
        <flux:text>{{ __('Choose the month the actual cost enters the P&L. If it was included in the original month, use that month. The full estimate is offset once.') }}</flux:text>
        <flux:input wire:model="offset" type="month" :label="__('Reversal month')" required />
        <flux:textarea wire:model="reason" :label="__('Actual record reference or correction reason')" maxlength="500" required />
    </x-confirmation-modal>
</section>
