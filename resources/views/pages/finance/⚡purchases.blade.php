<?php

use App\Actions\Projects\ManagePurchases;
use App\Actions\Projects\RecordJobCosts;
use App\Actions\QuickBooks\SyncPurchase;
use App\Enums\Permission;
use App\Enums\Role;
use App\Models\Location;
use App\Models\Project;
use App\Models\ProjectCost;
use App\Models\Purchase;
use App\Support\Money;
use App\Support\Projects\JobCosting;
use App\Support\Projects\RoughTimeframe;
use App\Support\QuickBooks\QuickBooksUnavailable;
use Flux\Flux;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;
use Livewire\WithPagination;

return new #[Title('Purchasing')] class extends Component
{
    use WithFileUploads, WithPagination;

    public int $office = 0;

    #[Locked]
    public ?int $jobId = null;

    #[Locked]
    public ?int $target = null;

    #[Locked]
    public string $expected = '';

    #[Locked]
    public string $action = '';

    /** @var array<string,mixed> */
    #[Locked]
    public array $choices = [];

    #[Locked]
    public bool $corporate = false;

    public string $vendor = '';

    public string $amount = '';

    public string $kind = 'materials';

    public string $reason = '';

    public string $method = 'card';

    public string $reference = '';

    public string $funding = '';

    public string $due = '';

    public string $spent = '';

    public string $filter = 'open';

    public string $supplier = '';

    public string $category = '';

    public string $account = '';

    public ?TemporaryUploadedFile $receipt = null;

    public function mount(?Project $project = null): void
    {
        if ($project?->exists) {
            $this->authorize('viewPayouts', $project);
            $this->jobId = $project->id;
            $this->office = $project->location_id;
        } else {
            $this->office = $this->offices->first()->id ?? abort(403);
        }
        $this->location();
    }

    /** @return Collection<int,Location> */
    #[Computed]
    public function offices(): Collection
    {
        $user = Auth::user();

        return $user->authorizedLocations()->filter(fn (Location $l): bool => $user->can('manageLocation', [Purchase::class, $l]) || $user->hasPermissionAt(Permission::FinanceAccess, $l) || ($user->holdsRoleAt(Role::ProductionManager, $l) && $user->hasPermissionAt(Permission::ViewPayouts, $l)))->sortBy('name');
    }

    private function location(): Location
    {
        return $this->offices->firstWhere('id', $this->office) ?? abort(403);
    }

    private function job(): ?Project
    {
        if (! $this->jobId) {
            return null;
        }
        $job = Project::query()->where('location_id', $this->location()->id)->findOrFail($this->jobId);
        $this->authorize('viewPayouts', $job);
        abort_unless($this->mayOversee($job->location) || ($job->production_manager_id === Auth::id() && Auth::user()->can('manageCosts', $job)), 403);

        return $job;
    }

    private function mayOversee(Location $location): bool
    {
        return Auth::user()->can('manageLocation', [Purchase::class, $location]) || Auth::user()->hasPermissionAt(Permission::FinanceAccess, $location);
    }

    private function item(int $id): Purchase
    {
        $p = Purchase::query()->where('location_id', $this->location()->id)->when($this->jobId, fn ($q) => $q->where('project_id', $this->jobId))->findOrFail($id);
        $this->authorize('view', $p);

        return $p;
    }

    public function updatedOffice(): void
    {
        $this->resetPage();
        $this->reset('target', 'action', 'receipt', 'choices');
    }

    public function updatedFilter(): void
    {
        $this->resetPage();
    }

    public function reserve(ManagePurchases $manage): void
    {
        $p = $manage->reserve($this->job() ?? abort(403), Auth::user(), $this->vendor, $this->amount, $this->kind, $this->reason);
        $this->reset('vendor', 'amount', 'reason', 'filter');
        $this->resetPage();
        Flux::toast(text: $p->number().' · '.__($p::LABELS[$p->state]));
    }

    public function open(string $action, ?int $id = null): void
    {
        $this->resetValidation();
        $this->reset('choices', 'supplier', 'account', 'category', 'receipt', 'reference', 'due', 'spent', 'amount', 'vendor', 'kind', 'reason', 'method');
        $p = $id ? $this->item($id) : null;
        $this->target = $id;
        $this->expected = $p->state ?? '';
        $this->corporate = $p->corporate ?? ($action === 'corporate');
        $this->action = $action === 'corporate' ? 'expense' : $action;
        if ($this->action === 'expense') {
            if (! $p) {
                $this->authorize($this->corporate ? 'corporate' : 'manageLocation', [Purchase::class, $this->location()]);
            }
            $this->kind = $p->kind ?? 'office';
            $this->method = $p->method ?? 'card';
            $this->funding = $p->funding_label ?? '';
            $this->reference = $p->reference ?? '';
            $this->due = $p?->due_on?->toDateString() ?? '';
            $this->spent = RoughTimeframe::today($this->location())->toDateString();
            $this->amount = $p ? number_format($p->amount_cents / 100, 2, '.', '') : '';
            Flux::modal('record-expense')->show();

            return;
        }
        if (! $p) {
            abort(404);
        }
        if ($action === 'sync' && $p->state === 'ready') {
            try {
                $this->choices = app(SyncPurchase::class)->choices($p, Auth::user());
            } catch (QuickBooksUnavailable $error) {
                $this->addError('purchase', $error->getMessage());

                return;
            }
        }
        Flux::modal('purchase-decision')->show();
    }

    public function saveExpense(ManagePurchases $manage): void
    {
        $location = $this->location();
        DB::transaction(function () use ($location, $manage): void {
            abort_unless($this->action === 'expense', 403);
            $id = $this->target;
            if ($id) {
                $p = $this->item($id);
                if ($p->state !== $this->expected) {
                    ManagePurchases::refuse('Refresh and check the purchase.');
                }
                if ($p->state === 'reserved') {
                    $cost = app(RecordJobCosts::class)->add($p->project ?? abort(404), $p->kind, $this->amount, $p->vendor, $this->spent, $p->number(), $this->reason, null, Auth::user());
                    if ($p->refresh()->project_cost_id !== $cost->id) {
                        ManagePurchases::refuse('Check the order before recording.');
                    }
                }
            }
            $manage->expense($location, Auth::user(), $this->only('corporate', 'amount', 'vendor', 'kind', 'spent', 'method', 'funding', 'reference', 'due'), $this->receipt, $id);
        });
        $this->reset('receipt', 'amount', 'vendor', 'reason', 'kind', 'target', 'filter');
        $this->resetPage();
        Flux::modal('record-expense')->close();
        Flux::toast(text: __('Expense saved.'));
    }

    public function confirmDecision(ManagePurchases $manage, SyncPurchase $sync): void
    {
        $p = $this->item($this->target ?? abort(404));
        if ($this->action === 'sync') {
            try {
                $sync->handle($p->id, Auth::user(), $this->supplier, $this->category, $this->account, $this->choices['realm'] ?? '');
            } catch (QuickBooksUnavailable $error) {
                $this->addError('purchase', $error->getMessage());

                return;
            }
        } else {
            $manage->decide($p->id, $this->action, Auth::user(), $this->expected);
        }
        $this->reset('target', 'choices', 'action');
        Flux::modal('purchase-decision')->close();
        Flux::toast(text: __('Purchase updated.'));
    }

    /** @return array<string,mixed> */
    public function with(): array
    {
        $office = $this->location();
        $job = $this->job();
        $user = Auth::user();
        $manager = $user->can('manageLocation', [Purchase::class, $office]);
        $finance = $user->hasPermissionAt(Permission::FinanceAccess, $office);
        $items = Purchase::query()->with(['project', 'cost.receipts', 'receipts', 'location'])->where('location_id', $office->id)
            ->when(! $user->can('corporate', [Purchase::class, $office]), fn ($q) => $q->where('corporate', false))
            ->when(! $manager && ! $finance, fn ($q) => $q->whereHas('project', fn ($jobs) => $jobs->where('production_manager_id', $user->id)->whereNull('cancelled_at')))
            ->when($job, fn ($q) => $q->where('project_id', $job?->id))
            ->when($this->filter === 'open', fn ($q) => $q->whereNotIn('state', ['void', 'declined', 'cancelled', 'posted']))
            ->when($this->filter === 'missing', fn ($q) => $q->whereNotNull('spent_on')->whereNotIn('state', ['void', 'posted'])->doesntHave('receipts')->doesntHave('cost.receipts'))
            ->when($this->filter === 'gm', fn ($q) => $q->whereIn('state', ['overrun', 'requested', 'disputed']))
            ->when($this->filter === 'bills', fn ($q) => $q->where('method','bill')->whereNotIn('state',['void', 'cancelled'])->where(fn ($q) => $q->whereNull('balance_cents')->orWhere('balance_cents','>',0)))
            ->latest('id')->paginate(20);
        $selected = $this->target ? $this->item($this->target) : null;

        return compact('office','job','manager','finance','items','selected');
    }
}; ?>
<section class="mx-auto flex w-full max-w-5xl flex-col gap-5">
<header class="flex flex-wrap items-center justify-between gap-4">
<div>
<flux:heading size="xl" level="1">{{ __('Purchasing') }}</flux:heading>
@if($job)
<flux:link :href="route('projects.show',$job)" wire:navigate>{{ $job->title }}</flux:link>
@else
<flux:subheading>{{ __('Orders, receipts and supplier bills') }}</flux:subheading>
@endif
</div>
<div class="flex flex-wrap gap-2">
@if(!$job)
<flux:select wire:model.live="office" :aria-label="__('Location')" class="max-w-60">
@foreach($this->offices as $l)<option value="{{ $l->id }}">{{ $l->name }}</option>@endforeach
</flux:select>
@can('corporate',[Purchase::class,$office])
<flux:button wire:click="open('corporate')" icon="plus">{{ __('Corporate expense') }}</flux:button>
@endcan
@if($manager)<flux:button wire:click="open('expense')" variant="primary" icon="plus">{{ __('Location expense') }}</flux:button>@endif
@else
<flux:button :href="route('purchases')" wire:navigate>{{ __('All purchases') }}</flux:button>
@endif
</div>
</header>
<flux:error name="purchase"/>
@if($job && auth()->user()->can('manageCosts',$job) && ($manager || $job->production_manager_id===auth()->id()))
@php($budget=JobCosting::for($job))
<div class="rounded-xl border border-zinc-200 bg-card p-5">
<div class="flex flex-wrap justify-between gap-2">
<flux:heading>{{ __('Purchase order') }}</flux:heading>
<flux:text>{{ __('Reserved') }} {{ Money::format($budget->reservedCents) }} · <strong>{{ __('Available') }} {{ Money::format($budget->remainingCents()) }}</strong></flux:text>
</div>
@if($budget->state()===JobCosting::OPEN)
<form wire:submit="reserve" class="mt-4 grid gap-3 sm:grid-cols-3">
<flux:input wire:model="vendor" :label="__('Vendor')" required />
<flux:select wire:model="kind" :label="__('Category')">@foreach(ProjectCost::KINDS as $k=>$v)<option value="{{ $k }}">{{ __($v) }}</option>@endforeach</flux:select>
<flux:input wire:model="amount" :label="__('Total including tax')" inputmode="decimal" required/>
<div class="sm:col-span-2"><flux:input wire:model="reason" :label="__('What is this for?')" required/></div>
<flux:button type="submit" variant="primary" class="self-end">{{ __('Check budget and request') }}</flux:button>
</form>
<flux:text class="mt-3">{{ __('Orders within budget reserve funds immediately. Overruns go to the GM before purchase.') }}</flux:text>
@endif
</div>
@endif
<div class="flex flex-wrap items-center justify-between gap-3">
<flux:heading size="lg">{{ $office->name }} · {{ $items->total() }}</flux:heading>
<flux:select wire:model.live="filter" :aria-label="__('Show purchases')" class="max-w-56"><option value="open">{{ __('Needs attention') }}</option><option value="missing">{{ __('Missing receipts') }}</option><option value="gm">{{ __('GM decisions') }}</option><option value="bills">{{ __('Outstanding bills') }}</option><option value="all">{{ __('All activity') }}</option></flux:select>
</div>
<div class="divide-y divide-zinc-200 rounded-xl border border-zinc-200 bg-card px-5">
@forelse($items as $p)
@can('view',$p)
<article class="flex flex-wrap items-start justify-between gap-3 py-5" wire:key="purchase-{{ $p->id }}">
<div class="flex min-w-0 flex-col gap-1 break-words">
<div class="flex flex-wrap items-center gap-2"><strong class="text-ink">{{ $p->vendor }}</strong>
<flux:badge size="sm" :color="match($p->state){'requested','overrun','disputed','posting'=>'amber','posted','reserved'=>'green',default=>'zinc'}">{{ __(Purchase::LABELS[$p->state]) }}</flux:badge></div>
<flux:text>{{ $p->number() }} · {{ __(($p->project_id?ProjectCost::KINDS:Purchase::OVERHEAD)[$p->kind]) }} · @if($p->project)<flux:link :href="route('projects.show',$p->project)" wire:navigate>{{ $p->project->title }}</flux:link>@else{{ __($p->corporate ? 'Corporate overhead' : 'Location overhead') }}@endif</flux:text>
@if($p->reason)<flux:text>{{ $p->reason }}</flux:text>@endif
@if($p->over_cents)<flux:text class="text-amber-700">{{ __('Over budget by') }} {{ Money::format($p->over_cents) }}</flux:text>@endif
@if($p->cap_cents && $p->amount_cents!==$p->cap_cents)<flux:text>{{ __('Original request') }} {{ Money::format($p->cap_cents) }}</flux:text>@endif
@if($p->spent_on)
<flux:text>{{ $p->spent_on->format('M j, Y') }} · {{ $p->method?__(Purchase::METHODS[$p->method]):__('Payment details needed') }} {{ $p->funding_label }} · {{ $p->reference }}</flux:text>
@if($p->due_on)<flux:text>{{ __('Due') }} {{ $p->due_on->format('M j, Y') }} · {{ __('Outstanding') }} {{ Money::format($p->balance_cents??$p->amount_cents) }}</flux:text>@endif
@forelse(($p->cost??$p)->receipts as $file)
<a href="{{ route('attachments.open',$file) }}" class="text-sm underline" target="_blank" rel="noopener">{{ $file->original_name }}</a>
@empty
<flux:text class="text-amber-700">{{ __('Missing receipt') }}</flux:text>
@endforelse
@endif
</div>
<div class="flex flex-col gap-2 sm:items-end">
<strong class="text-lg tabular-nums">{{ Money::format($p->amount_cents) }}</strong>
<div class="flex flex-wrap gap-2">
@if(in_array($p->state,['requested','overrun','disputed']) && auth()->user()->can('approve',$p))
<flux:button size="sm" wire:click="open('approve',{{ $p->id }})">{{ __('Approve') }}</flux:button>
@if($p->state!=='disputed')<flux:button size="sm" wire:click="open('decline',{{ $p->id }})">{{ __('Decline') }}</flux:button>@endif
@endif
@if(in_array($p->state,['requested','reserved']) && auth()->user()->can('manageCosts',$p->project))
<flux:button size="sm" wire:click="open('cancel',{{ $p->id }})">{{ __('Cancel order') }}</flux:button>
@if($p->state==='reserved')<flux:button size="sm" variant="primary" wire:click="open('expense',{{ $p->id }})">{{ __('Record expense') }}</flux:button>@endif
@endif
@if(in_array($p->state,['review','overrun','disputed']))
<flux:button size="sm" wire:click="open('expense',{{ $p->id }})">{{ __('Details and receipt') }}</flux:button>
@endif
@if(($manager || $p->corporate) && !$p->project_id && $p->state==='review')
<flux:button size="sm" wire:click="open('void',{{ $p->id }})">{{ __('Void expense') }}</flux:button>
@endif
@if($finance && $p->state==='review')
<flux:button size="sm" wire:click="open('review',{{ $p->id }})">{{ __('Approve for posting') }}</flux:button>
@endif
@if($finance && in_array($p->state,['ready','posting','posted']))
<flux:button size="sm" wire:click="open('sync',{{ $p->id }})">{{ $p->state==='ready'?__('Post to sandbox'):__('Check QuickBooks') }}</flux:button>
@endif
</div></div>
</article>
@endcan
@empty
<div class="py-10 text-center"><flux:heading>{{ __('No purchases in this view') }}</flux:heading><flux:text>{{ __('Request a purchase from Job costing on a project.') }}</flux:text></div>
@endforelse
</div>
{{ $items->links() }}
<flux:modal name="record-expense" class="w-full max-w-lg">
<form wire:submit="saveExpense" class="flex flex-col gap-4">
<flux:heading size="lg">{{ $selected?->vendor??__($corporate ? 'Corporate expense' : 'Location expense') }}</flux:heading>
@foreach($errors->all() as $error)<flux:text class="text-red-700">{{ $error }}</flux:text>@endforeach
@if($corporate)<flux:text>{{ __('Shared across locations by monthly revenue. The selected office handles the receipt. The expense stays untagged in the shared books.') }}</flux:text>@endif
@if(!$selected)
<flux:input wire:model="vendor" :label="__('Vendor')" required/>
<flux:select wire:model="kind" :label="__('Category')">@foreach(Purchase::OVERHEAD as $k=>$v)<option value="{{ $k }}">{{ __($v) }}</option>@endforeach</flux:select>
@endif
@if(!$selected||$selected->state==='reserved')
<flux:input wire:model="amount" :label="__('Actual amount')" required/>
<flux:input wire:model="spent" type="date" :label="__('Purchase date')" required/>
@if($selected)<flux:input wire:model="reason" :label="__('Reason if recorded late')"/>@endif
@endif
<flux:select wire:model.live="method" :label="__('Payment')" :description="__('For a virtual card, choose debit or credit according to the account it draws from.')">@foreach(Purchase::METHODS as $k=>$v)<option value="{{ $k }}">{{ __($v) }}</option>@endforeach</flux:select>
<flux:input wire:model="funding" :label="__('Card, subaccount or supplier nickname')" :description="__('Use a label such as Relay Materials or Four Corners Operations. No account numbers.')" maxlength="64" />
<flux:input wire:model="reference" :label="__('Invoice or transaction reference')" :description="__('Use the unique receipt number. Never enter a card or bank account number.')" required/>
@if($method==='bill')<flux:input wire:model="due" :label="__('Due date')" type="date" required/>@endif
<flux:input type="file" wire:model="receipt" :label="__('Receipt or invoice')" />
<div class="flex justify-end gap-2"><flux:modal.close><flux:button type="button" variant="ghost" autofocus>{{ __('Cancel') }}</flux:button></flux:modal.close><flux:button type="submit" variant="primary" wire:loading.attr="disabled">{{ __('Save expense') }}</flux:button></div>
</form>
</flux:modal>
<x-confirmation-modal name="purchase-decision" :title="__('Confirm purchase action')" :description="($selected?->vendor??'').' · '.Money::format($selected?->amount_cents??0)" action="confirmDecision" :confirm-label="__($action==='sync'?'Sync with QuickBooks':ucfirst($action).' purchase')" error="purchase">
@if($selected?->project && $action==='approve')
    @php($current=JobCosting::for($selected->project))
    <flux:text>{{ $selected->project->title }} · {{ $selected->number() }}</flux:text>
    <flux:text>{{ __('Over budget after purchase') }} {{ Money::format(max(0,($selected->state==='requested'?$selected->amount_cents:0)-$current->remainingCents())) }}</flux:text>
    <flux:text>{{ __('Approval applies to this purchase only.') }}</flux:text>
@endif
@if($selected?->funding_label)<flux:text>{{ $selected->funding_label }}</flux:text>@endif
@if($choices)
<flux:select wire:model="supplier" :label="__('QuickBooks vendor')" required><option value="">{{ __('Choose vendor') }}</option>@foreach($choices['vendors'] as $key=>$name)<option value="{{ $key }}">{{ $name }}</option>@endforeach</flux:select>
<flux:select wire:model="category" :label="__('Expense account')" required><option value="">{{ __('Choose account') }}</option>@foreach($choices['expenses'] as $key=>$name)<option value="{{ $key }}">{{ $name }}</option>@endforeach</flux:select>
@if($selected?->method!=='bill')<flux:select wire:model="account" :label="__('Payment account')" required><option value="">{{ __('Choose account') }}</option>@foreach($choices['accounts'] as $key=>$name)<option value="{{ $key }}">{{ $name }}</option>@endforeach</flux:select>@endif
@endif
</x-confirmation-modal>
</section>
