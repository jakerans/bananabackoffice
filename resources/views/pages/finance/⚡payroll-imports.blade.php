<?php

use App\Actions\Compensation\ImportPayroll;
use App\Enums\Permission;
use App\Models\Location;
use App\Models\PayrollImport;
use App\Models\User;
use App\Support\Compensation\PayrollFiles;
use App\Support\Money;
use Flux\Flux;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;
use Livewire\WithPagination;
use Symfony\Component\HttpFoundation\StreamedResponse;

return new #[Title('Payroll imports')] class extends Component {
    use WithFileUploads, WithPagination;

    public string $provider = '';
    public string $reference = '';
    public string $start = '';
    public string $end = '';
    public string $paid = '';
    public string $total = '';
    public ?TemporaryUploadedFile $earnings = null;
    public ?TemporaryUploadedFile $allocation = null;
    public string $reason = '';

    #[Locked]
    public int $selected = 0;

    #[Locked]
    public int $reversing = 0;

    /** @var array<string,mixed> */
    #[Locked]
    public array $review = [];

    public function mount(): void
    {
        $this->authorize(Permission::ManageCompensation);
    }

    private function reviewer(): User
    {
        $this->authorize(Permission::ManageCompensation);
        $user = Auth::user();
        abort_unless($user instanceof User, 403);

        return $user;
    }

    /** @return array{provider:string,reference:string,starts_on:string,ends_on:string,paid_on:string,total:string} */
    private function runDetails(): array
    {
        return ['provider'=>$this->provider,'reference'=>trim($this->reference),'starts_on'=>$this->start,
            'ends_on'=>$this->end,'paid_on'=>$this->paid,'total'=>$this->total];
    }

    public function template(string $type): StreamedResponse
    {
        $this->reviewer();
        $headers = PayrollFiles::HEADERS[$type] ?? abort(404);

        return response()->streamDownload(function () use ($headers): void {
            echo implode(',', $headers)."\r\n";
        }, 'payroll-'.$type.'.csv', ['Content-Type'=>'text/csv']);
    }

    public function inspect(ImportPayroll $payroll): void
    {
        $actor = $this->reviewer();
        $this->resetValidation();
        $this->reset('review','selected');
        $this->validate(['earnings'=>'required|file|max:2048','allocation'=>'required|file|max:2048']);
        $this->review = $payroll->preview($actor,$this->runDetails(),$this->earnings ?? abort(422),$this->allocation ?? abort(422));
    }

    public function approve(ImportPayroll $payroll): void
    {
        $actor = $this->reviewer();
        abort_unless($this->review && $this->earnings && $this->allocation,403);
        if ($this->review['run'] !== $this->runDetails()) {
            PayrollFiles::fail('The run details changed. Preview the allocation again.');
        }
        $run = $payroll->approve($actor,$this->runDetails(),$this->earnings,$this->allocation,$this->review['digest']);
        $this->reset('reference','start','end','paid','total','earnings','allocation','review');
        $this->resetPage();
        $this->selected = $run->id;
        Flux::modal('approve-import')->close();
        Flux::toast(text: __('Labor allocation approved.'));
    }

    public function showRun(int $id): void
    {
        $this->reviewer();
        $this->resetValidation();
        $this->reset('review');
        $this->selected = PayrollImport::query()->findOrFail($id)->id;
    }

    public function askReverse(int $id): void
    {
        $this->reviewer();
        $this->resetValidation();
        $this->reason = '';
        $this->reversing = PayrollImport::query()->where('active',true)->findOrFail($id)->id;
        Flux::modal('reverse-import')->show();
    }

    public function reverse(ImportPayroll $payroll): void
    {
        $payroll->reverse($this->reviewer(),$this->reversing,$this->reason);
        $this->selected = $this->reversing;
        $this->reset('reversing','review','reason');
        Flux::modal('reverse-import')->close();
        Flux::toast(text: __('Import reversed. Payroll records at the provider are unchanged.'));
    }

    /** @return array<string,mixed> */
    public function with(): array
    {
        $this->reviewer();
        $runs = PayrollImport::query()->select(['id','provider','reference','paid_on','total_cents','active'])->latest('id')->paginate(12);
        $current = $this->selected ? PayrollImport::query()->findOrFail($this->selected) : null;
        $reversal = $this->reversing ? PayrollImport::query()->findOrFail($this->reversing) : null;
        $offices = Location::query()->active()->orderBy('name')->pluck('name','id');
        $people = User::query()->orderBy('name')->get(['id','name','payroll_id']);
        $statementTotals = [];
        if ($current?->active) {
            $entries = DB::table('reconciliation_entries as e')->join('reconciliation_statements as s','s.id','=','e.statement_id')
                ->join('reconciliation_sources as a','a.id','=','s.source_id')
                ->where('s.current_version',true)->whereIn('a.kind',['payroll','books'])->where('e.posted_on',$current->paid_on)
                ->select(['a.name','e.amount_cents','e.details'])->orderBy('e.id')->cursor();
            foreach ($entries as $entry) {
                if (Crypt::decrypt($entry->details)['reference'] === $current->reference) {
                    $statementTotals[$entry->name] = ($statementTotals[$entry->name] ?? 0) - $entry->amount_cents;
                }
            }
        }
        $details = $current->breakdown ?? $this->review;

        return compact('runs','current','offices','people','reversal','details','statementTotals');
    }
}; ?>

<section class="mx-auto flex w-full max-w-6xl flex-col gap-6" data-test="payroll-imports">
    <div class="flex flex-wrap items-center justify-between gap-3">
        <div>
            <flux:heading size="xl" level="1">{{ __('Payroll imports') }}</flux:heading>
            <flux:subheading>{{ __('Review a completed employee payroll run and assign its cost to jobs, offices and corporate overhead.') }}</flux:subheading>
        </div>
        <flux:button :href="route('finance.payroll')" wire:navigate>{{ __('Back to payroll') }}</flux:button>
    </div>

    <details class="rounded-xl border border-zinc-200 bg-card p-4 text-sm text-zinc-700">
        <summary class="cursor-pointer font-semibold text-ink">{{ __('Prepare the CSVs and check employee IDs') }}</summary>
        <div class="mt-4 grid gap-4 md:grid-cols-2">
            <div>
                <flux:heading>{{ __('1. Earnings') }}</flux:heading>
                <flux:text>{{ __('Copy your payroll report into the template. Use one row per employee and earned month (YYYY-MM). Split earnings across month boundaries using actual records. Enter gross including variable pay, employer taxes and employer-paid benefits. Use 0 for empty amounts.') }}</flux:text>
                <flux:text class="mt-2">{{ __('For commissions, bonuses or adjustments enter the net variable amount and its finalized Backoffice period. Leave the period empty for base pay alone. Exclude contractor payments, reimbursements, net deposits and employee deductions.') }}</flux:text>
                <code class="mt-2 block wrap-anywhere">EMP1,2026-11,1000,80,20,0,</code>
            </div>
            <div>
                <flux:heading>{{ __('2. Allocation') }}</flux:heading>
                <flux:text>{{ __('Use the same payroll ID and earned month. Choose one method per employee per month. For job, enter each project ID and actual hours. For office, enter location IDs and approved percentages totaling 100. For corporate, leave the ID empty and use 100.') }}</flux:text>
                <code class="mt-2 block wrap-anywhere">EMP1,2026-11,job,123,24.5<br>EMP1,2026-11,job,456,15.5</code>
                <flux:text class="mt-2">{{ __('Office IDs') }} · @foreach($offices as $id=>$name){{ $name }} #{{ $id }} @endforeach</flux:text>
            </div>
        </div>
        <flux:text class="mt-4">{{ __('Use UTF-8 CSVs up to 2 MB and 5,000 rows each. Omit personal identifiers, bank details and tax IDs. Check payroll IDs again when changing providers.') }}</flux:text>
        <div class="mt-3 grid max-h-52 gap-2 overflow-y-auto sm:grid-cols-2 lg:grid-cols-3">
            @foreach ($people as $person)
                <flux:link :href="route('finance.payroll.person',$person)" wire:navigate wire:key="staff-{{ $person->id }}">{{ $person->name }} · {{ $person->payroll_id ?? __('Missing ID') }}</flux:link>
            @endforeach
        </div>
    </details>

    <form wire:submit="inspect" class="flex flex-col gap-4 rounded-xl border border-zinc-200 bg-card p-5">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <flux:heading size="lg">{{ __('Import a run') }}</flux:heading>
            <div class="flex flex-wrap gap-2">
                @foreach(['earnings'=>'Earnings CSV','allocation'=>'Allocation CSV'] as $key=>$label)
                    <flux:button size="sm" type="button" icon="arrow-down-tray" wire:click="template('{{ $key }}')">{{ __($label) }}</flux:button>
                @endforeach
            </div>
        </div>
        <div class="grid gap-4 md:grid-cols-3">
            <flux:select wire:model="provider" :label="__('Payroll provider')" required>
                <option value="">{{ __('Choose provider') }}</option>
                @foreach (PayrollImport::PROVIDERS as $id=>$name)<option value="{{ $id }}">{{ $name }}</option>@endforeach
            </flux:select>
            <flux:input wire:model="reference" :label="__('Provider run ID')" required />
            <flux:input wire:model="total" :label="__('Total employer cost')" inputmode="decimal" required />
            <flux:input wire:model="start" type="date" :label="__('Work from')" required />
            <flux:input wire:model="end" type="date" :label="__('Work through')" required />
            <flux:input wire:model="paid" type="date" :label="__('Paid on')" required />
        </div>
        <div class="grid gap-4 md:grid-cols-2">
            <flux:input type="file" wire:model="earnings" accept=".csv" :label="__('Earnings file')" required />
            <flux:input type="file" wire:model="allocation" accept=".csv" :label="__('Allocation file')" required />
        </div>
        @foreach($errors->all() as $error)<flux:text class="text-red-700">{{ $error }}</flux:text>@endforeach
        <div class="flex flex-wrap items-center gap-3">
            <flux:button type="submit" variant="primary" wire:loading.attr="disabled">{{ __('Preview allocation') }}</flux:button>
            <flux:text>{{ __('Approval updates Backoffice reporting only. It never issues pay or posts a journal.') }}</flux:text>
        </div>
    </form>

    @if($details)
        <div class="flex flex-col gap-4 rounded-xl border border-zinc-200 bg-card p-5" wire:key="review-{{ $details['digest'] }}-{{ $selected }}">
            <div class="flex flex-wrap items-center justify-between gap-3">
                <div>
                    <flux:heading size="lg">{{ PayrollImport::PROVIDERS[$details['run']['provider']] }} · {{ $details['run']['reference'] }}</flux:heading>
                    <flux:text>{{ $details['run']['starts_on'] }} – {{ $details['run']['ends_on'] }} · {{ __('Paid') }} {{ $details['run']['paid_on'] }}</flux:text>
                </div>
                @if ($current)
                    <flux:badge :color="$current->active ? 'green' : 'zinc'">{{ $current->active ? __('Approved') : __('Reversed') }}</flux:badge>
                @else
                    <flux:badge color="amber">{{ __('Preview') }}</flux:badge>
                @endif
            </div>
            <div class="grid grid-cols-2 gap-3 sm:grid-cols-4">
                @foreach (['gross'=>'Gross wages','taxes'=>'Employer taxes','benefits'=>'Employer benefits','total'=>'Total employer cost'] as $field=>$label)
                    <div class="rounded-lg bg-zinc-50 p-3">
                        <flux:text>{{ __($label) }}</flux:text>
                        <div class="font-semibold tabular-nums text-ink">{{ Money::format($details[$field],true) }}</div>
                    </div>
                @endforeach
            </div>
            <flux:text>{{ __('Already counted') }} · {{ __('Project compensation') }} {{ Money::format($details['linked']) }} · {{ __('Manual W-2 labor') }} {{ Money::format($details['manual']) }}</flux:text>
            <div class="overflow-x-auto">
                <flux:table>
                    <flux:table.columns>
                        <flux:table.column>{{ __('Earned') }}</flux:table.column>
                        <flux:table.column>{{ __('Destination') }}</flux:table.column>
                        <flux:table.column align="end">{{ __('Manual labor included') }}</flux:table.column>
                        <flux:table.column align="end">{{ __('Additional cost') }}</flux:table.column>
                    </flux:table.columns>
                    <flux:table.rows>
                        @foreach($details['targets'] as $target)
                            <flux:table.row :key="'target-'.$loop->index">
                                <flux:table.cell>{{ $target['earned_month'] }}</flux:table.cell>
                                <flux:table.cell>{{ $target['label'] }}</flux:table.cell>
                                <flux:table.cell align="end">{{ Money::format($target['manual'],true) }}</flux:table.cell>
                                <flux:table.cell align="end" class="font-semibold">{{ Money::format($target['amount_cents'],true) }}</flux:table.cell>
                            </flux:table.row>
                        @endforeach
                    </flux:table.rows>
                </flux:table>
            </div>
            <details>
                <summary class="cursor-pointer text-sm font-medium text-ink">{{ __('Employee allocations') }} · {{ count($details['employees']) }}</summary>
                @foreach ($details['employees'] as $person)
                    <div wire:key="person-month-{{ $loop->index }}" class="mt-3 border-t border-zinc-200 pt-3 text-sm">
                        <strong>{{ $person['name'] }} · {{ $person['employee'] }} · {{ $person['month'] }}</strong>
                        <flux:text>{{ __('Gross') }} {{ Money::format($person['gross']) }} · {{ __('Employer costs') }} {{ Money::format($person['taxes']+$person['benefits']) }} · {{ __('Variable') }} {{ Money::format($person['variable']) }} {{ $person['period'] }} · {{ __('Project pay already counted') }} {{ Money::format($person['linked']) }}</flux:text>
                        @foreach($person['splits'] as $split)
                            <flux:text>{{ $split['label'] }} · {{ $split['weight']/100 }}{{ $person['basis']==='job' ? __(' hours') : '%' }} · {{ Money::format($split['amount'],true) }}</flux:text>
                        @endforeach
                    </div>
                @endforeach
            </details>
            <flux:text>{{ __('Direct labor counts in job budgets now and management profit at job close. Office and corporate payroll use the earned month. Existing project compensation stays in the period due.') }}</flux:text>
            @if(!$current)
                <flux:modal.trigger name="approve-import"><flux:button variant="primary">{{ __('Approve allocation') }}</flux:button></flux:modal.trigger>
            @elseif ($current->active)
                <div class="border-t border-zinc-200 pt-3">
                    <flux:heading>{{ __('Statement comparison') }}</flux:heading>
                    <flux:text>{{ __('Signed payroll and books activity with the same pay date and run reference. Use negative amounts for costs. Check differences against the source.') }}</flux:text>
                    @forelse($statementTotals as $source=>$cost)
                        <flux:text>{{ $source }} · {{ Money::format($cost,true) }} · {{ __('Difference') }} {{ Money::format($cost-$current->total_cents,true) }}</flux:text>
                    @empty
                        <flux:text>{{ __('No matching reference in imported statements.') }}</flux:text>
                    @endforelse
                    <flux:link :href="route('finance.reconciliation')" wire:navigate>{{ __('Reconciliation') }}</flux:link>
                </div>
                <div><flux:button size="sm" wire:click="askReverse({{ $current->id }})">{{ __('Reverse import') }}</flux:button></div>
            @else
                <flux:text>{{ $current->void_reason }}</flux:text>
            @endif
        </div>
    @endif

    <div class="rounded-xl border border-zinc-200 bg-card p-5">
        <flux:heading size="lg">{{ __('Import history') }}</flux:heading>
        @forelse($runs as $row)
            <div wire:key="run-{{ $row->id }}" class="mt-3 flex flex-wrap items-center justify-between gap-3 border-t border-zinc-200 pt-3">
                <flux:text>{{ $row->paid_on }} · {{ PayrollImport::PROVIDERS[$row->provider] }} · {{ $row->reference }} · {{ Money::format($row->total_cents,true) }} · {{ $row->active ? __('Approved') : __('Reversed') }}</flux:text>
                <flux:button size="sm" wire:click="showRun({{ $row->id }})">{{ __('View allocation') }}</flux:button>
            </div>
        @empty
            <flux:text>{{ __('No approved imports yet.') }}</flux:text>
        @endforelse
        {{ $runs->links() }}
    </div>

    <x-confirmation-modal name="approve-import" :title="__('Approve payroll allocation?')" :description="($review['run']['reference'] ?? '').' · '.Money::format($review['total'] ?? 0,true)" action="approve" :confirm-label="__('Approve allocation')" confirm-variant="primary" error="payrollImport">
        <flux:text>{{ __('Confirm the employee IDs, actual hours, approved office splits and compensation matches. These costs will enter management reporting.') }}</flux:text>
    </x-confirmation-modal>
    <x-confirmation-modal name="reverse-import" :title="__('Reverse payroll allocation?')" :description="($reversal->reference ?? '').' · '.Money::format($reversal->total_cents ?? 0,true)" action="reverse" :confirm-label="__('Reverse import')" error="payrollImport">
        <flux:text>{{ __('This removes the imported costs from active reporting and preserves their history. It does not reverse payments.') }}</flux:text>
        <flux:textarea wire:model="reason" :label="__('Reason')" required />
    </x-confirmation-modal>
</section>
