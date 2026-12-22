<?php

use App\Actions\Estimates\EmailEstimate;
use App\Actions\Estimates\ManageEstimateDraft;
use App\Actions\Estimates\StartEstimate;
use App\Enums\EstimateType;
use App\Enums\LeadStatus;
use App\Enums\Permission;
use App\Enums\ProposalResult;
use App\Models\Estimate;
use App\Models\Lead;
use App\Models\Location;
use App\Models\PriceBook;
use App\Support\Access\CurrentLocation;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Flux\Flux;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

return new #[Title('Estimates')] class extends Component {
    use WithPagination;

    private const int PER_PAGE = 25;

    private const array FILTERS = ['status', 'type', 'fromDate', 'toDate', 'estimator', 'minimum', 'maximum'];

    private const array SORTS = ['id', 'created_at', 'estimate_type', 'contact', 'location', 'created_by_name', 'value'];

    /** @var array<int, string> */
    private array $deliveryVersions = [];

    public const array TABS = [
        'all' => 'All', 'mine' => 'Mine', 'draft' => 'Draft', 'sent' => 'Sent',
        'pending' => 'Pending', 'viewed' => 'Viewed', 'accepted' => 'Accepted', 'declined' => 'Declined',
    ];

    public const array COLUMNS = [
        'id' => '#', 'status' => 'Status', 'created_at' => 'Date Created',
        'accepted_at' => 'Date Accepted', 'estimate_type' => 'Type', 'contact' => 'Contact',
        'phone' => 'Phone Number', 'location' => 'Location',
        'created_by_name' => 'Estimator', 'value' => 'Value',
    ];

    #[Url]
    public string $status = 'all';

    #[Url]
    public string $type = '';

    #[Url]
    public string $sort = 'created_at';

    #[Url]
    public string $direction = 'desc';

    #[Url]
    public string $fromDate = '';

    #[Url]
    public string $toDate = '';

    #[Url]
    public string $estimator = '';

    #[Url]
    public string $minimum = '';

    #[Url]
    public string $maximum = '';

    public string $search = '';

    /** @var array<string, string> */
    public array $filters = [];

    public string $estimateType = '';

    public string $leadSearch = '';

    #[Locked]
    public bool $choosingLead = false;

    #[Locked]
    public ?string $starter = null;

    /** @var array{action: string, estimate: int, option: int, version: string}|null */
    #[Locked]
    public ?array $draftReview = null;

    public function mount(): void
    {
        $this->authorize(Permission::SalesAccess);
        $this->search = session($this->searchKey(), '');
        $this->syncFilters();
    }

    private function searchKey(): string
    {
        return 'estimates.search.'.Auth::id().'.'.($this->location->id ?? 'all');
    }

    public function updating(string $property, mixed $value): void
    {
        if (in_array($property, [...self::FILTERS, 'search', 'leadSearch', 'estimateType', 'sort', 'direction'], true)) {
            abort_unless(is_string($value), 422);
        }
    }

    public function updated(string $property): void
    {
        if (in_array($property, [...self::FILTERS, 'sort', 'direction'], true)) {
            $this->syncFilters();
            $this->resetPage();
        }
        if ($property === 'search') {
            $this->resetPage();
            $this->search = mb_substr($this->search, 0, 160);
            session()->put($this->searchKey(), $this->search);
        }
        if ($property === 'leadSearch') {
            $this->leadSearch = mb_substr($this->leadSearch, 0, 160);
            $this->resetPage('leadsPage');
        }
        if ($property === 'estimateType') {
            $this->reset('choosingLead', 'starter', 'leadSearch');
            $this->resetValidation();
        }
    }

    #[Computed]
    public function location(): ?Location
    {
        return app(CurrentLocation::class)->context(Auth::user())?->location;
    }

    /** @return Builder<Lead> */
    private function leads(): Builder
    {
        $user = Auth::user();
        $context = app(CurrentLocation::class)->context($user);
        abort_unless($context && $user->hasPermissionIn(Permission::SalesAccess, $context), 403);
        $locations = $context->isAllLocations ? $user->locationsWhere(Permission::SalesAccess)->modelKeys() : [$context->location->id];

        return Lead::query()->visibleTo($user)->whereIn('location_id', $locations);
    }

    /** @param Builder<Lead> $leads */
    private function matchLead(Builder $leads, string $search): void
    {
        $like = '%'.addcslashes(mb_strtolower($search), '%_\\').'%';
        $leads->where(function (Builder $query) use ($like): void {
            $query->whereRaw('lower(inquiry_name) like ?', [$like])
                ->orWhereRaw('lower(inquiry_business_name) like ?', [$like])
                ->orWhereHas('property', fn (Builder $query) => $query->whereRaw('lower(address) like ?', [$like]));
        });
    }

    /** @return array<int, string> */
    #[Computed]
    public function estimators(): array
    {
        return Estimate::query()->whereNull('archived_at')->whereNotNull('created_by')
            ->whereIn('lead_id', $this->leads()->whereColumn('leads.location_id', 'estimates.location_id')->select('id'))
            ->orderBy('created_by_name')->distinct()->pluck('created_by_name', 'created_by')->all();
    }

    public function clearFilters(): void
    {
        $this->reset(...self::FILTERS);
        $this->syncFilters();
        $this->resetValidation();
        $this->resetPage();
    }

    public function removeFilter(string $field): void
    {
        abort_unless(in_array($field, self::FILTERS, true), 404);
        $this->reset($field);
        $this->syncFilters();
        $this->resetValidation();
        $this->resetPage();
    }

    /** @return array<string, array{string, string}> */
    #[Computed]
    public function appliedFilters(): array
    {
        return array_filter([
            'status' => [__('Estimate Status'), $this->status === 'all' ? '' : __(self::TABS[$this->status])],
            'type' => [__('Estimate Type'), EstimateType::tryFrom($this->type)?->label() ?? ''],
            'estimator' => [__('Estimator'), $this->estimator === '' ? '' : ($this->estimators[$this->estimator] ?? __('Unavailable'))],
            'fromDate' => [__('From'), $this->fromDate],
            'toDate' => [__('To'), $this->toDate],
            'minimum' => [__('Minimum amount'), $this->minimum],
            'maximum' => [__('Maximum amount'), $this->maximum],
        ], fn (array $entry) => $entry[1] !== '');
    }

    private function syncFilters(): void
    {
        if (! in_array($this->sort, self::SORTS, true)) {
            $this->reset('sort');
        }
        if (! in_array($this->direction, ['asc', 'desc'], true)) {
            $this->reset('direction');
        }
        $this->filters = $this->only(self::FILTERS);
        $validator = Validator::make(['filters' => $this->filters], $this->filterRules());
        foreach (self::FILTERS as $field) {
            if ($validator->errors()->has('filters.'.$field)) {
                $this->reset($field);
                $this->filters[$field] = $this->{$field};
            }
        }
    }

    /** @return array<string, mixed> */
    private function filterRules(): array
    {
        $amount = static function (string $attribute, mixed $value, Closure $fail): void {
            if (! is_string($value) || Money::toCents($value, true) === null) {
                $fail(__('Enter a valid dollar amount.'));
            }
        };

        return [
            'filters.status' => ['required', 'string', Rule::in(array_keys(self::TABS))],
            'filters.type' => ['present', 'string', Rule::in(array_column(Estimate::offeredTypes(), 'value'))],
            'filters.fromDate' => 'present|string|date_format:Y-m-d',
            'filters.toDate' => 'present|string|date_format:Y-m-d'.(! empty($this->filters['fromDate']) ? '|after_or_equal:filters.fromDate' : ''),
            'filters.estimator' => ['present', 'string', 'regex:/^[1-9][0-9]{0,17}$/D'],
            'filters.minimum' => ['present', 'string', $amount],
            'filters.maximum' => ['present', 'string', $amount],
        ];
    }

    public function applyFilters(): void
    {
        $this->resetValidation();
        $this->validate($this->filterRules());
        if ($this->filters['minimum'] !== '' && $this->filters['maximum'] !== ''
            && Money::toCents($this->filters['minimum'], true) > Money::toCents($this->filters['maximum'], true)) {
            $this->addError('filters.maximum', __('Maximum must be at least the minimum.'));

            return;
        }
        $this->fill(array_intersect_key($this->filters, array_flip(self::FILTERS)));
        $this->resetPage();
    }

    public function orderBy(string $column): void
    {
        abort_unless(in_array($column, self::SORTS, true), 404);
        $this->direction = $column === $this->sort && $this->direction === 'asc' ? 'desc' : 'asc';
        $this->sort = $column;
        $this->resetPage();
    }

    /** @param Collection<int, Estimate> $estimates */
    private function loadDeliveredWork(Collection $estimates): void
    {
        $this->deliveryVersions = EmailEstimate::directoryVersions($estimates);
    }

    /** @return Builder<Estimate> */
    private function matchingEstimates(): Builder
    {
        $leads = $this->leads()->whereColumn('leads.location_id', 'estimates.location_id');
        $query = Estimate::query()->whereNull('archived_at')
            ->whereIn('lead_id', $leads->select('id'))
            ->with([
                'lead.property', 'lead.location', 'location', 'proposal', 'options',
                'latestDelivery' => fn ($delivery) => $delivery->select([
                    'estimate_emails.id', 'estimate_emails.estimate_id', 'estimate_emails.version',
                    'estimate_emails.opened_at', 'estimate_emails.declined_at',
                ]),
            ])
            ->afterQuery($this->loadDeliveredWork(...));
        $term = trim($this->search);
        if ($term !== '') {
            $query->where(function (Builder $query) use ($term): void {
                $query->whereHas('lead', fn (Builder $lead) => $this->matchLead($lead, $term))
                    ->orWhereRaw('lower(created_by_name) like ?', ['%'.addcslashes(mb_strtolower($term), '%_\\').'%']);
                if (preg_match('/^#?([0-9]{1,18})$/', $term, $id)) {
                    $query->orWhere('id', (int) $id[1]);
                }
            });
        }
        if (EstimateType::tryFrom($this->type)) {
            $query->where('estimate_type', $this->type);
        }
        if ($this->estimator !== '') {
            $query->where('created_by', (int) $this->estimator);
        }
        foreach (['fromDate', 'toDate'] as $field) {
            $value = $this->{$field};
            if ($value !== '') {
                $day = CarbonImmutable::parse($value, config('app.display_timezone'))->startOfDay();
                $query->where('created_at', $field === 'fromDate' ? '>=' : '<', ($field === 'fromDate' ? $day : $day->addDay())->utc());
            }
        }
        if ($this->status === 'mine') {
            $query->where('created_by', Auth::id());
        } elseif ($this->status === 'accepted' || $this->status === 'pending') {
            $query->whereHas('proposal', fn (Builder $proposal) => $proposal->where('result',
                $this->status === 'accepted' ? ProposalResult::Sold : ProposalResult::Pending));
        } elseif ($this->status === 'declined') {
            $query->where(function (Builder $query): void {
                $query->whereHas('proposal', fn (Builder $proposal) => $proposal->where('result', ProposalResult::Lost))
                    ->orWhereHas('latestDelivery', fn (Builder $delivery) => $delivery->whereNotNull('declined_at'));
            });
        } elseif (in_array($this->status, ['draft', 'viewed', 'sent'], true)) {
            $query->whereDoesntHave('proposal');
            if ($this->status !== 'draft') {
                $query->whereHas('latestDelivery', fn (Builder $delivery) => $delivery->whereNull('declined_at')
                    ->whereNull('opened_at', 'and', $this->status === 'viewed'));
            }
        }

        $direction = $this->direction === 'asc' ? 'asc' : 'desc';
        if ($this->sort === 'value') {
            return $query->withMax('options', 'total_cents')->withMax('proposal', 'sold_cents')
                ->orderByRaw("coalesce(proposal_max_sold_cents, options_max_total_cents, 0) {$direction}")->orderByDesc('id');
        }
        $column = match ($this->sort) {
            'id', 'estimate_type', 'created_by_name' => $this->sort,
            'contact' => Lead::select('inquiry_name')->whereColumn('id', 'estimates.lead_id'),
            'location' => Location::select('name')->whereColumn('id', 'estimates.location_id'),
            default => 'created_at',
        };

        return $query->orderBy($column, $direction)->orderByDesc('id');
    }

    private function stateOf(Estimate $estimate): string
    {
        if ($estimate->proposal !== null) {
            return match ($estimate->proposal->result) {
                ProposalResult::Sold => 'accepted',
                ProposalResult::Lost => 'declined',
                ProposalResult::Pending => 'pending',
            };
        }
        $delivery = $estimate->latestDelivery;
        if (! $delivery || $delivery->version !== ($this->deliveryVersions[$estimate->id] ?? null)) {
            return 'draft';
        }

        return $delivery->declined_at ? 'declined' : ($delivery->opened_at ? 'viewed' : 'sent');
    }

    /** @return Paginator<int, array{estimate: Estimate, state: string, value: int}> */
    #[Computed]
    public function entries(): Paginator
    {
        $query = $this->matchingEstimates();
        $page = filter_var($this->getPage(), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => intdiv(PHP_INT_MAX, self::PER_PAGE)]]) ?: 1;
        $filterStatus = in_array($this->status, ['draft', 'sent', 'viewed', 'declined'], true);
        $minimum = Money::toCents($this->minimum, true);
        $maximum = Money::toCents($this->maximum, true);
        $filter = $filterStatus || $minimum !== null || $maximum !== null;
        $skip = ($page - 1) * self::PER_PAGE;
        $rows = [];
        // A delivery counts only while its version matches the work. Apply that
        // check before paging a status tab so edits never leave gaps or stale rows.
        $estimates = $filter ? $query->lazy(50) : $query->skip($skip)->take(self::PER_PAGE + 1)->get();
        foreach ($estimates as $estimate) {
            $state = $this->stateOf($estimate);
            $value = $estimate->proposal->sold_cents ?? $this->highestPrice($estimate);
            if (($minimum !== null && $value < $minimum) || ($maximum !== null && $value > $maximum)
                || ($filterStatus && $state !== $this->status)
                || ($filter && $skip-- > 0)) {
                continue;
            }
            $rows[] = compact('estimate', 'state', 'value');
            if (count($rows) > self::PER_PAGE) {
                break;
            }
        }

        return new Paginator($rows, self::PER_PAGE, $page);
    }

    private function highestPrice(Estimate $estimate): int
    {
        $maximum = 0;
        foreach ($estimate->options as $option) {
            $maximum = max($maximum, $option->total_cents);
        }

        return $maximum;
    }

    /** @return array<string, string|int> */
    public function returnFilters(): array
    {
        return array_filter([
            'from' => 'estimates',
            'fromDate' => $this->fromDate,
            'toDate' => $this->toDate,
            'estimator' => $this->estimator,
            'minimum' => $this->minimum,
            'maximum' => $this->maximum,
            'type' => $this->type,
            'status' => $this->status === 'all' ? '' : $this->status,
            'sort' => $this->sort === 'created_at' ? '' : $this->sort,
            'direction' => $this->direction === 'desc' ? '' : $this->direction,
            'page' => $this->getPage() > 1 ? $this->getPage() : 0,
        ], fn ($value) => $value !== '' && $value !== 0);
    }

    /** @return Builder<Lead> */
    private function bookable(): Builder
    {
        $location = $this->location ?? abort(403);
        $query = $this->leads()->where('status', LeadStatus::AppointmentBooked)
            ->whereHas('appointments', fn (Builder $query) => $query->standing()
                ->whereColumn('appointments.account_id', 'leads.account_id')
                ->whereColumn('appointments.location_id', 'leads.location_id'));
        if (! Auth::user()->hasPermissionAt(Permission::ManageAppointments, $location)) {
            $query->where('assigned_user_id', Auth::id());
        }

        return $query;
    }

    #[Computed]
    public function canStart(): bool
    {
        if (! $this->location) {
            return false;
        }
        $lead = $this->bookable()->first();

        return $lead && Auth::user()->can('create', [Estimate::class, $lead]);
    }

    /** @return Paginator<int, Lead> */
    #[Computed]
    public function eligibleLeads(): Paginator
    {
        abort_unless($this->choosingLead && $this->canStart, 403);
        $query = $this->bookable()->with(['property', 'appointments' => fn ($visits) => $visits->standing()]);
        if (trim($this->leadSearch) !== '') {
            $this->matchLead($query, trim($this->leadSearch));
        }

        return $query->orderBy('inquiry_name')->orderBy('id')->simplePaginate(25, pageName: 'leadsPage');
    }

    private function editableDraft(int $id): Estimate
    {
        $draft = Estimate::query()->whereNull('archived_at')
            ->whereIn('lead_id', $this->leads()->whereColumn('leads.location_id', 'estimates.location_id')->select('id'))
            ->findOrFail($id);
        $this->authorize('update', $draft);

        return $draft;
    }

    public function reviewDraft(int $id, string $action): void
    {
        abort_unless(in_array($action, ['duplicate', 'archive', 'delete'], true), 404);
        $draft = $this->editableDraft($id);
        abort_unless($action === 'duplicate' || ManageEstimateDraft::removable($draft), 409);
        abort_unless($draft->options->count() === 1, 409);

        $this->resetValidation();
        $this->draftReview = [
            'action' => $action, 'estimate' => $id, 'option' => $draft->options->sole()->id,
            'version' => ManageEstimateDraft::version($draft),
        ];
        Flux::modal('estimate-draft-action')->show();
    }

    public function confirmDraftAction(ManageEstimateDraft $drafts): void
    {
        $review = $this->draftReview ?? abort(409);
        $draft = $this->editableDraft($review['estimate']);
        $copy = $drafts->handle($draft, $review['action'], $review['option'], $review['version'], null, Auth::user());
        $this->draftReview = null;

        if ($copy) {
            $this->redirectRoute('leads.estimate', [
                'lead' => $copy->lead_id, 'estimate' => $copy->id, 'appointment' => $copy->appointment_id,
                ...$this->returnFilters(),
            ], navigate: true);

            return;
        }

        Flux::modal('estimate-draft-action')->close();
        if ($this->getPage() > 1 && $this->entries->isEmpty()) {
            $this->previousPage();
            unset($this->entries);
        }
    }

    public function openNewEstimate(): void
    {
        abort_unless($this->canStart, 403);
        $this->resetValidation();
        $this->resetPage('leadsPage');
        $this->reset('estimateType', 'starter', 'leadSearch', 'choosingLead');
        Flux::modal('new-estimate')->show();
    }

    /** @return array<string, array{kind: string, name: string}> */
    #[Computed]
    public function estimateTemplates(): array
    {
        $type = EstimateType::tryFrom($this->estimateType);
        if (! $this->location || ! in_array($type, Estimate::offeredTypes(), true)) {
            return [];
        }
        $lead = $this->bookable()->first();
        $book = PriceBook::forLocation($this->location);

        return $lead && $book ? StartEstimate::templatesFor($book, $type, $lead, Auth::user()) : [];
    }

    public function start(?string $template = null): void
    {
        abort_unless($this->canStart, 403);
        if (! in_array(EstimateType::tryFrom($this->estimateType), Estimate::offeredTypes(), true)
            || ($template !== null && ! isset($this->estimateTemplates[$template]))) {
            $this->addError('estimateType', __('Choose an available type and template.'));

            return;
        }
        $this->resetValidation();
        $this->starter = $template;
        $this->choosingLead = true;
    }

    public function backToTemplates(): void
    {
        $this->resetValidation();
        $this->reset('starter', 'leadSearch', 'choosingLead');
    }

    public function chooseLead(int $id, StartEstimate $start): void
    {
        abort_unless($this->choosingLead, 403);
        $estimate = DB::transaction(function () use ($id, $start): Estimate {
            $lead = $this->bookable()->lockForUpdate()->findOrFail($id);
            $visit = $lead->standingAppointment() ?? abort(404);

            return $start->handle($lead, $this->estimateType, Auth::user(), $visit->id, $this->starter);
        }, attempts: 3);

        if ($this->starter !== null && ! str_starts_with($this->starter, 'estimate:')) {
            session()->flash('estimate_starter_'.$estimate->id, $this->starter);
        }
        $this->redirectRoute('leads.estimate', ['lead' => $id, 'estimate' => $estimate->id,
            'appointment' => $estimate->appointment_id, ...$this->returnFilters()], navigate: true);
    }
}; ?>

<section class="estimate-directory min-w-0" data-test="estimate-directory" x-data="{ hidden: ['phone', 'accepted_at'], pending: [], showFilters: false, columns: false }">
    <header class="flex min-h-[49px] items-center justify-between gap-3 border-b border-slate-200 bg-white px-4 lg:px-8">
        <h1 class="font-semibold">{{ __('Estimates') }}</h1>
        <button type="button" wire:click="openNewEstimate" wire:target="openNewEstimate" wire:loading.attr="disabled" data-test="start-estimate" @disabled(! $this->canStart)
                @if (! $this->canStart) aria-describedby="estimate-start-help" @endif
                class="inline-flex min-h-10 items-center gap-2 rounded bg-(--quote-blue) px-3 font-medium text-white hover:bg-blue-700 disabled:opacity-50 sm:px-4">
            <flux:icon.plus variant="micro" />{{ __('New Estimate') }}
        </button>
    </header>
    @if (! $this->canStart)
        <p id="estimate-start-help" class="mx-auto max-w-[1504px] px-3 pt-4 text-sm text-(--quote-muted) lg:px-8">
            @if (! $this->location)
                {{ __('Choose a location to start a new estimate.') }}
            @else
                {{ __('To start a new estimate, you need a booked appointment you can manage.') }}
                <a href="{{ route('leads') }}" wire:navigate class="text-blue-700 underline">{{ __('View leads') }}</a>
            @endif
        </p>
    @endif

    <div class="mx-auto min-w-0 max-w-[1504px] px-3 py-5 text-sm lg:px-8">
        <nav aria-label="{{ __('Estimate views') }}" data-test="estimate-tabs" class="mb-3 flex flex-wrap gap-x-5">
            @foreach ($this::TABS as $key => $label)
                <button type="button" wire:click="$set('status', '{{ $key }}')" aria-pressed="{{ $status === $key ? 'true' : 'false' }}"
                    class="min-h-10 border-b-2 border-transparent text-(--quote-muted) hover:text-(--quote-blue) aria-pressed:border-(--quote-blue) aria-pressed:text-(--quote-blue)">{{ __($label) }}</button>
                @if ($key === 'mine')
                    <span class="my-3 border-e border-slate-400" aria-hidden="true"></span>
                @endif
            @endforeach
        </nav>

        <div class="mb-2 rounded border border-(--quote-border) bg-white px-3 py-[15px]">
            <div class="flex items-center gap-3">
                <flux:icon.magnifying-glass class="ms-1 size-5 shrink-0 text-slate-500" />
                <input type="search" wire:model.live.debounce.300ms="search" data-test="estimate-search" maxlength="160"
                    aria-label="{{ __('Search estimates') }}" placeholder="{{ __('Search') }}" class="min-h-9 min-w-0 flex-1 text-base">
                <button type="button" class="inline-flex min-h-8 items-center gap-2 rounded bg-slate-200 px-3 text-base hover:bg-slate-300"
                        x-on:click="showFilters = !showFilters" x-bind:aria-expanded="showFilters" data-test="estimate-filter">
                    <svg aria-hidden="true" viewBox="0 0 20 20" class="size-5" fill="none" stroke="currentColor" stroke-width="1.5"><path d="M1 5h18M4 10h12M8 15h4" /></svg>
                    {{ __('Filter') }}
                </button>
            </div>
            <form wire:submit="applyFilters" x-cloak x-show="showFilters" class="mt-4 grid min-w-0 grid-cols-1 gap-4 px-1 text-xs sm:grid-cols-3 [&_fieldset]:min-w-0 [&_label]:min-w-0 [&_label]:grid-cols-1 [&_select]:min-w-0 [&_select]:w-full [&_input]:min-w-0 [&_input]:rounded [&_input]:border [&_input]:border-(--quote-border) [&_input]:px-2 [&_input]:text-base [&_select]:rounded [&_select]:border [&_select]:border-(--quote-border) [&_select]:px-2 [&_select]:text-base [&_label]:grid [&_label]:gap-1 [&_select]:h-[38px] [&_input]:h-[38px]">
                <div class="grid min-w-0 grid-cols-2 gap-2">
                    <label>{{ __('From') }}<input type="date" class="w-full" wire:model="filters.fromDate"><flux:error name="filters.fromDate" /></label>
                    <label>{{ __('To') }}<input type="date" class="w-full" wire:model="filters.toDate"><flux:error name="filters.toDate" /></label>
                </div>
                <label>{{ __('Estimate Type') }}
                    <select id="estimate-filter-type" wire:model="filters.type">
                        <option value="">{{ __('Any estimate type') }}</option>
                        @foreach (Estimate::offeredTypes() as $entry)
                            <option value="{{ $entry->value }}">{{ __($entry->label()) }}</option>
                        @endforeach
                    </select>
                </label>
                <label>{{ __('Estimate Status') }}
                    <select wire:model="filters.status">
                        @foreach ($this::TABS as $key => $label)
                            <option value="{{ $key }}">{{ $key === 'all' ? __('Any estimate status') : __($label) }}</option>
                        @endforeach
                    </select>
                </label>
                <label>{{ __('Estimator') }}
                    <select wire:model="filters.estimator">
                        <option value="">{{ __('Any estimator') }}</option>
                        @foreach ($this->estimators as $id => $name)
                            <option value="{{ $id }}">{{ $name }}</option>
                        @endforeach
                    </select>
                </label>
                <fieldset class="grid grid-cols-2 gap-2">
                    <legend class="mb-1">{{ __('Amount ($)') }}</legend>
                    <input wire:model="filters.minimum" inputmode="decimal" aria-label="{{ __('Minimum amount') }}" placeholder="{{ __('Min') }}">
                    <input wire:model="filters.maximum" inputmode="decimal" aria-label="{{ __('Maximum amount') }}" placeholder="{{ __('Max') }}">
                    <flux:error name="filters.minimum" /><flux:error name="filters.maximum" />
                </fieldset>
                <div class="col-span-full mt-2 flex justify-between text-base">
                    <button type="button" wire:click="clearFilters">{{ __('Clear') }}</button>
                    <button type="submit" class="h-[42px] rounded bg-(--quote-blue) px-4 text-white">{{ __('Search') }}</button>
                </div>
            </form>
        </div>

        @if ($this->appliedFilters)
            <div class="mb-2 flex flex-wrap gap-4 rounded border border-(--quote-border) bg-white px-5 pt-8 pb-10 text-xs lg:px-12">
                @foreach ($this->appliedFilters as $key => [$label, $value])
                    <div wire:key="active-filter-{{ $key }}" class="min-w-0 w-full max-w-[306px]">
                        {{ $label }}
                        <button type="button" wire:click="removeFilter('{{ $key }}')" aria-label="{{ __('Remove :label filter', ['label' => $label]) }}"
                                class="mt-2 flex h-[27px] w-full items-center justify-between rounded bg-(--quote-pale) px-2">
                            <span class="truncate">{{ $value }}</span><flux:icon.x-mark variant="micro" />
                        </button>
                    </div>
                @endforeach
            </div>
        @endif

        <div class="relative rounded border border-(--quote-border) bg-white">
            <div class="overflow-x-auto rounded" tabindex="0" role="region" aria-label="{{ __('Estimates table') }}">
                <table class="w-full text-start text-base">
                    <thead class="bg-(--quote-ink) text-white">
                        <tr>
                            @foreach ($this::COLUMNS as $column => $label)
                                <th scope="col" x-show="!hidden.includes('{{ $column }}')"
                                    aria-sort="{{ $sort === $column ? ($direction === 'asc' ? 'ascending' : 'descending') : 'none' }}"
                                    @class(['h-14 px-3 text-start text-base font-medium whitespace-nowrap', 'text-end!' => $column === 'value',
                                        'w-[9%] ps-16!' => $column === 'id', 'w-[13.5%]' => $column === 'created_at',
                                        'w-[8%]' => $column === 'estimate_type', 'w-[14%]' => $column === 'contact', 'w-[19.5%]' => $column === 'location'])>
                                    @if (in_array($column, ['status', 'accepted_at', 'phone'], true))
                                        {{ __($label) }}
                                    @else
                                        <button type="button" class="inline-flex min-h-10 items-center gap-1" wire:click="orderBy('{{ $column }}')">
                                            {{ __($label) }}
                                            @if ($sort === $column)
                                                <flux:icon.chevron-down variant="micro" :class="$direction === 'asc' ? 'rotate-180' : ''" />
                                            @endif
                                        </button>
                                    @endif
                                </th>
                            @endforeach
                            <th scope="col" class="w-12 px-3">
                                <button type="button" data-test="estimate-columns" aria-label="{{ __('Columns') }}" class="flex min-h-10 items-center gap-1 px-3 aria-expanded:text-(--quote-blue)"
                                        x-ref="columnButton" x-on:click="pending = [...hidden]; columns = !columns" x-bind:aria-expanded="columns">
                                    <flux:icon.view-columns variant="mini" /><flux:icon.chevron-down variant="micro" />
                                </button>
                            </th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-200">
                        @forelse ($this->entries as $row)
                            @php
                                $estimate = $row['estimate'];
                                $state = $row['state'];
                                $href = route('leads.estimate', ['lead' => $estimate->lead_id, 'estimate' => $estimate->id, ...$this->returnFilters()]);
                            @endphp
                            <tr wire:key="estimate-{{ $estimate->id }}" data-test="estimate-{{ $estimate->id }}" class="cursor-pointer hover:bg-blue-50 [&>td]:px-3 [&>td]:py-4"
                                x-on:click="if (!$event.target.closest('a')) $refs.link{{ $estimate->id }}.click()">
                                <td x-show="!hidden.includes('id')" class="ps-16!">{{ $estimate->id }}</td>
                                <td x-show="!hidden.includes('status')">
                                    <span @class(['inline-flex items-center gap-2 before:size-2 before:rounded-full before:bg-current',
                                        'text-zinc-500' => $state === 'draft',
                                        'text-sky-700' => in_array($state, ['sent', 'viewed'], true),
                                        'text-teal-700' => $state === 'accepted',
                                        'text-amber-800' => $state === 'pending',
                                        'text-rose-700' => $state === 'declined',
                                    ])>{{ __($this::TABS[$state]) }}</span>
                                </td>
                                <td x-show="!hidden.includes('created_at')" class="whitespace-nowrap">{{ $estimate->created_at?->timezone(config('app.display_timezone'))->format('m/d/Y') }}</td>
                                <td x-cloak x-show="!hidden.includes('accepted_at')">{{ $state === 'accepted' ? $estimate->proposal?->result_at?->timezone(config('app.display_timezone'))->format('m/d/Y') : '' }}</td>
                                <td x-show="!hidden.includes('estimate_type')">{{ $estimate->estimate_type === EstimateType::ResidentialInterior ? __('Interior') : __('Exterior') }}</td>
                                <td x-show="!hidden.includes('contact')" class="min-w-36 wrap-anywhere">
                                    <a href="{{ $href }}" x-ref="link{{ $estimate->id }}" wire:navigate class="hover:underline">
                                        {{ $estimate->lead->displayName() ?? __('Estimate #:id', ['id' => $estimate->id]) }}
                                    </a>
                                </td>
                                <td x-cloak x-show="!hidden.includes('phone')">{{ $estimate->lead->displayPhone() }}</td>
                                <td x-show="!hidden.includes('location')">{{ $estimate->location->name }}</td>
                                <td x-show="!hidden.includes('created_by_name')">{{ $estimate->created_by_name }}</td>
                                <td x-show="!hidden.includes('value')" class="text-end tabular-nums">
                                    {{ Money::format($row['value'], showCents: true) }}
                                </td>
                                <td class="text-end" x-on:click.stop>
                                    <flux:dropdown position="bottom" align="start">
                                        <button type="button" data-test="row-actions-{{ $estimate->id }}" aria-label="{{ __('Estimate #:id actions', ['id' => $estimate->id]) }}" class="px-2"><flux:icon.ellipsis-horizontal variant="mini" /></button>
                                        <flux:menu class="estimate-row-menu min-w-[142px]!"
                                                   x-on:focus.self="$el.querySelector('[data-flux-menu-item]')?.focus({ preventScroll: true })">
                                            @if (! $estimate->isSettled() && $estimate->options->count() === 1 && auth()->user()->can('manageProposals', $estimate->lead))
                                                <flux:menu.item :href="$href" icon="pencil" wire:navigate>{{ __('Edit') }}</flux:menu.item>
                                                <flux:menu.item icon="document-duplicate" wire:click="reviewDraft({{ $estimate->id }}, 'duplicate')">{{ __('Duplicate') }}</flux:menu.item>
                                                @if (! $estimate->proposal && ! $estimate->quickbooks_tax_at && ! $estimate->options->sole()->quickbooks_estimate_id)
                                                    <flux:menu.item icon="archive-box" wire:click="reviewDraft({{ $estimate->id }}, 'archive')">{{ __('Archive') }}</flux:menu.item>
                                                    <flux:menu.item icon="trash" wire:click="reviewDraft({{ $estimate->id }}, 'delete')" data-test="row-delete-{{ $estimate->id }}">{{ __('Delete') }}</flux:menu.item>
                                                @endif
                                            @else
                                                <flux:menu.item :href="$href" wire:navigate>{{ __('Open Estimate') }}</flux:menu.item>
                                                <flux:menu.item :href="route('leads.estimate.present', ['lead' => $estimate->lead_id, 'estimate' => $estimate->id, ...$this->returnFilters()])" wire:navigate>{{ __('Present') }}</flux:menu.item>
                                                <flux:menu.item :href="route('leads.show', $estimate->lead_id)" wire:navigate>{{ __('Open Lead') }}</flux:menu.item>
                                            @endif
                                        </flux:menu>
                                    </flux:dropdown>
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="11" class="h-[100px] text-center text-sm text-slate-500">{{ __('No estimates found.') }}</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            <div x-cloak x-show="columns" x-trap="columns" x-on:keydown.escape.stop="columns = false"
                    x-on:click.outside="if (!$refs.columnButton.contains($event.target)) columns = false"
                    class="absolute end-4 top-14 z-20 w-[250px] rounded-md border border-slate-200 bg-white py-2 text-base shadow-lg">
                <div class="max-h-[min(26rem,55dvh)] space-y-1 overflow-y-auto px-4 [scrollbar-gutter:stable]">
                    @foreach ($this::COLUMNS as $key => $label)
                        <button type="button" class="flex h-9 w-full items-center justify-between rounded px-3 hover:bg-zinc-100 aria-pressed:bg-zinc-100"
                                x-bind:aria-pressed="!pending.includes('{{ $key }}')" x-on:click="pending = pending.includes('{{ $key }}') ? pending.filter(c => c !== '{{ $key }}') : [...pending, '{{ $key }}']">
                            {{ __($label) }}
                            <span x-show="!pending.includes('{{ $key }}')"><flux:icon.check-circle variant="mini" /></span>
                            <span x-show="pending.includes('{{ $key }}')" class="me-0.5 size-4 rounded-full border-[1.5px] border-current"></span>
                        </button>
                    @endforeach
                </div>
                <div class="flex justify-between border-t border-slate-200 px-5 py-3 text-sm font-medium">
                    <button type="button" x-on:click="columns = false">{{ __('Cancel') }}</button>
                    <button type="button" class="h-[38px] rounded bg-(--quote-blue) px-4 text-white disabled:opacity-50"
                            x-bind:disabled="pending.length === {{ count($this::COLUMNS) }}" x-on:click="hidden = [...pending]; columns = false">{{ __('Done') }}</button>
                </div>
            </div>
            @if ($this->entries->isNotEmpty() || $this->entries->hasPages())
                <div class="flex h-12 items-center justify-center gap-6 border-t border-slate-200 text-(--quote-muted)">
                    <button type="button" wire:click="previousPage" aria-label="{{ __('Previous page') }}" class="disabled:opacity-40" @disabled($this->entries->onFirstPage())><flux:icon.chevron-left variant="micro" /></button>
                    {{ $this->entries->hasMorePages() ? __('Page :page', ['page' => $this->entries->currentPage()]) : __('Page :page of :page', ['page' => $this->entries->currentPage()]) }}
                    <button type="button" wire:click="nextPage" aria-label="{{ __('Next page') }}" class="disabled:opacity-40" @disabled(! $this->entries->hasMorePages())><flux:icon.chevron-right variant="micro" /></button>
                </div>
            @endif
        </div>
    </div>

    @include('partials.estimate-draft-review', ['draftId' => $draftReview['estimate'] ?? null])

    <flux:modal name="new-estimate" class="quote-dialog">
        @if ($choosingLead && $this->canStart)
            <h2 class="quote-heading">{{ __('Choose a booked lead') }}</h2>
            <div class="quote-content space-y-4">
                <flux:input type="search" wire:model.live.debounce.300ms="leadSearch" icon="magnifying-glass" :placeholder="__('Search by name or address')" :aria-label="__('Search booked leads')" />
                <div class="quote-choices">
                    @forelse ($this->eligibleLeads as $lead)
                        <button type="button" class="quote-choice flex-col items-start!" wire:key="lead-{{ $lead->id }}" wire:click="chooseLead({{ $lead->id }})"
                                wire:loading.attr="disabled" data-test="estimate-lead-{{ $lead->id }}">
                            <span>{{ $lead->displayName() ?? __('Lead #:id', ['id' => $lead->id]) }}</span>
                            <span class="text-sm text-slate-500">{{ $lead->property?->address }}</span>
                            <span class="text-sm text-slate-500">{{ $lead->appointments->first()?->starts_at->timezone(config('app.display_timezone'))->format('M j, Y g:i a') }}</span>
                        </button>
                    @empty
                        <p>{{ __('No matching appointments. Try another name or address.') }}</p>
                    @endforelse
                </div>
                @if ($this->eligibleLeads->hasPages())
                    {{ $this->eligibleLeads->links() }}
                @endif
                <flux:error name="estimateType" />
            </div>
            <div class="quote-footer">
                <flux:button type="button" variant="ghost" wire:click="backToTemplates">{{ __('Back') }}</flux:button>
            </div>
        @else
            @include('partials.estimate-type-picker')
        @endif
    </flux:modal>
</section>
