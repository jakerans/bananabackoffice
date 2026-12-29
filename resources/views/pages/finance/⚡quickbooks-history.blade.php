<?php

use App\Actions\QuickBooks\ImportHistory;
use App\Models\Location;
use App\Models\QuickBooksHistory;
use App\Models\User;
use App\Support\Money;
use App\Support\Reports\Reconciliation;
use Flux\Flux;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;
use Livewire\WithPagination;
use Symfony\Component\HttpFoundation\StreamedResponse;

return new #[Title('QuickBooks history')] class extends Component {
    use WithFileUploads, WithPagination;

    public ?TemporaryUploadedFile $file = null;
    public string $filter = 'pending';
    public string $company = '';
    public string $kind = '';
    public string $month = '';

    /** @var array<string,mixed> */
    #[Locked]
    public array $preview = [];

    #[Locked]
    public int $entry = 0;

    #[Locked]
    public int $revision = 0;

    public string $type = '';
    public string $office = '';
    public string $job = '';
    public string $account = '';
    public string $evidence = '';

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
    }

    public function updated(string $property): void
    {
        if (in_array($property,['filter','company','kind','month'],true)) {
            $this->resetPage();
        }
        if ($property==='file'){
            $this->reset('preview');
        }
    }

    public function example(): StreamedResponse
    {
        $this->reviewer();

        return response()->streamDownload(function (): void {
            echo json_encode([
                'format'=>'quickbooks-history-v1','currency'=>'USD','from'=>'2026-10-01','through'=>'2026-10-31',
                'files'=>[[
                    'source'=>'sample','expense_count'=>1,'expense_cents'=>2500,'invoice_count'=>1,'invoice_cents'=>9000,
                    'expenses'=>[['id'=>'101','date'=>'2026-10-03','vendor'=>null,'payment_account'=>'Sample checking','amount_cents'=>2500]],
                    'invoices'=>[['id'=>'102','date'=>'2026-10-10','number'=>'A12','due'=>'2026-11-10','amount_cents'=>9000,'open_cents'=>9000]],
                ]],
            ],JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR);
        },'history-example.json',['Content-Type'=>'application/json']);
    }

    public function checkFile(ImportHistory $action): void
    {
        $actor=$this->reviewer();
        $this->resetValidation();
        $this->reset('preview');
        $this->validate(['file'=>'required|file|max:2048']);
        $this->preview=$action->preview($actor,$this->file ?? abort(422));
        Flux::modal('import-history')->show();
    }

    public function importFile(ImportHistory $action): void
    {
        $actor=$this->reviewer();
        $this->resetValidation();
        abort_unless($this->file && $this->preview,403);
        $count=$action->save($actor,$this->file,$this->preview);
        $this->reset('file','preview','filter','company','kind','month');
        $this->resetPage();
        Flux::modal('import-history')->close();
        Flux::toast(text: __('Added :count records for review.', ['count'=>$count]));
    }

    public function editEntry(int $id): void
    {
        $this->reviewer();
        $this->resetValidation();
        $row=QuickBooksHistory::query()->findOrFail($id);
        $this->entry=$row->id;
        $this->revision=$row->revision;
        $this->reset('type','office','job','account','evidence');
        Flux::modal('code-history')->show();
    }

    public function classify(ImportHistory $action): void
    {
        $actor=$this->reviewer();
        $this->resetValidation();
        $action->review($actor,$this->entry,$this->revision,[
            'type'=>$this->type,'office'=>in_array($this->type,['location','project'],true)?$this->office:null,
            'job'=>$this->type==='project'?$this->job:null,'account'=>$this->account,'evidence'=>$this->evidence,
        ]);
        $this->reset('entry','revision','account','evidence');
        $this->resetPage();
        Flux::modal('code-history')->close();
        Flux::toast(text: __('Backoffice review saved. QuickBooks is unchanged.'));
    }

    /** @return array<string,mixed> */
    public function with(): array
    {
        $this->reviewer();
        $query=QuickBooksHistory::query();
        if($this->filter==='pending'){
            $query->whereNull('classification');
        }elseif($this->filter==='reviewed'){
            $query->whereNotNull('classification');
        }
        if($this->company!==''){
            $query->where('source',$this->company);
        }
        if($this->kind!==''){
            $query->where('kind',$this->kind);
        }
        if(preg_match('/^\d{4}-(0[1-9]|1[0-2])$/D',$this->month)){
            $query->whereBetween('posted_on',[$this->month.'-01',\Carbon\CarbonImmutable::parse($this->month.'-01')->endOfMonth()->toDateString()]);
        }
        $entries=$query->orderBy('posted_on')->orderBy('id')->paginate(20);
        $companies=QuickBooksHistory::query()->distinct()->orderBy('source')->pluck('source');
        $pending=QuickBooksHistory::query()->whereNull('classification')->count();
        $target=$this->entry ? QuickBooksHistory::query()->findOrFail($this->entry) : null;
        $offices=$target ? Location::query()->active()->orderBy('name')->pluck('name','id') : [];
        $similar=$target?->kind==='expense' ? QuickBooksHistory::query()->where('kind','expense')->where('amount_cents',$target->amount_cents)
            ->whereKeyNot($target->id)->orderBy('posted_on')->limit(5)->get() : [];

        return compact('entries','companies','pending','target','offices','similar');
    }
}; ?>

<section class="mx-auto flex w-full max-w-6xl flex-col gap-5" data-test="quickbooks-history">
    <div>
        <flux:link :href="route('finance.reports')" wire:navigate>{{ __('Finance reports') }}</flux:link>
        <flux:heading size="xl" level="1" class="mt-2">{{ __('QuickBooks history') }}</flux:heading>
        <flux:text>{{ __('Review original transactions across company files. Coding here leaves QuickBooks, job costs and the management P&L unchanged.') }}</flux:text>
    </div>
    <form wire:submit="checkFile" class="flex flex-wrap items-end gap-4 rounded-xl border border-zinc-200 bg-card p-5">
        <div class="min-w-0 flex-1 basis-72">
            <flux:input type="file" wire:model="file" accept=".json" :label="__('Backoffice history file (.json)')" />
            <flux:text size="sm">{{ __('Use the same company codes on each import. Up to 2 MB and 5,000 records.') }}</flux:text>
            <flux:error name="file"/>
        </div>
        <flux:button type="button" variant="ghost" icon="arrow-down-tray" wire:click="example">{{ __('Example file') }}</flux:button>
        <flux:button type="submit" icon="document-magnifying-glass" wire:loading.attr="disabled" wire:target="file,checkFile">{{ __('Preview import') }}</flux:button>
    </form>
    @if ($errors->any())<flux:text class="text-red-700!" role="alert">{{ $errors->first() }}</flux:text>@endif
    <div class="rounded-xl border border-zinc-200 bg-card p-5">
        <div class="flex flex-wrap items-center justify-between gap-2">
            <flux:heading size="lg">{{ __('Classification queue') }}</flux:heading>
            <flux:badge :color="$pending ? 'amber' : 'zinc'">{{ __(':count pending across all companies',['count'=>$pending]) }}</flux:badge>
        </div>
        <div class="my-4 grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
            <flux:select wire:model.live="filter" :label="__('Review')">
                <option value="pending">{{ __('Pending') }}</option><option value="reviewed">{{ __('Reviewed') }}</option><option value="all">{{ __('All records') }}</option>
            </flux:select>
            <flux:select wire:model.live="company" :label="__('Original company')">
                <option value="">{{ __('All companies') }}</option>
                @foreach ($companies as $code)<option value="{{ $code }}">{{ $code }}</option>@endforeach
            </flux:select>
            <flux:select wire:model.live="kind" :label="__('Transaction')">
                <option value="">{{ __('All types') }}</option><option value="expense">{{ __('Expense') }}</option><option value="invoice">{{ __('Invoice') }}</option>
            </flux:select>
            <flux:input type="month" wire:model.live="month" :label="__('Month')" />
        </div>
        <div class="divide-y divide-zinc-200">
            @forelse ($entries as $row)
                @php($original=$row->original)
                <div wire:key="history-{{ $row->id }}" class="flex flex-wrap items-center gap-4 py-4">
                    <div class="min-w-0 flex-1 basis-56 wrap-anywhere">
                        <flux:heading>{{ $row->kind==='expense' ? ($original['vendor'] ?? __('Vendor missing')) : __('Invoice :number',['number'=>$original['number'] ?? '—']) }}</flux:heading>
                        <flux:text size="sm">{{ $row->posted_on }} · {{ $row->source }} · {{ $row->kind==='expense' ? $original['payment_account'] : __('Open balance :amount',['amount'=>Money::format($original['open_cents'],true)]) }}</flux:text>
                        @if ($row->kind==='expense' && !$original['vendor'])
                            <flux:text size="sm">{{ __('Check for a transfer before assigning a cost.') }}</flux:text>
                        @endif
                    </div>
                    <flux:badge>{{ $row->classification ? __($row->options()[$row->classification]) : __('Pending') }}</flux:badge>
                    <span class="w-32 text-right font-semibold tabular-nums">{{ Money::format($row->amount_cents,true) }}</span>
                    <flux:button size="sm" wire:click="editEntry({{ $row->id }})">{{ __('Review') }}</flux:button>
                </div>
            @empty
                <flux:text class="py-6">{{ __('No records match this view.') }}</flux:text>
            @endforelse
        </div>
        {{ $entries->links() }}
    </div>
    <x-confirmation-modal name="import-history" :title="__('Import QuickBooks history?')" :description="($preview['from']??'').' – '.($preview['through']??'')" action="importFile" :confirm-label="__('Import for review')" confirm-variant="primary" :confirm-disabled="empty($preview['new'])" error="history">
        @foreach ($preview['totals']??[] as $code=>$group)
            <div wire:key="batch-{{ $code }}">
                <flux:heading>{{ $code }}</flux:heading>
                @foreach ($group as $kind=>$total)
                    <flux:text>{{ $kind==='expense' ? __('Expenses') : __('Invoices') }} · {{ $total['count'] }} · {{ Money::format($total['cents'],true) }}</flux:text>
                @endforeach
            </div>
        @endforeach
        @if ($preview)
            <flux:text>{{ __(':new new · :skip already imported. No accounting entries will be created.', ['new'=>$preview['new'],'skip'=>$preview['count']-$preview['new']]) }}</flux:text>
        @endif
    </x-confirmation-modal>
    <flux:modal name="code-history" class="w-full max-w-xl">
        @if ($target)
            <form wire:submit="classify" class="flex flex-col gap-4 wrap-anywhere">
                <div class="pe-8">
                    <flux:heading size="lg">{{ $target->source }} · {{ $target->posted_on }} · {{ Money::format($target->amount_cents,true) }}</flux:heading>
                    <flux:text>{{ __('Original :type ID',['type'=>$target->kind]) }} · {{ $target->original['id'] }}</flux:text>
                    <flux:text>{{ $target->kind==='expense' ? ($target->original['vendor']??__('Vendor missing')).' · '.$target->original['payment_account'] : __('Invoice :number',['number'=>$target->original['number']??'—']) }}</flux:text>
                </div>
                @if (count($similar))
                    <div class="rounded-lg bg-amber-50 p-3 text-sm">
                        {{ __('Same amount elsewhere. Verify both sides before marking a transfer.') }}
                        @foreach ($similar as $candidate)
                            <p wire:key="candidate-{{ $candidate->id }}">{{ $candidate->source }} · {{ $candidate->posted_on }} · {{ $candidate->original['id'] }}</p>
                        @endforeach
                    </div>
                @endif
                @if ($target->reviews)
                    <details>
                        <summary>{{ __('Review history') }}</summary>
                        @foreach (array_reverse($target->reviews) as $review)
                            <div class="my-2 border-l-2 ps-3 text-sm">
                                {{ $target->options()[$review['type']]??__('Reopened') }} · {{ $review['account'] }} · {{ $review['at'] }} · {{ __('Reviewer #:id',['id'=>$review['actor']]) }}
                                @if ($review['office']) · {{ $offices[$review['office']]??'#'.$review['office'] }} @endif
                                @if ($review['job']) · {{ __('Job #:number',['number'=>$review['job']]) }} @endif
                                <p>{{ $review['evidence'] }}</p>
                            </div>
                        @endforeach
                    </details>
                @endif
                <flux:error name="history"/>
                <flux:select wire:model.live="type" :label="__('Classification')">
                    <option value="">{{ __('Choose a classification') }}</option>
                    @foreach ($target->options() as $value=>$label)<option value="{{ $value }}">{{ __($label) }}</option>@endforeach
                    @if ($target->classification)<option value="reopen">{{ __('Return to pending') }}</option>@endif
                </flux:select>
                @if (in_array($type,['location','project'],true))
                    <flux:select wire:model="office" :label="__('Location')">
                        <option value="">{{ __('Choose a location') }}</option>
                        @foreach ($offices as $id=>$name)<option value="{{ $id }}">{{ $name }}</option>@endforeach
                    </flux:select>
                @endif
                @if ($type==='project')<flux:input wire:model="job" :label="__('Job number')" />@endif
                @if ($type!=='reopen')
                    <flux:input wire:model="account" :label="__('Account or matching record reference')" maxlength="120" />
                @endif
                <flux:textarea wire:model="evidence" :label="__('Evidence and reason')" rows="3" maxlength="500" />
                <flux:text>{{ __('This saves a Backoffice classification only. Verify the original posting separately.') }}</flux:text>
                <div class="flex flex-wrap justify-end gap-2">
                    <flux:modal.close><flux:button variant="ghost" autofocus>{{ __('Cancel') }}</flux:button></flux:modal.close>
                    <flux:button type="submit" variant="primary">{{ __('Save review') }}</flux:button>
                </div>
            </form>
        @endif
    </flux:modal>
</section>
