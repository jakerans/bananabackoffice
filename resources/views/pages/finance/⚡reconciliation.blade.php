<?php

use App\Enums\Permission;
use App\Models\Location;
use App\Models\ReconciliationSource;
use App\Models\User;
use App\Support\Money;
use App\Support\Reports\Reconciliation;
use App\Support\Reports\StatementCsv;
use App\Support\Reports\StatementMatches;
use Carbon\CarbonImmutable;
use Flux\Flux;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;
use Symfony\Component\HttpFoundation\StreamedResponse;

return new #[Title('Reconciliation')] class extends Component {
    use WithFileUploads;

    public string $month = '';
    public int $source = 0;
    public string $kind = 'bank';
    public string $name = '';
    public string $opening = '';
    public string $closing = '';
    public string $reason = '';
    public ?TemporaryUploadedFile $file = null;
    public string $filter = 'attention';

    #[Locked]
    public int $limit = 30;

    /** @var array{}|array{source:int,month:string,digest:string,prior:int,reviews:int,count:int,in:int,out:int,opening:int,closing:int} */
    #[Locked]
    public array $preview = [];

    #[Locked]
    public int $entry = 0;

    #[Locked]
    public int $revision = 0;

    public string $status = 'open';
    public int $owner = 0;
    public string $due = '';
    public string $office = '';
    public string $match = '';
    public string $note = '';

    private function reviewer(): User
    {
        $actor = Auth::user();
        abort_unless($actor instanceof User, 403);
        Reconciliation::authorize($actor);

        return $actor;
    }

    public function mount(): void
    {
        $this->reviewer();
        $this->month = CarbonImmutable::now((string) config('app.display_timezone'))->subMonthNoOverflow()->format('Y-m');
    }

    public function updatedMonth(): void
    {
        $this->reset('source');
        $this->updatedSource();
    }

    public function updatedSource(): void
    {
        $this->resetValidation();
        $this->reset('entry','preview','opening','closing','file','reason','limit','filter');
    }

    public function more(): void
    {
        $this->reviewer();
        $this->limit += 30;
    }

    public function register(Reconciliation $ledger): void
    {
        $this->source = $ledger->register($this->reviewer(), $this->month, $this->kind, $this->name)->id;
        $this->reset('name');
        $this->updatedSource();
        Flux::modal('new-source')->close();
    }

    public function template(): StreamedResponse
    {
        $this->reviewer();

        return response()->streamDownload(function (): void {
            echo implode(',', StatementCsv::HEADER)."\r\n";
        }, 'statement-template.csv', ['Content-Type'=>'text/csv']);
    }

    public function inspect(Reconciliation $ledger): void
    {
        $this->resetValidation();
        $this->reset('preview','reason');
        $this->validate(['file'=>'required|file|max:2048']);
        $this->preview = $ledger->preview($this->reviewer(), $this->source, $this->month, $this->file ?? abort(422), $this->opening, $this->closing);
        Flux::modal('import-statement')->show();
    }

    public function importStatement(Reconciliation $ledger): void
    {
        $actor = $this->reviewer();
        abort_unless($this->file && $this->preview && $this->preview['source'] === $this->source && $this->preview['month'] === $this->month, 403);
        $ledger->save($actor, $this->preview, $this->file, $this->opening, $this->closing, $this->reason);
        $this->updatedSource();
        Flux::modal('import-statement')->close();
        Flux::toast(text: __('Statement imported for review.'));
    }

    public function edit(int $id): void
    {
        $this->reviewer();
        $this->resetValidation();
        if (! $this->source) {
            $this->source = (int) DB::table('reconciliation_entries as e')->join('reconciliation_statements as s','s.id','=','e.statement_id')
                ->where('e.id',$id)->where('s.month',$this->month)->where('s.current_version',true)->value('s.source_id');
        }
        $statement = Reconciliation::current($this->source, Reconciliation::month($this->month)) ?? abort(404);
        $row = DB::table('reconciliation_entries')->where('statement_id',$statement->id)->where('id',$id)->first() ?? abort(404);
        $this->entry = $row->id;
        $this->revision = $row->revision;
        $this->owner = $row->owner_id;
        $this->office = $row->corporate ? 'corporate' : (string)$row->location_id;
        $this->due = $row->due_on;
        $this->note = '';
        $this->status = $row->status;
        $this->match = $row->match_key ?? '';
        Flux::modal('review-entry')->show();
    }

    public function saveReview(Reconciliation $ledger): void
    {
        $ledger->review($this->reviewer(), $this->source, $this->month, $this->entry, $this->revision, [
            'status'=>$this->status, 'owner'=>$this->owner, 'office'=>$this->office,
            'due'=>$this->due,'match'=>$this->match,'note'=>$this->note,
        ]);
        $this->reset('entry','note');
        Flux::modal('review-entry')->close();
        Flux::toast(text: __('Review saved.'));
    }

    /** @return array<string,mixed> */
    public function with(): array
    {
        $this->reviewer();
        $valid = preg_match('/^(?:20\d\d)-(0[1-9]|1[0-2])$/D', $this->month) && $this->month < \App\Support\Compensation\PayPeriods::now();
        $sources = ReconciliationSource::query()->where('first_month','<=',$valid ? $this->month : '')->orderBy('name')->get()->keyBy('id');
        $selected = $sources->get($this->source);
        $statements = DB::table('reconciliation_statements')->where('month',$this->month)->where('current_version',true)->whereIn('source_id',$sources->keys())->get()->keyBy('source_id');
        $prior = $valid ? DB::table('reconciliation_statements')->where('month',CarbonImmutable::parse($this->month.'-01')->subMonth()->format('Y-m'))->where('current_version',true)->pluck('closing','source_id') : collect();
        $locations = Location::query()->active()->orderBy('name')->pluck('name','id');
        $owners = User::query()->where('is_active',true)->with('accessGrants')->orderBy('name')->get()
            ->filter(fn (User $user):bool => $user->hasPermissionAcrossAllLocations(Permission::FinanceAccess) && ! $user->invitationIsPending())->pluck('name','id');
        $rows = DB::table('reconciliation_entries as e')->join('reconciliation_statements as s','s.id','=','e.statement_id')
            ->whereIn('s.id',$statements->pluck('id'))->orderBy('e.posted_on')->orderBy('e.id')
            ->get(['e.id','e.amount_cents','e.posted_on','e.match_key','e.status','e.owner_id','e.due_on','e.corporate','e.location_id','s.source_id']);
        $sets = $totals = [];
        foreach ($rows as $row) {
            $kind = $sources[$row->source_id]->kind;
            $row->flag = $row->status;
            if ($row->match_key) {
                $sets[$kind] ??= new StatementMatches($this->month,$kind);
                $record = $sets[$kind]->records[$row->match_key] ?? null;
                if (! $record || $record['pending'] || $record['amount'] !== $row->amount_cents || $record['office'] !== $row->location_id || abs(strtotime($record['day'])-strtotime($row->posted_on))>604800) {
                    $row->flag='changed';
                }
            }
            if ($row->status==='transit' && $row->due_on < CarbonImmutable::now((string)config('app.display_timezone'))->toDateString()) {
                $row->flag='overdue';
            }
            $row->attention = ! in_array($row->flag,['matched','documented'],true);
            $row->unit = $row->corporate ? __('Corporate') : ($locations[$row->location_id] ?? __('Unassigned'));
            $row->source = $sources[$row->source_id]->name;
            $unit = $row->unit;
            $totals[$row->source_id][$unit] ??= ['in'=>0,'out'=>0,'net'=>0];
            $totals[$row->source_id][$unit]['net'] += $row->amount_cents;
            $totals[$row->source_id][$unit][$row->amount_cents > 0 ? 'in' : 'out'] += abs($row->amount_cents);
        }
        $scope = $selected ? $rows->where('source_id',$selected->id) : $rows;
        $visible = $scope->filter(fn ($row):bool => match($this->filter) {
            'all'=>true,'attention'=>$row->attention,default=>$row->flag===$this->filter,
        })->values();
        $target = $scope->firstWhere('id',$this->entry);
        $page = $visible->take($this->limit);
        $details = DB::table('reconciliation_entries')->whereIn('id',$page->pluck('id')->push($this->entry))->get(['id','details','evidence'])->keyBy('id');
        $options = $unlinked = [];
        if ($selected && $statements->has($selected->id)) {
            $matches = $sets[$selected->kind] ?? new StatementMatches($this->month,$selected->kind);
            $unlinked = $matches->outstanding($this->month);
            if ($target) {
                $options = $matches->options($target->amount_cents,$target->posted_on,$target->id);
            }
        }

        return compact('valid','sources','selected','statements','prior','locations','owners','rows','scope','visible','target','page','details','options','unlinked','totals');
    }
}; ?>
<section class="mx-auto flex w-full max-w-6xl flex-col gap-6" data-test="reconciliation">
    <header class="flex flex-wrap items-center justify-between gap-3">
        <div>
            <flux:heading size="xl" level="1">{{ __('Reconciliation') }}</flux:heading>
            <flux:subheading>{{ __('Compare a completed month across both offices. Reviews stay in Backoffice. No payments, expenses or book entries change.') }}</flux:subheading>
        </div>
        <flux:button :href="route('finance.reports')" wire:navigate>{{ __('Finance reports') }}</flux:button>
    </header>
    <div class="flex flex-wrap items-end gap-3">
        <flux:input type="month" wire:model.live="month" :label="__('Statement month')" class="max-w-52" />
        <flux:select wire:model.live="source" :label="__('Source')" class="max-w-72">
            <option value="0">{{ __('All sources') }}</option>
            @foreach($sources as $item)
                <option value="{{ $item->id }}">{{ $item->name }}</option>
            @endforeach
        </flux:select>
        @if($valid)
            <flux:modal.trigger name="new-source"><flux:button icon="plus">{{ __('Add source') }}</flux:button></flux:modal.trigger>
            <flux:button wire:click="template" icon="arrow-down-tray">{{ __('CSV template') }}</flux:button>
        @endif
    </div>
    @if(!$valid)
        <flux:callout color="amber">{{ __('Choose a completed month.') }}</flux:callout>
    @else
        <div class="grid grid-cols-2 gap-3 md:grid-cols-4">
            @foreach (['Statements received'=>$statements->count().' / '.$sources->count(), 'Needs review'=>$rows->whereIn('flag',['open','changed','overdue'])->count(), 'In transit'=>$rows->where('status','transit')->count(), 'Matched'=>$rows->where('flag','matched')->count()] as $label=>$count)
                <div wire:key="stat-{{ $loop->index }}" class="rounded-xl border border-zinc-200 bg-card p-4">
                    <flux:text>{{ __($label) }}</flux:text>
                    <p class="mt-1 text-2xl font-semibold tabular-nums text-ink">{{ $count }}</p>
                </div>
            @endforeach
        </div>
        <div class="rounded-xl border border-zinc-200 bg-card p-4">
            <flux:heading size="lg">{{ __('Company statements') }}</flux:heading>
            <flux:text>{{ __('Register each expected account once. Sources repeat from their first month. Each statement is separate because the same activity can appear in several feeds.') }}</flux:text>
            @forelse ($sources as $item)
                @php($batch = $statements->get($item->id))
                <div wire:key="source-{{ $item->id }}" class="mt-3 flex flex-wrap items-center justify-between gap-3 border-t border-zinc-200 pt-3">
                    <div>
                        <strong class="text-sm text-ink">{{ $item->name }}</strong> · {{ __(ReconciliationSource::KINDS[$item->kind]) }}
                        @if ($batch)
                            <flux:text class="tabular-nums">{{ Money::format($batch->opening) }} → {{ Money::format($batch->closing) }} · {{ __('Net activity') }} {{ Money::format($batch->closing - $batch->opening) }} · {{ __('Imported') }} {{ $batch->imported_at }} UTC</flux:text>
                            @if (in_array($item->kind,['bank','card']) && $prior->has($item->id) && $prior[$item->id] !== $batch->opening)
                                <flux:badge color="red">{{ __('Opening differs from prior closing balance') }}</flux:badge>
                            @endif
                            <div class="mt-1 flex flex-wrap gap-3 text-sm text-zinc-600">
                                @foreach ($totals[$item->id] ?? [] as $unit=>$activity)
                                    <span>{{ $unit }} {{ Money::format($activity['net']) }} · {{ __('In') }} {{ Money::format($activity['in']) }} · {{ __('Out') }} {{ Money::format($activity['out']) }}</span>
                                @endforeach
                            </div>
                        @else
                            <flux:badge color="amber">{{ __('Missing statement') }}</flux:badge>
                        @endif
                    </div>
                    <flux:button size="sm" wire:click="$set('source',{{ $item->id }})">{{ $batch ? __('Review source') : __('Import CSV') }}</flux:button>
                </div>
            @empty
                <flux:callout class="mt-4" icon="document-plus">{{ __('Start with Add source. Use a nickname such as Relay Operating. Register every account, processor and supplier you expect for the month.') }}</flux:callout>
            @endforelse
        </div>

        @if ($selected)
            <details wire:key="import-{{ $selected->id }}-{{ $month }}" class="rounded-xl border border-zinc-200 bg-card p-4" @if(!$statements->has($selected->id)) open @endif>
                <summary class="cursor-pointer font-medium text-ink">{{ $statements->has($selected->id) ? __('Replace statement') : __('Import statement') }} · {{ $selected->name }}</summary>
                <form wire:submit="inspect" class="mt-4 flex flex-col gap-3">
                    <flux:text>{{ __('Use one complete UTF-8 CSV per month with date (YYYY-MM-DD), id (stable and unique), description, amount (positive in, negative out) and reference (optional match value). Include all five headers. Use a header alone for no activity. Maximum 2 MB and 5,000 entries.') }}</flux:text>
                    <flux:text>{{ __('Use a negative balance for debt. For activity reports enter zero to start and the independent signed net total to end. Keep card numbers, login details and personal payroll information out of the file.') }}</flux:text>
                    <div class="grid items-end gap-3 md:grid-cols-3">
                        <flux:input type="file" wire:model="file" accept=".csv" :label="__('Statement CSV')" />
                        <flux:input wire:model="opening" :label="__('Opening balance')" required />
                        <flux:input wire:model="closing" :label="__('Closing balance')" required />
                    </div>
                    <flux:error name="statement" />
                    <div><flux:button type="submit" variant="primary" wire:loading.attr="disabled">{{ __('Preview import') }}</flux:button></div>
                </form>
            </details>
        @endif

        <div class="flex flex-col gap-3">
            <div class="flex flex-wrap items-center justify-between gap-3">
                <flux:heading size="lg">{{ $selected?->name ?? __('All sources') }} · {{ $visible->count() }}</flux:heading>
                <flux:select wire:model.live="filter" class="max-w-56" :aria-label="__('Show activity')">
                    @foreach(['attention'=>'Needs attention','all'=>'All activity','changed'=>'Changed matches','overdue'=>'Overdue transit'] + Reconciliation::STATES as $value=>$label)
                        <option value="{{ $value }}">{{ __($label) }}</option>
                    @endforeach
                </flux:select>
            </div>
            <flux:text>{{ __('An exact reference, date and signed amount can match automatically. Review other entries individually. Verified transit stays visible until cleared. This pilot cannot finalize the P&L.') }}</flux:text>
            <div class="divide-y divide-zinc-200 rounded-xl border border-zinc-200 bg-card px-4">
                @forelse ($page as $row)
                    @php($transaction = Crypt::decrypt($details[$row->id]->details))
                    <div wire:key="entry-{{ $row->id }}-{{ $row->flag }}" class="flex flex-wrap items-center justify-between gap-3 py-4">
                        <div class="min-w-0 flex-1 wrap-anywhere">
                            <flux:text>{{ $row->posted_on }} · {{ $row->source }} · {{ $row->unit }}</flux:text>
                            <strong class="text-sm text-ink">{{ $transaction['description'] }}</strong>
                            <flux:text>{{ $transaction['id'] }} · {{ $transaction['reference'] }} {{ $row->match_key }}</flux:text>
                            @if($row->attention)
                                <flux:text>{{ $owners[$row->owner_id] ?? __('Reassign owner') }} · {{ __('Due') }} {{ $row->due_on }}</flux:text>
                            @endif
                        </div>
                        <div class="flex flex-wrap items-center gap-3">
                            <flux:badge :color="$row->attention ? 'amber' : 'green'">{{ __(Reconciliation::STATES[$row->flag] ?? ($row->flag==='changed' ? 'Match changed' : 'Transit overdue')) }}</flux:badge>
                            <strong class="tabular-nums text-ink">{{ Money::format($row->amount_cents,true) }}</strong>
                            <flux:button size="sm" wire:click="edit({{ $row->id }})">{{ __('Review') }}</flux:button>
                        </div>
                    </div>
                @empty
                    <flux:text class="py-4">{{ __('No entries in this view.') }}</flux:text>
                @endforelse
            </div>
            @if ($visible->count()>$limit)<div><flux:button wire:click="more">{{ __('Show more') }}</flux:button></div>@endif
            @if($selected && $statements->has($selected->id) && $selected->kind!=='payroll')
                <details class="rounded-xl border border-zinc-200 bg-card p-4">
                    <summary class="cursor-pointer font-medium">{{ __('Backoffice items without a match for this source type') }} · {{ count($unlinked) }}</summary>
                    <flux:text>{{ __('These are possible gaps across accounts of the same type. Check grouped deposits, timing and other payment methods before investigating.') }}</flux:text>
                    @foreach(array_slice($unlinked,0,$limit) as $record)
                        <flux:text class="mt-2">{{ $record['label'] }} · {{ $locations[$record['office']] ?? __('Corporate') }}</flux:text>
                    @endforeach
                    @if(count($unlinked)>$limit)<flux:button wire:click="more">{{ __('Show more') }}</flux:button>@endif
                </details>
            @endif
        </div>
    @endif
    <flux:modal name="new-source" class="w-full max-w-lg">
        <form wire:submit="register" class="flex flex-col gap-4">
            <flux:heading size="lg">{{ __('Add statement source') }}</flux:heading>
            <flux:text>{{ __('Expected every month starting') }} {{ $month }}. {{ __('Use a nickname without account numbers.') }}</flux:text>
            <flux:input wire:model="name" :label="__('Account nickname')" required />
            <flux:select wire:model="kind" :label="__('Source type')">
                @foreach(ReconciliationSource::KINDS as $value=>$label)<option value="{{ $value }}">{{ __($label) }}</option>@endforeach
            </flux:select>
            <flux:error name="statement"/>
            <div class="flex justify-end gap-2">
                <flux:modal.close><flux:button type="button" variant="ghost" autofocus>{{ __('Cancel') }}</flux:button></flux:modal.close>
                <flux:button type="submit" variant="primary">{{ __('Add source') }}</flux:button>
            </div>
        </form>
    </flux:modal>

    <x-confirmation-modal name="import-statement" :title="__('Confirm statement')" :description="($selected?->name ?? '').' · '.$month" action="importStatement" :confirm-label="__('Import statement')" confirm-variant="primary" error="statement">
        @if($preview)
            <flux:text>{{ $preview['count'] }} {{ __('entries') }} · {{ __('In') }} {{ Money::format($preview['in']) }} · {{ __('Out') }} {{ Money::format($preview['out']) }}</flux:text>
            <flux:text>{{ __('Opening') }} {{ Money::format($preview['opening']) }} · {{ __('Closing') }} {{ Money::format($preview['closing']) }}</flux:text>
            @if($preview['prior'])
                <flux:callout color="amber">{{ __('This replaces the active statement. Earlier reviews are archived. Review changed activity again.') }}</flux:callout>
                <flux:input wire:model="reason" :label="__('Reason for replacement')" required />
            @endif
        @endif
    </x-confirmation-modal>

    <flux:modal name="review-entry" class="w-full max-w-xl">
        @if ($target)
            @php($transaction = Crypt::decrypt($details[$target->id]->details))
            <form wire:submit="saveReview" class="flex flex-col gap-4">
                <flux:heading size="lg">{{ __('Review transaction') }} · {{ Money::format($target->amount_cents,true) }}</flux:heading>
                <flux:text class="wrap-anywhere">{{ $target->posted_on }} · {{ $transaction['description'] }} · {{ $transaction['id'] }} · {{ $transaction['reference'] }}</flux:text>
                <flux:error name="statement"/>
                <flux:select wire:model.live="status" :label="__('Review status')">
                    @foreach(Reconciliation::STATES as $value=>$label)<option value="{{ $value }}">{{ __($label) }}</option>@endforeach
                </flux:select>
                @if($status==='matched')
                    <flux:select wire:model="match" :label="__('Same amount within seven days')" required>
                        <option value="">{{ __('Choose a transaction') }}</option>
                        @foreach($options as $key=>$candidate)
                            <option value="{{ $key }}" @disabled($candidate['pending'])>{{ $candidate['label'] }} · {{ $locations[$candidate['office']] ?? __('Corporate') }}</option>
                        @endforeach
                    </flux:select>
                @else
                    <flux:select wire:model="office" :label="__('Attribution')">
                        <option value="">{{ __('Unassigned') }}</option>
                        <option value="corporate">{{ __('Corporate') }}</option>
                        @foreach($locations as $id=>$label)<option value="{{ $id }}">{{ $label }}</option>@endforeach
                    </flux:select>
                @endif
                <flux:select wire:model="owner" :label="__('Finance owner')">
                    @foreach($owners as $id=>$label)<option value="{{ $id }}">{{ $label }}</option>@endforeach
                </flux:select>
                <flux:input type="date" wire:model="due" :label="$status==='transit' ? __('Expected clearing date') : __('Follow-up date')" required />
                <flux:textarea wire:model="note" rows="3" :label="__('Evidence or next action')" required />
                <flux:text>{{ __('Keep unexplained charges open. Document verified transfers, grouped activity or external records with supporting references. Never enter bank credentials.') }}</flux:text>
                @if($details[$target->id]->evidence)
                    <details><summary>{{ __('Review history') }}</summary>
                        @foreach(Crypt::decrypt($details[$target->id]->evidence) as $event)
                            <flux:text class="wrap-anywhere">{{ $event['at'] }} UTC · {{ $owners[$event['actor']] ?? __('Former reviewer') }} · {{ $event['status'] }} · {{ $event['note'] }}</flux:text>
                        @endforeach
                    </details>
                @endif
                <div class="flex justify-end gap-2">
                    <flux:modal.close><flux:button type="button" variant="ghost" autofocus>{{ __('Cancel') }}</flux:button></flux:modal.close>
                    <flux:button type="submit" variant="primary">{{ __('Save review') }}</flux:button>
                </div>
            </form>
        @endif
    </flux:modal>
</section>
