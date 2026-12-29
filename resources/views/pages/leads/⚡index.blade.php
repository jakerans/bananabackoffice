<?php

use App\Enums\LeadStatus;
use App\Enums\Permission;
use App\Enums\Role;
use App\Models\Lead;
use App\Models\LeadSource;
use App\Support\Access\CurrentLocation;
use App\Support\Access\LocationContext;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

return new #[Title('Leads')] class extends Component {
    use WithPagination;

    /** The Leads this person has to act on now, at every location they can see. */
    public const string MINE = 'mine';

    /** Leads in Nurture, by the date they are to be followed up. */
    public const string FOLLOW_UPS = 'follow-ups';

    /** Leads at the current location that nobody is responsible for yet. */
    public const string UNASSIGNED = 'unassigned';

    /** Every Lead at the current location. */
    public const string ALL = 'all';

    /** Leads received centrally and not yet sent to a location. */
    public const string UNROUTED = 'unrouted';

    /** Empty means "the view this person normally starts on". */
    #[Url]
    public string $view = '';

    #[Url]
    public string $search = '';

    #[Url]
    public string $status = '';

    #[Url]
    public string $source = '';

    #[Url]
    public string $sort = '';

    /**
     * Mount the component.
     */
    public function mount(): void
    {
        $this->authorize(Permission::ViewLeads);
    }

    /**
     * The location the staff member is working in. It chooses which Leads are
     * listed; it never decides which Leads they are allowed to see.
     */
    #[Computed]
    public function context(): ?LocationContext
    {
        return app(CurrentLocation::class)->context(Auth::user());
    }

    #[Computed]
    public function canSeeUnrouted(): bool
    {
        return Auth::user()->hasPermissionAcrossAllLocations(Permission::ViewUnroutedLeads);
    }

    /**
     * Whether this person hands out Leads in the current location. Only they get
     * the Unassigned queue: it is for distributing work, not for picking it up.
     */
    #[Computed]
    public function canDistribute(): bool
    {
        return $this->context !== null && Auth::user()->hasPermissionIn(Permission::AssignLeads, $this->context);
    }

    /**
     * The views this person may use, in the order they are shown.
     *
     * @return list<string>
     */
    #[Computed]
    public function views(): array
    {
        return array_values(array_filter([
            self::ALL,
            self::MINE,
            self::FOLLOW_UPS,
            $this->canDistribute ? self::UNASSIGNED : null,
            $this->canSeeUnrouted ? self::UNROUTED : null,
        ]));
    }

    /**
     * The view being shown. Asking for one this person may not use shows the
     * one they normally start on, which depends on the job they do.
     */
    #[Computed]
    public function currentView(): string
    {
        if (in_array($this->view, $this->views, true)) {
            return $this->view;
        }

        $user = Auth::user();

        return match (true) {
            $user->holdsRole(Role::Owner), $user->holdsRole(Role::Leadership) => self::ALL,
            $this->canSeeUnrouted => self::UNROUTED,
            $this->canDistribute => self::UNASSIGNED,
            default => self::MINE,
        };
    }

    /**
     * Open leads in each view matching the current search and source.
     *
     * @return array<string, int>
     */
    #[Computed]
    public function counts(): array
    {
        $visible = $this->filteredLeads();

        return [
            self::ALL => $this->atCurrentLocation(clone $visible)->active()->count(),
            self::MINE => (clone $visible)->where('assigned_user_id', Auth::id())->actionable()->count(),
            self::FOLLOW_UPS => $this->followUps(clone $visible)->count(),
            self::UNASSIGNED => $this->canDistribute ? $this->atCurrentLocation(clone $visible)->unassigned()->active()->count() : 0,
            self::UNROUTED => $this->canSeeUnrouted ? (clone $visible)->unrouted()->active()->count() : 0,
        ];
    }

    /** @return Collection<int, LeadSource> */
    #[Computed]
    public function sources(): Collection
    {
        return LeadSource::query()
            ->active()
            ->orWhereIn('id', Lead::query()->visibleTo(Auth::user())->select('lead_source_id'))
            ->ordered()
            ->get(['id', 'name']);
    }

    /** @return Builder<Lead> */
    private function filteredLeads(): Builder
    {
        $query = Lead::query()->visibleTo(Auth::user());
        $this->applySearch($query);

        if (ctype_digit($this->source) && $this->sources->contains((int) $this->source)) {
            $query->where('lead_source_id', (int) $this->source);
        }

        return $query;
    }

    /**
     * @return LengthAwarePaginator<int, Lead>
     */
    #[Computed]
    public function leads(): LengthAwarePaginator
    {
        $user = Auth::user();

        // Always start from what the person is allowed to see, whatever is selected.
        $query = $this->filteredLeads()->with(['channel', 'leadSource', 'location', 'services', 'projectSize', 'assignee', 'disqualificationReason']);

        match ($this->currentView) {
            // Their own work wherever it is, whatever location is selected: oldest first.
            // A follow-up joins it once its date arrives, and not before.
            self::MINE => $query->where('assigned_user_id', $user->id)->actionable()->orderBy('received_at')->orderBy('id'),
            // Soonest, and so most overdue, first.
            self::FOLLOW_UPS => $this->followUps($query)->orderBy('follow_up_on')->orderBy('id'),
            // Longest at this location without anyone responsible first.
            self::UNASSIGNED => $this->atCurrentLocation($query)->unassigned()->active()->orderBy('routed_at')->orderBy('id'),
            self::UNROUTED => $query->unrouted()->orderBy('received_at')->orderBy('id'),
            default => $this->atCurrentLocation($query)->orderByDesc('received_at')->orderByDesc('id'),
        };

        if ($this->currentView !== self::FOLLOW_UPS) {
            // Disqualified Leads are closed. They are listed only when asked for by status.
            LeadStatus::tryFrom($this->status) !== null
                ? $query->where('status', $this->status)
                : $query->active();
        }

        if (in_array($this->sort, ['asc', 'desc'], true)) {
            $query->reorder()->orderBy(DB::raw('lower(coalesce(inquiry_name, inquiry_business_name))'), $this->sort)->orderBy('id');
        }

        return $query->paginate(25);
    }

    /** @return array<string, string|int> */
    #[Computed]
    public function listContext(): array
    {
        return array_filter([
            'from' => 'leads',
            'view' => $this->currentView,
            'status' => $this->status,
            'search' => $this->search,
            'source' => $this->source,
            'sort' => $this->sort,
            'page' => $this->leads->currentPage() > 1 ? $this->leads->currentPage() : '',
        ], fn (string|int $value): bool => $value !== '');
    }

    /**
     * Whether the table needs its Location column: not when every Lead listed
     * is at the one Location being viewed, which the heading already names.
     */
    #[Computed]
    public function showsLocation(): bool
    {
        $location = $this->context?->location;

        return $location === null || collect($this->leads->items())->contains(fn (Lead $lead): bool => $lead->location_id !== $location->id);
    }

    public function show(string $view): void
    {
        $this->view = in_array($view, $this->views, true) ? $view : '';

        unset($this->currentView, $this->leads);

        $this->resetPage();
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function updatedStatus(): void
    {
        $this->resetPage();
    }

    public function updatedSource(): void
    {
        $this->resetPage();
    }

    public function sortByName(): void
    {
        $this->sort = match ($this->sort) {
            'asc' => 'desc',
            'desc' => '',
            default => 'asc',
        };

        $this->resetPage();
    }

    public function viewLabel(string $view): string
    {
        return match ($view) {
            self::MINE => __('Assigned to me'),
            self::FOLLOW_UPS => __('Follow-ups'),
            self::UNASSIGNED => __('Unassigned'),
            self::UNROUTED => __('Unrouted'),
            default => __('All leads'),
        };
    }

    /** A stage-level cue. The full workspace checks the individual visit, estimate and permissions. */
    protected function nextAction(Lead $lead): string
    {
        if ($lead->isActive() && $lead->isUnrouted()) {
            return __('Choose location');
        }

        return match ($lead->status) {
            LeadStatus::New => __('Start working'),
            LeadStatus::Working => __('Finish qualification'),
            LeadStatus::Qualified => __('Review booking'),
            LeadStatus::AppointmentBooked => __('Review visit'),
            LeadStatus::AppointmentCancelled => __('Rebook visit'),
            LeadStatus::AppointmentRun => __('Review estimates'),
            LeadStatus::Nurture => __('Follow up'),
            LeadStatus::Sold => __('Review sale'),
            LeadStatus::Lost, LeadStatus::Disqualified => __('View outcome'),
        };
    }

    /**
     * Limit a query to the Leads in Nurture this person follows: their own
     * wherever they are; for someone who hands out Leads in the location being
     * worked in, every one there, with or without an assignee; and for someone
     * who may see unrouted Leads, those too.
     *
     * A move or a return to central clears the assignee, so a Nurture Lead can
     * have nobody on it. It must stay in front of the people who can hand it out.
     *
     * @param  Builder<Lead>  $query
     * @return Builder<Lead>
     */
    private function followUps(Builder $query): Builder
    {
        return $query
            ->where('status', LeadStatus::Nurture)
            ->where(function (Builder $query): void {
                $query->where('assigned_user_id', Auth::id());

                if ($this->canDistribute) {
                    $query->orWhere(fn (Builder $here) => $this->atCurrentLocation($here));
                }

                if ($this->canSeeUnrouted) {
                    $query->orWhereNull('location_id');
                }
            });
    }

    /**
     * Limit a query to the routed Leads of the location being worked in.
     *
     * @param  Builder<Lead>  $query
     * @return Builder<Lead>
     */
    private function atCurrentLocation(Builder $query): Builder
    {
        $context = $this->context;

        return match (true) {
            $context?->location !== null => $query->where('location_id', $context->location->id),
            // "All Locations" shows only what a company-wide grant allows.
            $context?->isAllLocations === true && Auth::user()->hasPermissionAcrossAllLocations(Permission::ViewLeads) => $query->whereNotNull('location_id'),
            default => $query->whereRaw('1 = 0'),
        };
    }

    /**
     * Match the search against the name, business, email and phone that were given.
     *
     * @param  Builder<Lead>  $query
     */
    private function applySearch(Builder $query): void
    {
        $term = trim($this->search);

        if ($term === '') {
            return;
        }

        $like = '%'.addcslashes(mb_strtolower($term), '%_\\').'%';
        $digits = preg_replace('/\D+/', '', $term);

        $query->where(function (Builder $query) use ($like, $digits): void {
            $query
                ->whereRaw('lower(inquiry_name) like ?', [$like])
                ->orWhereRaw('lower(inquiry_business_name) like ?', [$like])
                ->orWhere('inquiry_email_normalized', 'like', $like);

            if (strlen((string) $digits) >= 3) {
                $query->orWhere('inquiry_phone_normalized', 'like', '%'.$digits.'%');
            }
        });
    }
}; ?>

<section class="mx-auto flex w-full max-w-7xl flex-col gap-5">
    <div class="flex flex-wrap items-center justify-between gap-3">
        <div class="min-w-0 flex-1 basis-60">
            <h1 class="font-nav text-2xl font-bold tracking-tight text-ink sm:text-3xl">{{ __('Leads') }}</h1>
            <p class="mt-1 text-sm text-zinc-600" data-test="leads-scope">
                @switch($this->currentView)
                    @case($this::MINE)
                        {{ __('Leads waiting on you, at every location you work in. Follow-ups appear when due.') }}
                        @break
                    @case($this::FOLLOW_UPS)
                        @if ($this->canDistribute && $this->canSeeUnrouted)
                            {{ __('Deferred follow-ups for :location, unrouted leads and your own leads anywhere.', ['location' => $this->context?->label()]) }}
                        @elseif ($this->canDistribute)
                            {{ __('Deferred follow-ups for :location and your own leads anywhere.', ['location' => $this->context?->label()]) }}
                        @else
                            {{ __('Your leads with a deferred follow-up.') }}
                        @endif
                        @break
                    @case($this::UNASSIGNED)
                        {{ __('Leads for :location that nobody is responsible for yet.', ['location' => $this->context?->label()]) }}
                        @break
                    @case($this::UNROUTED)
                        {{ __('Received centrally and not yet sent to a location.') }}
                        @break
                    @default
                        @if ($this->context !== null)
                            {{ __('Inquiries for :location.', ['location' => $this->context->label()]) }}
                        @endif
                @endswitch
            </p>
        </div>

        @can('create', Lead::class)
            <div class="flex flex-wrap items-center gap-3">
                @can(Permission::ViewAccounts)
                    <flux:link :href="route('customers', ['intake' => 1])" wire:navigate class="text-sm">{{ __('Find a returning customer') }}</flux:link>
                @endcan
                <flux:button variant="primary" icon="plus" :href="route('leads.create')" wire:navigate data-test="new-lead-button">
                    {{ __('New lead') }}
                </flux:button>
            </div>
        @endcan
    </div>

    <nav aria-label="{{ __('Lead views') }}" class="grid grid-cols-2 gap-y-3 overflow-hidden rounded-xl border border-zinc-200 bg-card py-4 shadow-sm sm:flex sm:divide-x sm:divide-zinc-200">
        @foreach ($this->views as $option)
            <button
                type="button"
                wire:click="show('{{ $option }}')"
                wire:key="view-{{ $option }}"
                aria-label="{{ $this->viewLabel($option) }} ({{ $this->counts[$option] }})"
                @if ($this->currentView === $option) aria-current="page" @endif
                data-test="{{ $option }}-tab"
                class="relative min-w-0 flex-1 px-4 text-start text-sm text-zinc-600 hover:bg-cream focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-wall-teal aria-[current=page]:font-semibold aria-[current=page]:text-ink aria-[current=page]:before:absolute aria-[current=page]:before:inset-y-0 aria-[current=page]:before:start-0 aria-[current=page]:before:w-1 aria-[current=page]:before:bg-banana"
            >
                {{ $this->viewLabel($option) }}
                <span class="block text-2xl font-semibold tabular-nums text-ink">{{ $this->counts[$option] }}</span>
            </button>
        @endforeach
    </nav>

    <div class="overflow-hidden rounded-xl border border-zinc-200 bg-card shadow-sm">
        <div class="flex flex-wrap items-center gap-2 border-b border-zinc-200 p-4">
            <div class="w-full sm:min-w-48 sm:flex-1">
                <flux:input
                    wire:model.live.debounce.300ms="search"
                    type="search"
                    icon="magnifying-glass"
                    :aria-label="__('Search leads by name, business, phone or email')"
                    :placeholder="__('Search leads')"
                    autocomplete="off"
                    clearable
                />
            </div>
            @if ($this->currentView !== $this::FOLLOW_UPS)
                <div class="min-w-0 flex-1 sm:max-w-44">
                    <flux:select wire:model.live="status" :aria-label="__('Status')" data-test="status-filter">
                        <flux:select.option value="">{{ __('Open leads') }}</flux:select.option>
                        @foreach (LeadStatus::cases() as $option)
                            <flux:select.option :value="$option->value">{{ $option->label() }}</flux:select.option>
                        @endforeach
                    </flux:select>
                </div>
            @endif
            <div class="min-w-0 flex-1 sm:max-w-40">
                <flux:select wire:model.live="source" :aria-label="__('Source')" data-test="source-filter">
                    <flux:select.option value="">{{ __('All sources') }}</flux:select.option>
                    @foreach ($this->sources as $option)
                        <flux:select.option :value="$option->id">{{ $option->name }}</flux:select.option>
                    @endforeach
                </flux:select>
            </div>
            <flux:button
                wire:click="sortByName"
                :icon="match ($sort) { 'asc' => 'arrow-up', 'desc' => 'arrow-down', default => 'arrows-up-down' }"
                class="lg:hidden!"
                :aria-label="match ($sort) { 'asc' => __('Sort leads Z to A'), 'desc' => __('Restore queue order'), default => __('Sort leads A to Z') }"
            />
        </div>

        @if ($this->leads->isEmpty())
            <div class="flex flex-col items-center gap-3 px-6 py-12 text-center" data-test="no-leads">
                <x-app-logo-icon class="h-12 w-auto" />
                <flux:heading size="lg">{{ __('No leads here') }}</flux:heading>
                <flux:text class="max-w-md">
                    @if ($this->leads->currentPage() > 1)
                        <flux:button wire:click="resetPage">{{ __('Back to first page') }}</flux:button>
                    @elseif (trim($search) !== '' || ($status !== '' && $this->currentView !== $this::FOLLOW_UPS) || $source !== '')
                        {{ __('Nothing matches that search. Try fewer words or clear the filters. Disqualified leads are listed only when that status is chosen.') }}
                    @elseif ($this->currentView === $this::FOLLOW_UPS)
                        {{ __('No deferred follow-ups here.') }}
                    @elseif ($this->currentView === $this::UNROUTED)
                        {{ __('Every lead received centrally has been sent to a location.') }}
                    @elseif ($this->currentView === $this::MINE)
                        {{ __('Nothing is waiting on you right now.') }}
                    @elseif ($this->currentView === $this::UNASSIGNED)
                        {{ __('Every lead here has someone responsible for it.') }}
                    @else
                        {{ __('Inquiries appear here as soon as they are recorded.') }}
                    @endif
                </flux:text>
            </div>
        @else
            <flux:table class="w-full whitespace-normal! wrap-anywhere max-lg:block">
                <flux:table.columns class="bg-ink/[0.035] max-lg:sr-only [&_th]:py-2! [&_th]:text-xs! [&_th]:text-zinc-600!">
                    <flux:table.column class="w-1/4 ps-4!" :aria-sort="match ($sort) { 'asc' => 'ascending', 'desc' => 'descending', default => 'none' }">
                        <button type="button" wire:click="sortByName" class="flex items-center gap-1 hover:text-ink focus-visible:outline-wall-teal max-lg:hidden">
                            {{ __('Lead') }}
                            <flux:icon :name="match ($sort) { 'asc' => 'arrow-up', 'desc' => 'arrow-down', default => 'arrows-up-down' }" variant="micro" />
                        </button>
                    </flux:table.column>
                    <flux:table.column>{{ __('Project') }}</flux:table.column>
                    <flux:table.column>{{ __('Source') }}</flux:table.column>
                    @if ($this->showsLocation)
                        <flux:table.column data-test="location-column">{{ __('Location') }}</flux:table.column>
                    @endif
                    <flux:table.column>{{ __('Status') }}</flux:table.column>
                    <flux:table.column>{{ __('Next action') }}</flux:table.column>
                    <flux:table.column class="w-9"><span class="sr-only">{{ __('Open lead') }}</span></flux:table.column>
                </flux:table.columns>

                <flux:table.rows class="max-lg:block max-lg:divide-y max-lg:divide-zinc-200">
                    @foreach ($this->leads as $lead)
                        <flux:table.row
                            :key="'row-'.$lead->id"
                            class="group relative hover:bg-cream focus-within:bg-cream max-lg:grid max-lg:grid-cols-2 max-lg:gap-3 max-lg:p-4 max-lg:[&_td]:border-0! max-lg:[&_td]:p-0! [&_td]:text-ink!"
                        >
                            <flux:table.cell class="ps-4! max-lg:col-span-2 max-lg:pe-8!">
                                <div class="flex items-center gap-2.5">
                                    <flux:avatar size="sm" circle :name="$lead->displayName()" color="auto" class="text-xs" aria-hidden="true" />
                                    <div class="min-w-0">
                                        <a
                                            href="{{ route('leads.show', ['lead' => $lead, ...$this->listContext]) }}"
                                            wire:navigate
                                            class="font-semibold after:absolute after:inset-0 group-hover:text-wall-teal focus-visible:outline-none focus-visible:after:outline-2 focus-visible:after:-outline-offset-2 focus-visible:after:outline-wall-teal"
                                        >
                                            {{ $lead->displayName() ?? __('No name given') }}
                                        </a>
                                        @if ($lead->inquiry_name !== null && $lead->inquiry_business_name !== null)
                                            <div class="text-xs text-zinc-600">{{ $lead->inquiry_business_name }}</div>
                                        @endif
                                        @if ($lead->inquiry_phone !== null)
                                            <div><a href="tel:{{ $lead->inquiry_phone_normalized ?? $lead->inquiry_phone }}" class="relative text-xs tabular-nums text-zinc-600 hover:text-wall-teal hover:underline max-lg:inline-block max-lg:py-1 max-lg:text-sm max-lg:text-wall-teal">{{ $lead->displayPhone() }}</a></div>
                                        @endif
                                        @if ($lead->inquiry_email)
                                            <div class="text-xs text-zinc-600">{{ $lead->inquiry_email }}</div>
                                        @endif
                                    </div>
                                </div>
                            </flux:table.cell>

                            <flux:table.cell>
                                <div>
                                    {{ $lead->primaryService()?->name ?? __('No service') }}
                                    @if ($lead->services->count() > 1)
                                        <span class="text-xs text-zinc-600">+{{ $lead->services->count() - 1 }}</span>
                                    @endif
                                </div>
                                <div class="text-xs text-zinc-600">{{ $lead->projectSize?->name ?? __('Not classified') }}</div>
                            </flux:table.cell>

                            <flux:table.cell>
                                <div>{{ $lead->leadSource->name }}</div>
                                <div class="text-xs text-zinc-600">{{ $lead->channel->name }}</div>
                            </flux:table.cell>

                            @if ($this->showsLocation)
                                <flux:table.cell class="max-lg:col-span-2">
                                    <span class="lg:hidden">{{ __('Location') }} · </span>{{ $lead->location?->name ?? __('Unrouted') }}
                                </flux:table.cell>
                            @endif

                            <flux:table.cell>
                                <x-lead-status :status="$lead->status" pill />
                                <div class="mt-1 text-xs text-zinc-600">
                                    {{ $lead->assignee?->name ?? __('Unassigned') }}
                                    @if (! $lead->assignee && $lead->routed_at !== null)
                                        <div>{{ __('Routed') }} <x-local-time :at="$lead->routed_at" relative /></div>
                                    @endif
                                </div>
                            </flux:table.cell>

                            <flux:table.cell>
                                @if ($lead->isUnrouted() || $lead->status !== LeadStatus::Nurture || ! $lead->follow_up_on)
                                    <div>{{ $this->nextAction($lead) }}</div>
                                @endif
                                <x-lead-follow-up :lead="$lead" />
                                <div class="text-xs tabular-nums text-zinc-600">{{ __('Received') }} <x-local-time :at="$lead->received_at" relative /></div>
                            </flux:table.cell>

                            <flux:table.cell class="pointer-events-none pe-4! max-lg:absolute max-lg:end-4 max-lg:top-5">
                                <flux:icon.chevron-right variant="micro" class="text-zinc-500 group-hover:text-ink" />
                            </flux:table.cell>
                        </flux:table.row>
                    @endforeach
                </flux:table.rows>
            </flux:table>
            <flux:pagination :paginator="$this->leads" class="border-zinc-200! p-4" />
        @endif
    </div>
</section>
