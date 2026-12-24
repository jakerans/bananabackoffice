<?php

use App\Actions\Estimates\EmailEstimate;
use App\Actions\Estimates\ManageEstimateDraft;
use App\Actions\Estimates\StartEstimate;
use App\Enums\EstimateType;
use App\Enums\LeadStatus;
use App\Enums\Permission;
use App\Enums\ProposalResult;
use App\Enums\Role;
use App\Livewire\Concerns\ManagesEstimateSelection;
use App\Models\Estimate;
use App\Models\Lead;
use App\Models\Location;
use App\Models\PriceBook;
use App\Support\Access\CurrentLocation;
use App\Support\Money;
use App\Support\Pricing\EstimateDirectoryExport;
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
use Symfony\Component\HttpFoundation\StreamedResponse;

return new #[Title('Estimates')] class extends Component {
    use ManagesEstimateSelection;
    use WithPagination;

    private const int PER_PAGE = 25;

    private const array FILTERS = ['status', 'type', 'fromDate', 'toDate', 'estimator', 'minimum', 'maximum', 'archived'];

    private const array SORTS = ['id', 'created_at', 'estimate_type', 'contact', 'location', 'created_by_name', 'value'];

    /** @var array<int, string> */
    private array $deliveryVersions = [];

    public const array TABS = [
        'all' => 'All', 'mine' => 'Mine', 'draft' => 'Draft', 'sent' => 'Sent',
        'pending' => ProposalResult::ON_HOLD, 'viewed' => 'Viewed', 'accepted' => 'Accepted', 'declined' => 'Declined',
    ];

    public const array STATUS_FILTERS = [...self::TABS, 'invoiced' => 'Invoiced'];

    public const array COLUMNS = [
        'id' => '#', 'contact' => 'Contact', 'status' => 'Status', 'archived' => 'Archived', 'created_at' => 'Date Created',
        'accepted_at' => 'Date Accepted', 'estimate_type' => 'Type',
        'phone' => 'Phone Number', 'location' => 'Location',
        'job' => 'Job Identifier', 'created_by_name' => 'Estimator', 'hours' => 'Hours',
        'added' => 'Added Options', 'additional' => 'Additional Work', 'balance' => 'Balance Due',
        'paid' => 'Amount Paid', 'value' => 'Value',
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

    public const array ARCHIVES = ['no' => 'No Archived', 'include' => 'Include Archived', 'only' => 'Only Archived'];

    #[Url]
    public string $archived = '';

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

    public function updatedPage(): void
    {
        $this->dispatch('estimate-selection-cleared');
    }

    public function updated(string $property): void
    {
        if (in_array($property, [...self::FILTERS, 'sort', 'direction'], true)) {
            $this->syncFilters();
            $this->resetPage();
            $this->dispatch('estimate-selection-cleared');
        }
        if ($property === 'search') {
            $this->dispatch('estimate-selection-cleared');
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

    /** @return Builder<Estimate> */
    private function directory(): Builder
    {
        $user = Auth::user();
        $managed = $user->locationsWhere(Permission::ManageAppointments)->modelKeys();
        $assigned = $user->locationsWhere(Permission::SalesAccess)
            ->filter(fn (Location $location): bool => $user->holdsRoleAt(Role::SalesConsultant, $location))->modelKeys();
        $recoverable = $this->leads()->where(function (Builder $query) use ($managed, $assigned, $user): void {
            $query->whereIn('location_id', $managed)
                ->orWhere(function (Builder $sales) use ($assigned, $user): void {
                    $sales->whereIn('location_id', $assigned)->where('assigned_user_id', $user->id)
                        ->whereIn('status', array_filter(LeadStatus::cases(), fn (LeadStatus $status): bool => $status->isWithSales() || $status === LeadStatus::Sold));
                });
        });

        return Estimate::query()
            ->whereIn('lead_id', $this->leads()->whereColumn('leads.location_id', 'estimates.location_id')->select('id'))
            ->where('draft_deleted', false)
            ->where(function (Builder $query) use ($recoverable): void {
                $query->whereNull('archived_at')->orWhere(function (Builder $archive) use ($recoverable): void {
                    $archive->where('draft_revision', '>', 0)->whereIn('lead_id', $recoverable->select('id'));
                });
            });
    }

    /** @return array<int, string> */
    #[Computed]
    public function estimators(): array
    {
        return $this->directory()->whereNotNull('created_by')
            ->orderBy('created_by_name')->distinct()->pluck('created_by_name', 'created_by')->all();
    }

    /** @return list<int> */
    #[Computed]
    public function linkedEstimates(): array
    {
        return ManageEstimateDraft::linkedEstimateIds($this->entries->getCollection()->pluck('estimate.id')->all());
    }

    public function changeView(string $status): void
    {
        abort_unless(isset(self::TABS[$status]), 404);
        $this->reset(...self::FILTERS);
        $this->status = $status;
        $this->finishFiltering();
    }

    public function clearFilters(): void
    {
        $this->filters = array_fill_keys(self::FILTERS, '');
        $this->filters['status'] = 'all';
        $this->resetValidation();
    }

    private function finishFiltering(): void
    {
        $this->syncFilters();
        $this->resetValidation();
        $this->resetPage();
        $this->dispatch('estimate-filters-applied');
    }

    public function removeFilter(string $field, string $choice = ''): void
    {
        abort_unless(in_array($field, self::FILTERS, true), 404);
        if ($choice !== '' && in_array($field, ['status', 'type', 'estimator'], true)) {
            $remaining = array_diff(explode(',', $this->{$field}), [$choice]);
            $this->{$field} = $remaining ? implode(',', $remaining) : ($field === 'status' ? 'all' : '');
        } elseif ($field === 'fromDate') {
            $this->reset('fromDate', 'toDate');
        } elseif ($field === 'minimum') {
            $this->reset('minimum', 'maximum');
        } else {
            $this->reset($field);
        }
        $this->finishFiltering();
    }

    /** @return array<string, string> */
    public static function types(): array
    {
        return [
            EstimateType::ResidentialInterior->value => __('Interior'),
            EstimateType::ResidentialExterior->value => __('Exterior'),
        ];
    }

    /** @return array<string, array{string, array<int|string, string>}> */
    #[Computed]
    public function appliedFilters(): array
    {
        $chips = [];
        foreach (['type' => __('Estimate Type'), 'status' => __('Estimate Status'), 'estimator' => __('Estimator')] as $field => $label) {
            if ($this->{$field} === '' || $this->{$field} === 'all') {
                continue;
            }
            $labels = match ($field) {
                'type' => self::types(),
                'status' => self::STATUS_FILTERS,
                default => $this->estimators,
            };
            $values = [];
            foreach (explode(',', $this->{$field}) as $id) {
                $values[$id] = $labels[$id] ?? __('Unavailable');
            }
            $chips[$field] = [$label, $values];
        }
        if ($this->fromDate !== '' || $this->toDate !== '') {
            $date = static fn (string $day): string => $day === '' ? '' : CarbonImmutable::parse($day)->format('M j, Y');
            $chips['fromDate'] = [__('Created Date'), ['' => $date($this->fromDate).' - '.$date($this->toDate)]];
        }
        if ($this->minimum !== '' || $this->maximum !== '') {
            $money = static fn (string $amount): string => $amount === '' ? '' : Money::format(Money::toCents($amount, true) ?? 0, true);
            $chips['minimum'] = [__('Amount'), ['' => $money($this->minimum).' - '.$money($this->maximum)]];
        }
        if ($this->archived !== '') {
            $chips['archived'] = [__('Archived'), ['' => __(self::ARCHIVES[$this->archived])]];
        }

        return $chips;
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
        if ($this->status === 'mine') {
            $this->filters['estimator'] = (string) Auth::id();
            $this->filters['status'] = 'all';
        }
        foreach (['minimum', 'maximum'] as $amount) {
            if (preg_match('/^\d{1,9}(?:\.\d{1,2})?$/D', $this->filters[$amount])) {
                $this->filters[$amount] = (string) preg_replace('/\B(?=(\d{3})+(?!\d))/', ',', $this->filters[$amount]);
            }
        }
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

        $multiple = static fn (array $keys): Closure => static function (string $attribute, mixed $value, Closure $fail) use ($keys): void {
            $choices = explode(',', $value);
            if (array_diff($choices, $keys) || count($choices) !== count(array_unique($choices))
                || (count($choices) > 1 && array_intersect($choices, ['all', 'mine']))) {
                $fail(__('Choose from the available options.'));
            }
        };

        return [
            'filters.status' => ['bail', 'required', 'string', $multiple(array_keys(self::STATUS_FILTERS))],
            'filters.type' => ['bail', 'present', 'string', $multiple(array_keys(self::types()))],
            'filters.archived' => ['present', 'string', Rule::in(array_keys(self::ARCHIVES))],
            'filters.fromDate' => 'present|string|date_format:Y-m-d',
            'filters.toDate' => 'present|string|date_format:Y-m-d'.(! empty($this->filters['fromDate']) ? '|after_or_equal:filters.fromDate' : ''),
            'filters.estimator' => ['present', 'string', 'max:4096', 'regex:/^[1-9][0-9]{0,17}(,[1-9][0-9]{0,17})*$/D'],
            'filters.minimum' => ['present', 'string', $amount],
            'filters.maximum' => ['present', 'string', $amount],
        ];
    }

    private function validateFilters(): void
    {
        $this->resetValidation();
        $this->validate($this->filterRules());
        if ($this->filters['minimum'] !== '' && $this->filters['maximum'] !== ''
            && Money::toCents($this->filters['minimum'], true) > Money::toCents($this->filters['maximum'], true)) {
            throw \Illuminate\Validation\ValidationException::withMessages(['filters.maximum' => __('Maximum must be at least the minimum.')]);
        }
    }

    public function applyFilters(): void
    {
        $this->validateFilters();
        $this->fill(array_intersect_key($this->filters, array_flip(self::FILTERS)));
        $this->finishFiltering();
    }

    public function orderBy(string $column): void
    {
        abort_unless(in_array($column, self::SORTS, true), 404);
        $this->direction = $column !== $this->sort || $this->direction === 'asc' ? 'desc' : 'asc';
        $this->sort = $column;
        $this->dispatch('estimate-selection-cleared');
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
        $query = $this->directory()
            ->when($this->archived === 'no', fn (Builder $query) => $query->whereNull('archived_at'))
            ->when($this->archived === 'only', fn (Builder $query) => $query->whereNotNull('archived_at'))
            ->with([
                'lead.property', 'lead.location', 'location', 'proposal', 'options', ...EstimateDirectoryExport::RELATIONS,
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
                    ->orWhereRaw('lower(recipient_name) like ?', ['%'.addcslashes(mb_strtolower($term), '%_\\').'%'])
                    ->orWhereRaw('lower(recipient_email) like ?', ['%'.addcslashes(mb_strtolower($term), '%_\\').'%'])
                    ->orWhereRaw('lower(created_by_name) like ?', ['%'.addcslashes(mb_strtolower($term), '%_\\').'%']);
                if (($value = Money::toCents($term, true)) !== null) {
                    $query->orWhere(function (Builder $price) use ($value): void {
                        $price->whereHas('proposal', fn (Builder $sold) => $sold->where('sold_cents', $value))
                            ->orWhere(function (Builder $draft) use ($value): void {
                                $draft->whereDoesntHave('proposal', fn (Builder $proposal) => $proposal->whereNotNull('sold_cents'))
                                    ->whereHas('options', fn (Builder $option) => $option->where('total_cents', $value))
                                    ->whereDoesntHave('options', fn (Builder $option) => $option->where('total_cents', '>', $value));
                            });
                    });
                }
                if (preg_match('/^#?([0-9]{1,18})$/', $term, $id)) {
                    $query->orWhere('id', (int) $id[1]);
                }
            });
        }
        if ($this->type !== '') {
            $query->whereIn('estimate_type', explode(',', $this->type));
        }
        if ($this->estimator !== '') {
            $query->whereIn('created_by', explode(',', $this->estimator));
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
            'contact' => Lead::selectRaw('coalesce(estimates.recipient_name, inquiry_name, inquiry_business_name)')->whereColumn('id', 'estimates.lead_id'),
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
        $page = filter_var($this->getPage(), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => intdiv(PHP_INT_MAX, self::PER_PAGE)]]) ?: 1;
        $rows = [];
        foreach ($this->matchingRows($page) as $row) {
            $rows[] = $row;
            if (count($rows) > self::PER_PAGE) {
                break;
            }
        }

        return new Paginator($rows, self::PER_PAGE, $page);
    }

    /** @return Generator<int, array{estimate: Estimate, state: string, value: int}> */
    private function matchingRows(?int $page = null): Generator
    {
        $query = $this->matchingEstimates();
        $states = in_array($this->status, ['all', 'mine'], true) ? [] : explode(',', $this->status);
        $minimum = Money::toCents($this->minimum, true);
        $maximum = Money::toCents($this->maximum, true);
        $filter = $states || $minimum !== null || $maximum !== null;
        $skip = (($page ?? 1) - 1) * self::PER_PAGE;
        // Delivery status depends on the current version of the work. Check it
        // before counting page boundaries, including when exporting every match.
        $estimates = $filter || ! $page ? $query->lazy(50) : $query->skip($skip)->take(self::PER_PAGE + 1)->get();
        foreach ($estimates as $estimate) {
            $state = $this->stateOf($estimate);
            $value = $estimate->proposal->sold_cents ?? $this->highestPrice($estimate);
            if (($minimum !== null && $value < $minimum) || ($maximum !== null && $value > $maximum)
                || ($states && ! in_array($state, $states, true)
                    && ! (in_array('invoiced', $states, true) && EstimateDirectoryExport::invoiced($estimate)))
                || ($filter && $skip-- > 0)) {
                continue;
            }
            yield compact('estimate', 'state', 'value');
        }
    }

    /** @param array<mixed> $ids */
    public function exportSelected(array $ids, EstimateDirectoryExport $export): StreamedResponse
    {
        $this->resetValidation('bulkAction');
        $selected = $this->selectionOnPage($ids)->modelKeys();
        $rows = array_filter($this->entries->items(), fn (array $entry): bool => in_array($entry['estimate']->id, $selected, true));

        return $export->download($rows, true);
    }

    public function exportFiltered(EstimateDirectoryExport $export): StreamedResponse
    {
        $this->validateFilters();
        $criteria = clone $this;
        $criteria->fill(array_intersect_key($this->filters, array_flip(self::FILTERS)));

        return $export->download($criteria->matchingRows(), false);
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
            'archived' => $this->archived,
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
        $this->dispatch('estimate-selection-cleared');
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

<section class="estimate-directory mx-auto w-full min-w-0 max-w-7xl" data-test="estimate-directory" x-data="{
        hidden: ['phone', 'accepted_at', 'archived', 'job', 'hours', 'added', 'additional', 'balance', 'paid'],
        pending: [], showFilters: false, columns: false, checked: [],
        columnRoom: 0,
        measureColumns() {
            this.columnRoom = window.innerHeight - this.$refs.columnButton.closest('thead').getBoundingClientRect().bottom
                - (this.checked.length ? this.$refs.selectionBar.offsetHeight : 0) - 12;
        },
        toggleColumns() {
            this.pending = [...this.hidden];
            this.measureColumns();
            this.columns = !this.columns;
            if (this.columns) this.$nextTick(() => this.$refs.columnList.scrollTop = 0);
        },
        get selected() {
            return this.checked.map(id => document.querySelector('[data-test=select-estimate-' + id + ']'));
        },
        get canChange() { return this.selected.every(row => row?.dataset.mutable === '1'); },
        get allActive() { return this.selected.every(row => row?.dataset.archived === '0'); },
        get allArchived() { return this.selected.every(row => row?.dataset.archived === '1'); }
    }"
    x-on:estimate-selection-cleared.window="checked = []"
    x-on:resize.window="if (columns) measureColumns()"
    x-on:estimate-filters-applied.window="showFilters = false; checked = []"
    x-bind:class="{ 'pb-36': checked.length }">
    <header class="flex flex-wrap items-center justify-between gap-3">
        <flux:heading size="xl" level="1">{{ __('Estimates') }}</flux:heading>
        <button type="button" wire:click="openNewEstimate" wire:target="openNewEstimate" wire:loading.attr="disabled" data-test="start-estimate" @disabled(! $this->canStart)
                @if (! $this->canStart) aria-describedby="estimate-start-help" @endif
                class="inline-flex min-h-11 items-center gap-2 rounded-lg bg-banana px-3 font-nav text-sm font-semibold text-ink shadow-xs hover:bg-banana/85 disabled:opacity-50 sm:px-4">
            <flux:icon.plus variant="micro" />{{ __('New Estimate') }}
        </button>
    </header>
    @if (! $this->canStart)
        <p id="estimate-start-help" class="pt-4 text-sm text-zinc-600">
            @if (! $this->location)
                {{ __('Choose a location to start a new estimate.') }}
            @else
                {{ __('To start a new estimate, you need a booked appointment you can manage.') }}
                <a href="{{ route('leads') }}" wire:navigate class="text-wall-teal underline">{{ __('View leads') }}</a>
            @endif
        </p>
    @endif

    <div class="min-w-0 py-4 text-sm">
        <nav aria-label="{{ __('Estimate views') }}" data-test="estimate-tabs" class="mb-4 grid grid-cols-4 gap-x-1 sm:flex sm:flex-wrap sm:gap-x-5 border-b border-zinc-200">
            @foreach ($this::TABS as $key => $label)
                <button type="button" wire:click="changeView('{{ $key }}')" aria-pressed="{{ explode(',', $status)[0] === $key ? 'true' : 'false' }}"
                    class="min-h-11 rounded-t-md max-sm:text-[13px] max-sm:aria-pressed:bg-wall-teal/5 border-b-2 border-transparent font-medium text-zinc-600 hover:text-wall-teal aria-pressed:border-wall-teal aria-pressed:font-semibold aria-pressed:text-wall-teal">{{ __($label) }}</button>
                @if ($key === 'mine')
                    <span class="my-3 hidden sm:block border-e border-zinc-400" aria-hidden="true"></span>
                @endif
            @endforeach
        </nav>

        <div class="mb-4 rounded-xl border border-zinc-200 bg-card p-3">
            <div class="flex items-center gap-3">
                <flux:icon.magnifying-glass class="ms-1 size-5 shrink-0 text-zinc-600" />
                <input type="search" wire:model.live.debounce.300ms="search" data-test="estimate-search" maxlength="160"
                    aria-label="{{ __('Search estimates') }}" title="{{ __('Search by client, ID, job address, or value') }}" placeholder="{{ __('Search estimates') }}" class="min-h-9 min-w-0 flex-1 text-base placeholder:text-ellipsis max-[23rem]:placeholder:text-sm">
                <button type="button" class="inline-flex min-h-10 items-center gap-2 rounded-lg border border-zinc-300 px-3 font-nav text-sm font-semibold hover:bg-zinc-100 aria-expanded:bg-wall-teal/10"
                        x-ref="filterButton" aria-controls="estimate-filters" x-on:click="showFilters = !showFilters" x-on:keydown.escape="showFilters = false"
                        x-bind:aria-expanded="showFilters" data-test="estimate-filter">
                    <svg aria-hidden="true" viewBox="0 0 20 20" class="size-5" fill="none" stroke="currentColor" stroke-width="1.5"><path d="M1 5h18M4 10h12M8 15h4" /></svg>
                    {{ __('Filter') }}
                </button>
            </div>
            <form id="estimate-filters" wire:submit="applyFilters" x-cloak x-show="showFilters"
                x-on:keydown.escape.prevent.stop="showFilters = false; $refs.filterButton.focus()"
                class="mt-4 grid min-w-0 grid-cols-1 gap-4 px-1 text-xs md:grid-cols-3">
                @include('partials.estimate-date-range')
                @include('partials.estimate-filter-choices', [
                    'field' => 'type', 'choices' => $this::types(), 'label' => __('Estimate Type'),
                    'placeholder' => __('Any estimate type'), 'query' => __('Search Types'),
                ])
                @include('partials.estimate-filter-choices', [
                    'field' => 'status', 'choices' => array_diff_key($this::STATUS_FILTERS, array_flip(['all', 'mine'])),
                    'label' => __('Estimate Status'), 'placeholder' => __('Any estimate status'),
                ])
                @include('partials.estimate-filter-choices', [
                    'field' => 'estimator', 'choices' => $this->estimators + [auth()->id() => auth()->user()->name], 'label' => __('Estimator'),
                    'placeholder' => __('Any estimator'), 'query' => __('Search Estimators'),
                ])
                <fieldset class="grid min-w-0 grid-cols-2 gap-2" x-on:focusout="
                    const input = $event.target;
                    if (/^\d{1,9}(\.\d{1,2})?$/.test(input.value)) {
                        const [dollars, cents] = input.value.split('.');
                        input.value = Number(dollars).toLocaleString('en-US') + (cents ? '.' + cents : '');
                        input.dispatchEvent(new Event('input', { bubbles: true }));
                    }
                ">
                    <legend class="mb-1">{{ __('Amount ($)') }}</legend>
                    <input wire:model="filters.minimum" class="h-[38px] min-w-0 rounded border border-(--quote-border) px-2 text-base placeholder:text-zinc-600" inputmode="decimal" aria-label="{{ __('Minimum amount') }}" placeholder="{{ __('Min') }}">
                    <input wire:model="filters.maximum" class="h-[38px] min-w-0 rounded border border-(--quote-border) px-2 text-base placeholder:text-zinc-600" inputmode="decimal" aria-label="{{ __('Maximum amount') }}" placeholder="{{ __('Max') }}">
                    <flux:error name="filters.minimum" /><flux:error name="filters.maximum" />
                </fieldset>
                @include('partials.estimate-filter-choices', [
                    'field' => 'archived', 'choices' => $this::ARCHIVES, 'label' => __('Archived'), 'placeholder' => __('Select'),
                ])
                <div class="col-span-full mt-[10px] flex items-center gap-4 text-base">
                    <button type="button" class="me-auto min-h-10 rounded px-1 hover:bg-zinc-100" wire:click="clearFilters" data-test="clear-filters">{{ __('Clear') }}</button>
                    <button type="button" wire:click="exportFiltered" wire:loading.attr="disabled" data-test="export-filtered">{{ __('Export') }}</button>
                    <button type="submit" class="h-[42px] rounded-lg bg-banana px-4 font-nav font-semibold text-ink hover:bg-banana/85">{{ __('Search') }}</button>
                </div>
            </form>
        </div>

        @if ($this->appliedFilters)
            <div x-show="!showFilters" class="mb-2 grid grid-cols-1 gap-x-10 gap-y-12 rounded-xl border border-zinc-200 bg-card px-5 pt-8 pb-10 text-xs sm:grid-cols-2 lg:grid-cols-4 lg:px-12">
                @foreach ($this->appliedFilters as $key => [$label, $chips])
                    <div wire:key="active-filter-{{ $key }}" class="min-w-0">
                        {{ $label }}
                        <div class="mt-2 flex flex-wrap gap-2">
                            @foreach ($chips as $choice => $value)
                                <button type="button" wire:click="removeFilter('{{ $key }}', '{{ $choice }}')" aria-label="{{ __('Remove :label filter for :value', ['label' => $label, 'value' => $value]) }}"
                                    class="flex h-[27px] min-w-0 flex-auto items-center justify-between gap-1 rounded bg-(--quote-pale) ps-2 hover:bg-zinc-200">
                                    <span class="truncate">{{ $value }}</span>
                                    <span class="grid size-[26px] shrink-0 place-items-center border-s border-zinc-200"><flux:icon.x-mark variant="micro" /></span>
                                </button>
                            @endforeach
                        </div>
                    </div>
                @endforeach
            </div>
        @endif

        <div class="estimate-results relative rounded-xl border border-zinc-200 bg-card">
            <div class="overflow-x-auto rounded-xl" tabindex="0" role="region" aria-label="{{ __('Estimates table') }}">
                <table class="estimate-list w-full text-start text-sm tabular-nums">
                    <thead class="border-b border-zinc-200 bg-zinc-100 text-zinc-700">
                        <tr>
                            <th scope="col" class="w-[52px]">
                                <span class="sr-only">{{ __('Selection') }}</span>
                                <div class="estimate-card-sort">
                                    <flux:dropdown position="bottom" align="start">
                                        <button type="button" class="inline-flex min-h-11 items-center gap-1 rounded-md px-2 font-medium hover:bg-zinc-100" data-test="estimate-sort"
                                                aria-label="{{ __('Sort by :field, :direction', ['field' => __($this::COLUMNS[$sort]), 'direction' => $direction === 'asc' ? __('ascending') : __('descending')]) }}">
                                            {{ __('Sort') }} · {{ __($this::COLUMNS[$sort]) }}
                                            <flux:icon.chevron-down variant="micro" :class="$direction === 'asc' ? 'rotate-180' : ''" />
                                        </button>
                                        <flux:menu>
                                            @foreach ($this::SORTS as $key)
                                                <flux:menu.item wire:key="sort-{{ $key }}" wire:click="orderBy('{{ $key }}')" class="min-h-11">
                                                    {{ __($this::COLUMNS[$key]) }}
                                                    @if ($sort === $key)
                                                        <flux:icon.check variant="micro" class="ms-auto text-wall-teal" />
                                                    @endif
                                                </flux:menu.item>
                                            @endforeach
                                        </flux:menu>
                                    </flux:dropdown>
                                </div>
                            </th>
                            @foreach ($this::COLUMNS as $column => $label)
                                <th scope="col" x-show="!hidden.includes('{{ $column }}')"
                                    aria-sort="{{ $sort === $column ? ($direction === 'asc' ? 'ascending' : 'descending') : 'none' }}"
                                    @class(['h-12 px-3 text-start text-sm font-semibold whitespace-nowrap', 'text-end!' => $column === 'value',
                                        'w-[5.25%]' => $column === 'id', 'w-[13.5%]' => $column === 'created_at',
                                        'w-[8%]' => $column === 'estimate_type', 'w-[17%]' => $column === 'contact', 'w-[19.5%]' => $column === 'location'])>
                                    @if (! in_array($column, $this::SORTS, true))
                                        {{ __($label) }}
                                    @else
                                        <button type="button" @class(['inline-flex min-h-10 items-center gap-1', 'flex-row-reverse' => $column === 'value']) wire:click="orderBy('{{ $column }}')">
                                            {{ __($label) }}
                                            @if ($sort === $column)
                                                <flux:icon.chevron-down variant="mini" :class="$direction === 'asc' ? 'rotate-180' : ''" />
                                            @endif
                                        </button>
                                    @endif
                                </th>
                            @endforeach
                            <th scope="col" class="w-12 px-3">
                                <button type="button" data-test="estimate-columns" aria-label="{{ __('Columns') }}" class="flex min-h-10 items-center gap-1 px-3 aria-expanded:text-(--quote-blue)"
                                        x-ref="columnButton" x-on:click="toggleColumns()" x-bind:aria-expanded="columns">
                                    <flux:icon.view-columns variant="mini" /><span class="estimate-card-label">{{ __('Columns') }}</span><flux:icon.chevron-down variant="micro" />
                                </button>
                            </th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-zinc-200">
                        @forelse ($this->entries as $row)
                            @php
                                $estimate = $row['estimate'];
                                $state = $row['state'];
                                $archivedRow = $estimate->archived_at !== null;
                                $canManage = $estimate->options->count() === 1 && auth()->user()->can('manageProposals', $estimate->lead);
                                $mutable = $canManage && ! $estimate->quickbooks_tax_at && ! in_array($estimate->id, $this->linkedEstimates, true);
                                $extra = EstimateDirectoryExport::columns($estimate);
                                $href = $archivedRow ? route('leads.show', $estimate->lead_id) : route('leads.estimate', ['lead' => $estimate->lead_id, 'estimate' => $estimate->id, ...$this->returnFilters()]);
                            @endphp
                            <tr wire:key="estimate-{{ $estimate->id }}" data-test="estimate-{{ $estimate->id }}" class="cursor-pointer hover:bg-wall-teal/5 [&>td]:px-3 [&>td]:py-4 [&>td]:leading-[22px]"
                                x-on:click="if (!$event.target.closest('a, button, input, label')) $refs.link{{ $estimate->id }}.click()">
                                <td class="entry-select" x-on:click.stop>
                                    <label class="flex size-9 cursor-pointer items-center justify-center rounded-full hover:bg-zinc-100">
                                        <input type="checkbox" x-model="checked" value="{{ $estimate->id }}" data-test="select-estimate-{{ $estimate->id }}"
                                            data-archived="{{ (int) $archivedRow }}" data-mutable="{{ (int) $mutable }}"
                                            aria-label="{{ __('Select estimate #:id', ['id' => $estimate->id]) }}"
                                            class="size-[18px] cursor-pointer appearance-none rounded-sm border border-zinc-400 bg-white checked:bg-(--quote-blue) checked:before:block checked:before:ms-1.5 checked:before:mt-0.5 checked:before:h-3 checked:before:w-1.5 checked:before:rotate-45 checked:before:border-e-2 checked:before:border-b-2 checked:before:border-white">
                                    </label>
                                </td>
                                <td class="entry-number" x-show="!hidden.includes('id')"><span class="estimate-card-label">#</span>{{ $estimate->id }}</td>
                                <td x-show="!hidden.includes('contact')" class="entry-contact min-w-36 wrap-anywhere">
                                    @if ($archivedRow && $mutable)
                                        <button type="button" x-ref="link{{ $estimate->id }}" wire:click="reviewBulk([{{ $estimate->id }}], 'edit')" class="text-start hover:underline">
                                            {{ $estimate->recipientName() ?? __('Estimate #:id', ['id' => $estimate->id]) }}
                                        </button>
                                    @else
                                        <a href="{{ $href }}" x-ref="link{{ $estimate->id }}" wire:navigate class="font-semibold text-wall-teal underline-offset-4 hover:underline">
                                            {{ $estimate->recipientName() ?? __('Estimate #:id', ['id' => $estimate->id]) }}
                                        </a>
                                    @endif
                                </td>
                                <td class="entry-status" x-show="!hidden.includes('status')">
                                    <span @class(['flex items-center gap-2 before:size-2 before:shrink-0 before:rounded-full before:bg-current',
                                        'text-zinc-600' => in_array($state, ['draft', 'pending'], true),
                                        'opacity-75 before:hidden' => $archivedRow,
                                        'text-sky-700' => $state === 'viewed',
                                        'text-teal-700' => $state === 'accepted',
                                        'text-amber-800' => $state === 'sent',
                                        'text-rose-700' => $state === 'declined',
                                    ])>
                                        @if ($archivedRow)
                                            <flux:icon.archive-box variant="micro" class="size-3" /><span class="sr-only">{{ __('Archived') }}</span>
                                        @endif
                                        {{ __($this::TABS[$state]) }}
                                    </span>
                                </td>
                                <td x-cloak x-show="!hidden.includes('archived')"><span class="entry-label">{{ __($this::COLUMNS['archived']) }}</span>{{ $archivedRow ? __('Yes') : __('No') }}</td>
                                <td x-show="!hidden.includes('created_at')" class="whitespace-nowrap"><span class="entry-label">{{ __('Created') }}</span>{{ $estimate->created_at?->timezone(config('app.display_timezone'))->format('m/d/Y') }}</td>
                                <td x-cloak x-show="!hidden.includes('accepted_at')"><span class="entry-label">{{ __($this::COLUMNS['accepted_at']) }}</span>{{ $state === 'accepted' ? $estimate->proposal?->result_at?->timezone(config('app.display_timezone'))->format('m/d/Y') : '' }}</td>
                                <td x-show="!hidden.includes('estimate_type')">{{ $estimate->estimate_type === EstimateType::ResidentialInterior ? __('Interior') : __('Exterior') }}</td>
                                <td x-cloak x-show="!hidden.includes('phone')"><span class="entry-label">{{ __($this::COLUMNS['phone']) }}</span>{{ $estimate->lead->displayPhone() }}</td>
                                <td x-show="!hidden.includes('location')"><span class="entry-label">{{ __($this::COLUMNS['location']) }}</span>{{ $estimate->location->name }}</td>
                                <td x-cloak x-show="!hidden.includes('job')"><span class="entry-label">{{ __($this::COLUMNS['job']) }}</span>{{ $extra['job'] }}</td>
                                <td x-show="!hidden.includes('created_by_name')"><span class="entry-label">{{ __($this::COLUMNS['created_by_name']) }}</span>{{ $estimate->created_by_name }}</td>
                                @foreach (['hours', 'added', 'additional', 'balance', 'paid'] as $field)
                                    <td x-cloak x-show="!hidden.includes('{{ $field }}')" class="text-end tabular-nums"><span class="entry-label">{{ __($this::COLUMNS[$field]) }}</span>{{ $extra[$field] }}</td>
                                @endforeach
                                <td x-show="!hidden.includes('value')" class="entry-value text-end tabular-nums">
                                    {{ Money::format($row['value'], showCents: true) }}
                                </td>
                                <td class="entry-actions text-end" x-on:click.stop>
                                    <flux:dropdown position="bottom" align="start" gap="-8">
                                        <button type="button" data-test="row-actions-{{ $estimate->id }}" aria-label="{{ __('Estimate #:id actions', ['id' => $estimate->id]) }}" class="-my-2 inline-flex size-11 rounded-md hover:bg-wall-teal/10 items-center justify-center align-middle"><flux:icon.ellipsis-horizontal /></button>
                                        <flux:menu class="estimate-row-menu min-w-[136px]! rounded! px-0! py-2!"
                                                   x-on:focus.self="$el.querySelector('[data-flux-menu-item]')?.focus({ preventScroll: true })">
                                            @if ($archivedRow)
                                                @if ($mutable)
                                                    <flux:menu.item icon="pencil" wire:click="reviewBulk([{{ $estimate->id }}], 'edit')">{{ __('Edit') }}</flux:menu.item>
                                                    <flux:menu.item icon="document-duplicate" wire:click="reviewBulk([{{ $estimate->id }}], 'duplicate')">{{ __('Duplicate') }}</flux:menu.item>
                                                    <flux:menu.item icon="arrow-up-tray" wire:click="reviewBulk([{{ $estimate->id }}], 'unarchive')">{{ __('Unarchive') }}</flux:menu.item>
                                                    <flux:menu.item icon="trash" wire:click="reviewBulk([{{ $estimate->id }}], 'delete')">{{ __('Delete') }}</flux:menu.item>
                                                @else
                                                    <flux:menu.item :href="$href" icon="user" wire:navigate>{{ __('Open Lead') }}</flux:menu.item>
                                                @endif
                                            @elseif (! $estimate->isSettled() && $canManage)
                                                <flux:menu.item :href="$href" icon="pencil" wire:navigate>{{ __('Edit') }}</flux:menu.item>
                                                <flux:menu.item icon="document-duplicate" wire:click="reviewDraft({{ $estimate->id }}, 'duplicate')">{{ __('Duplicate') }}</flux:menu.item>
                                                @if ($mutable)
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
                            <tr><td colspan="{{ count($this::COLUMNS) + 2 }}" class="h-[100px] text-center text-base text-zinc-600">{{ __('No estimates found.') }}</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            <div x-cloak x-show="columns" x-trap="columns" x-on:keydown.escape.stop="columns = false"
                    x-on:click.outside="if (!$refs.columnButton.contains($event.target)) columns = false"
                    x-bind:class="columnRoom >= 260 ? 'absolute end-6 top-14' : 'fixed end-4 top-1/2 -translate-y-1/2'"
                    class="z-40 flex w-[min(250px,calc(100vw-60px))] flex-col rounded border border-zinc-200 bg-white text-base shadow-md"
                    x-bind:style="{ maxHeight: columnRoom >= 260 ? columnRoom + 'px' : '90dvh' }">
                <div x-ref="columnList" class="min-h-0 max-h-[385px] space-y-1.5 overflow-y-auto overscroll-contain px-4 pb-1 [scrollbar-gutter:stable] [scrollbar-width:thin]">
                    @foreach ($this::COLUMNS as $key => $label)
                        <button type="button" class="flex h-9 w-full items-center justify-between rounded px-3 hover:bg-zinc-100 aria-pressed:bg-zinc-100"
                                x-bind:aria-pressed="!pending.includes('{{ $key }}')" x-on:click="pending = pending.includes('{{ $key }}') ? pending.filter(c => c !== '{{ $key }}') : [...pending, '{{ $key }}']">
                            {{ __($label) }}
                            <span x-show="!pending.includes('{{ $key }}')"><flux:icon.check-circle variant="mini" /></span>
                            <span x-show="pending.includes('{{ $key }}')" class="me-0.5 size-4 rounded-full border-2 border-current"></span>
                        </button>
                    @endforeach
                </div>
                <div class="flex shrink-0 justify-between border-t border-zinc-200 px-5 py-3.5 text-sm font-medium">
                    <button type="button" x-on:click="columns = false">{{ __('Cancel') }}</button>
                    <button type="button" class="h-[38px] rounded-lg bg-banana px-4 font-nav font-semibold text-ink hover:bg-banana/85 disabled:opacity-50"
                            x-bind:disabled="pending.length === {{ count($this::COLUMNS) }}" x-on:click="hidden = [...pending]; columns = false">{{ __('Done') }}</button>
                </div>
            </div>
            @if ($this->entries->isNotEmpty() || $this->entries->hasPages())
                <div class="flex h-12 items-center justify-center gap-6 border-t border-zinc-200 text-(--quote-muted)">
                    <button type="button" wire:click="previousPage" aria-label="{{ __('Previous page') }}" class="disabled:opacity-40" @disabled($this->entries->onFirstPage())><flux:icon.chevron-left variant="micro" /></button>
                    {{ $this->entries->hasMorePages() ? __('Page :page', ['page' => $this->entries->currentPage()]) : __('Page :page of :page', ['page' => $this->entries->currentPage()]) }}
                    <button type="button" wire:click="nextPage" aria-label="{{ __('Next page') }}" class="disabled:opacity-40" @disabled(! $this->entries->hasMorePages())><flux:icon.chevron-right variant="micro" /></button>
                </div>
            @endif
        </div>
    </div>

    @include('partials.estimate-selection')
    @include('partials.estimate-draft-review', [
        'draftId' => $draftReview['estimate'] ?? null,
        'copySource' => ($draftReview['action'] ?? null) === 'duplicate'
            ? ($this->entries->getCollection()->firstWhere('estimate.id', $draftReview['estimate'])['estimate'] ?? null)
            : null,
    ])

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
                            <span class="text-sm text-zinc-600">{{ $lead->property?->address }}</span>
                            <span class="text-sm text-zinc-600">{{ $lead->appointments->first()?->starts_at->timezone(config('app.display_timezone'))->format('M j, Y g:i a') }}</span>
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
