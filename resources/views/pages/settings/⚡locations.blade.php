<?php

use App\Actions\Audit\RecordAuditEvent;
use App\Actions\Locations\ChangeDepositPolicy;
use App\Actions\Locations\ChangeLocationTimezone;
use App\Actions\Locations\SetYearSalesGoals;
use App\Actions\Locations\ChangeScorecardSetup;
use App\Actions\Locations\ChangeTargetMargin;
use App\Actions\Locations\DeactivateLocation;
use App\Actions\Locations\UpdateServiceAreaPostalCodes;
use App\Actions\Subcontractors\ChangeComplianceRequirements;
use App\Enums\AuditAction;
use App\Enums\Permission;
use App\Models\ComplianceRequirement;
use App\Models\Location;
use App\Models\LocationSalesTarget;
use App\Models\ServiceAreaPostalCode;
use App\Support\Compensation\PayPeriods;
use App\Support\Money;
use App\Support\Queue\LocationTimezones;
use App\Support\Scorecards\ScorecardOwnership;
use Flux\Flux;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

return new #[Title('Locations')] class extends Component {
    public string $name = '';

    /** A new Location's time zone, chosen when it is added so it is never left on the default by mistake (decision 224). */
    public string $newTimezone = '';

    #[Locked]
    public ?int $editingId = null;

    public string $editingName = '';

    /** The location whose deposit policy is open, and its percent as typed (slice 17, step 17b). */
    #[Locked]
    public ?int $depositLocationId = null;

    public string $depositPercent = '';

    /** The location whose target gross margin is open, and its percent as typed (slice 19, step 19a). */
    #[Locked]
    public ?int $marginLocationId = null;

    /** The Location whose monthly sold-revenue target is being set (slice 25, step 25a). */
    #[Locked]
    public ?int $salesTargetLocationId = null;

    /** The year whose goals are open, and each month's in dollars as typed (slice 42). */
    public int $goalYear = 0;

    /** @var array<int, string> */
    public array $goalMonths = [];

    /** One figure to put in every month. */
    public string $goalEach = '';

    /** The Location whose scorecard owner and targets are open (slice 27, step 27a). */
    #[Locked]
    public ?int $scorecardLocationId = null;

    public string $scorecardOwnerId = '';

    public string $scorecardNsliTarget = '';

    public string $scorecardCostPerCloseTarget = '';

    public string $scorecardNetProfitTarget = '';

    public string $targetMarginPercent = '';

    #[Locked]
    public ?int $timezoneLocationId = null;

    public string $editingTimezone = '';

    #[Locked]
    public ?int $serviceAreaLocationId = null;

    #[Locked]
    public ?int $pendingDeactivationId = null;

    #[Locked]
    public string $pendingDeactivationName = '';

    /** The location's ZIP codes as typed: one per line, or separated by commas or spaces. */
    public string $postalCodes = '';

    /** The location whose subcontractor requirements are open (slice 12, step 12b). */
    #[Locked]
    public ?int $requirementsLocationId = null;

    public string $requirementName = '';

    public bool $requirementExpires = false;

    /** The requirement whose "Take away" is waiting to be confirmed. */
    #[Locked]
    public ?int $confirmingRequirementId = null;

    /**
     * Mount the component.
     */
    public function mount(): void
    {
        $this->authorize('viewAny', Location::class);
    }

    /**
     * @return Collection<int, Location>
     */
    #[Computed]
    public function locations(): Collection
    {
        return Location::query()->withCount(['accessGrants', 'servicePostalCodes', 'territories'])->with('scorecardOwner')->orderBy('name')->get();
    }

    /**
     * Add a new operating location.
     */
    public function create(RecordAuditEvent $recordAuditEvent): void
    {
        $this->authorize('create', Location::class);

        $this->name = trim($this->name);

        $this->validate([
            'name' => $this->nameRules(),
            'newTimezone' => ['required', Rule::in(LocationTimezones::identifiers())],
        ], ['newTimezone.required' => __('Choose its time zone.')]);

        // A new Location stays switched off until its required steps are done, and opens on its checklist (step 37b; decision 220).
        $location = DB::transaction(function () use ($recordAuditEvent): Location {
            $location = Location::query()->create(['name' => $this->name, 'timezone' => $this->newTimezone, 'is_active' => false]);

            $recordAuditEvent->handle(
                AuditAction::LocationCreated,
                $location,
                after: ['name' => $location->name, 'timezone' => $location->timezone],
                location: $location,
            );

            return $location;
        });

        $this->reset('name', 'newTimezone');

        Flux::modal('add-location')->close();
        Flux::toast(variant: 'success', text: __('Location added. Set it up, then switch it on.'));

        $this->redirectRoute('settings.locations.setup', ['location' => $location], navigate: true);
    }

    /**
     * Open the rename dialog for a location.
     */
    public function edit(int $locationId): void
    {
        $location = Location::query()->findOrFail($locationId);

        $this->authorize('update', $location);

        $this->editingId = $location->id;
        $this->editingName = $location->name;
        $this->resetValidation('editingName');

        Flux::modal('rename-location')->show();
    }

    /**
     * Rename the location being edited.
     */
    public function rename(RecordAuditEvent $recordAuditEvent): void
    {
        $location = Location::query()->findOrFail($this->editingId);

        $this->authorize('update', $location);

        $this->editingName = trim($this->editingName);

        $this->validate(
            ['editingName' => $this->nameRules($location)],
            attributes: ['editingName' => 'name'],
        );

        DB::transaction(function () use ($location, $recordAuditEvent): void {
            $previousName = $location->name;

            $location->update(['name' => $this->editingName]);

            if ($location->wasChanged('name')) {
                $recordAuditEvent->handle(
                    AuditAction::LocationRenamed,
                    $location,
                    before: ['name' => $previousName],
                    after: ['name' => $location->name],
                    location: $location,
                );
            }
        });

        $this->reset('editingId', 'editingName');

        Flux::modal('rename-location')->close();
        Flux::toast(variant: 'success', text: __('Location renamed.'));
    }

    /**
     * Open the timezone dialog for a location.
     */
    public function editTargetMargin(int $locationId): void
    {
        $location = Location::query()->findOrFail($locationId);

        $this->authorize('update', $location);

        $this->marginLocationId = $location->id;
        $this->targetMarginPercent = (string) $location->target_margin_percent;
        $this->resetValidation('targetMarginPercent');

        Flux::modal('location-target-margin')->show();
    }

    /**
     * Open a Location's sold-revenue goals for this year, month by month
     * (slice 25, step 25a; slice 42).
     */
    public function editSalesTarget(int $locationId): void
    {
        $location = Location::query()->findOrFail($locationId);

        $this->authorize('update', $location);

        $this->salesTargetLocationId = $location->id;
        $this->showGoalYear((int) substr(PayPeriods::now(), 0, 4));

        Flux::modal('location-sales-target')->show();
    }

    /**
     * The year before or after.
     */
    public function shiftGoalYear(int $by): void
    {
        $this->showGoalYear($this->goalYear + ($by < 0 ? -1 : 1));
    }

    /**
     * Put one figure in every month, to change from there.
     */
    public function fillGoals(): void
    {
        if (Money::toCents($this->goalEach) === null) {
            $this->addError('goalEach', __('Give the figure in dollars, like 250,000.'));

            return;
        }

        $this->resetValidation();
        $this->goalMonths = array_fill(1, 12, $this->goalEach);
    }

    public function saveSalesTarget(SetYearSalesGoals $setYearSalesGoals): void
    {
        $location = Location::query()->findOrFail($this->salesTargetLocationId);

        $setYearSalesGoals->handle($location, $this->goalYear, $this->goalMonths, Auth::user());

        $this->reset('salesTargetLocationId', 'goalMonths', 'goalEach');
        unset($this->locations);

        Flux::modal('location-sales-target')->close();
        Flux::toast(variant: 'success', text: __('Sales goals saved.'));
    }

    private function showGoalYear(int $year): void
    {
        $this->goalYear = $year;
        $this->goalEach = '';
        $this->goalMonths = [];

        foreach (range(1, 12) as $month) {
            $goal = LocationSalesTarget::for((int) $this->salesTargetLocationId, sprintf('%04d-%02d', $year, $month));
            $this->goalMonths[$month] = $goal === null ? '' : ltrim(Money::format($goal), '$');
        }

        $this->resetValidation();
    }

    /**
     * Open who owns a Location's weekly scorecard, and its targets (slice 27, step 27a).
     */
    public function editScorecard(int $locationId): void
    {
        $location = Location::query()->findOrFail($locationId);

        $this->authorize('update', $location);

        $this->scorecardLocationId = $location->id;
        $this->scorecardOwnerId = (string) $location->scorecard_owner_id;
        $this->scorecardNsliTarget = $location->nsli_target_cents === null ? '' : ltrim(Money::format($location->nsli_target_cents), '$');
        $this->scorecardCostPerCloseTarget = $location->cost_per_close_target_cents === null ? '' : ltrim(Money::format($location->cost_per_close_target_cents), '$');
        $this->scorecardNetProfitTarget = (string) $location->net_profit_target_percent;
        $this->resetValidation(['scorecardOwnerId', 'scorecardNsliTarget', 'scorecardCostPerCloseTarget', 'scorecardNetProfitTarget']);

        Flux::modal('location-scorecard')->show();
    }

    public function saveScorecard(ChangeScorecardSetup $changeScorecardSetup): void
    {
        $location = Location::query()->findOrFail($this->scorecardLocationId);

        $changeScorecardSetup->handle($location, $this->scorecardOwnerId === '' ? null : (int) $this->scorecardOwnerId, $this->scorecardNsliTarget, $this->scorecardCostPerCloseTarget, $this->scorecardNetProfitTarget, Auth::user());

        $this->reset('scorecardLocationId', 'scorecardOwnerId', 'scorecardNsliTarget', 'scorecardCostPerCloseTarget', 'scorecardNetProfitTarget');
        unset($this->locations);

        Flux::modal('location-scorecard')->close();
        Flux::toast(variant: 'success', text: __('Scorecard saved.'));
    }

    /**
     * Save the target gross margin of the location being edited.
     */
    public function saveTargetMargin(ChangeTargetMargin $changeTargetMargin): void
    {
        $location = Location::query()->findOrFail($this->marginLocationId);

        $changeTargetMargin->handle($location, $this->targetMarginPercent, Auth::user());

        $this->reset('marginLocationId', 'targetMarginPercent');
        unset($this->locations);

        Flux::modal('location-target-margin')->close();
        Flux::toast(variant: 'success', text: __('Target gross margin saved.'));
    }

    public function editDeposit(int $locationId): void
    {
        $location = Location::query()->findOrFail($locationId);

        $this->authorize('update', $location);

        $this->depositLocationId = $location->id;
        $this->depositPercent = (string) $location->deposit_percent;
        $this->resetValidation('depositPercent');

        Flux::modal('location-deposit')->show();
    }

    /**
     * Save the deposit policy of the location being edited.
     */
    public function saveDeposit(ChangeDepositPolicy $changeDepositPolicy): void
    {
        $location = Location::query()->findOrFail($this->depositLocationId);

        $changeDepositPolicy->handle($location, $this->depositPercent, Auth::user());

        $this->reset('depositLocationId', 'depositPercent');
        unset($this->locations);

        Flux::modal('location-deposit')->close();
        Flux::toast(variant: 'success', text: __('Deposit policy saved.'));
    }

    /**
     * The location whose deposit policy is being edited.
     */
    #[Computed]
    public function depositLocation(): ?Location
    {
        return $this->depositLocationId === null ? null : Location::query()->find($this->depositLocationId);
    }

    public function editTimezone(int $locationId): void
    {
        $location = Location::query()->findOrFail($locationId);

        $this->authorize('update', $location);

        $this->timezoneLocationId = $location->id;
        $this->editingTimezone = $location->timezone;
        $this->resetValidation('editingTimezone');

        Flux::modal('location-timezone')->show();
    }

    /**
     * Save the timezone of the location being edited.
     */
    public function saveTimezone(ChangeLocationTimezone $changeLocationTimezone): void
    {
        $location = Location::query()->findOrFail($this->timezoneLocationId);

        $this->authorize('update', $location);

        $changeLocationTimezone->handle($location, $this->editingTimezone);

        $this->reset('timezoneLocationId', 'editingTimezone');
        unset($this->locations);

        Flux::modal('location-timezone')->close();
        Flux::toast(variant: 'success', text: __('Timezone saved.'));
    }

    /**
     * The location whose timezone is being edited.
     */
    #[Computed]
    public function timezoneLocation(): ?Location
    {
        return $this->timezoneLocationId === null ? null : Location::query()->find($this->timezoneLocationId);
    }

    /**
     * Open the dialog for the postal codes a location normally serves.
     */
    public function editServiceArea(int $locationId): void
    {
        $location = Location::query()->findOrFail($locationId);

        $this->authorize('update', $location);

        $this->serviceAreaLocationId = $location->id;
        $this->postalCodes = $location->servicePostalCodes()->orderBy('postal_code')->pluck('postal_code')->implode("\n");
        $this->resetValidation('postalCodes');

        Flux::modal('service-area')->show();
    }

    /**
     * Replace the location's service area with the ZIP codes typed.
     */
    public function saveServiceArea(UpdateServiceAreaPostalCodes $updateServiceAreaPostalCodes): void
    {
        $location = Location::query()->findOrFail($this->serviceAreaLocationId);

        $this->authorize('update', $location);

        $this->validate(['postalCodes' => ['nullable', 'string', 'max:20000']], attributes: ['postalCodes' => 'ZIP codes']);

        $updateServiceAreaPostalCodes->handle($location, preg_split('/[\s,;]+/', trim($this->postalCodes)) ?: []);

        $this->reset('serviceAreaLocationId', 'postalCodes');
        unset($this->locations);

        Flux::modal('service-area')->close();
        Flux::toast(variant: 'success', text: __('Service area saved.'));
    }

    /**
     * Open a location's own subcontractor requirements, beyond the base
     * checklist (slice 12, step 12b; decision 148, question 7).
     */
    public function editRequirements(int $locationId): void
    {
        $location = Location::query()->findOrFail($locationId);

        $this->authorize('update', $location);

        $this->requirementsLocationId = $location->id;
        $this->confirmingRequirementId = null;
        $this->requirementName = '';
        $this->requirementExpires = false;
        $this->resetValidation();
        unset($this->requirementsLocation, $this->locationRequirements);

        Flux::modal('subcontractor-requirements')->show();
    }

    /**
     * Fill in the New Mexico waiver certificate, which renews every year.
     */
    public function useNewMexicoWaiver(): void
    {
        $this->requirementName = ComplianceRequirement::NEW_MEXICO_WAIVER;
        $this->requirementExpires = true;
    }

    public function addRequirement(ChangeComplianceRequirements $changeComplianceRequirements): void
    {
        $location = $this->requirementsLocation ?? abort(409, __('Choose the location again.'));

        $this->authorize('update', $location);
        $this->resetValidation();

        $changeComplianceRequirements->add($location, $this->requirementName, $this->requirementExpires, Auth::user());

        $this->requirementName = '';
        $this->requirementExpires = false;
        unset($this->locationRequirements);

        Flux::toast(variant: 'success', text: __('Requirement added.'));
    }

    /**
     * Ask, in place, whether to take a requirement away.
     */
    public function confirmRemoveRequirement(?int $requirementId): void
    {
        $this->confirmingRequirementId = null;
        $this->resetValidation('requirementName');
        if ($requirementId === null) {
            return;
        }

        $location = $this->requirementsLocation ?? abort(409, __('Choose the location again.'));
        $this->authorize('update', $location);
        $requirement = $this->locationRequirements->find($requirementId);
        abort_unless($requirement !== null && $requirement->location_id === $location->id, 404);

        $this->confirmingRequirementId = $requirement->id;
        Flux::modal('remove-location-requirement')->show();
    }

    public function removeRequirement(ChangeComplianceRequirements $changeComplianceRequirements): void
    {
        $location = $this->requirementsLocation ?? abort(409, __('Choose the location again.'));

        $this->authorize('update', $location);
        $this->resetValidation();

        $changeComplianceRequirements->remove($location, $this->confirmingRequirementId ?? abort(409, __('Choose the requirement again.')), Auth::user());

        $this->confirmingRequirementId = null;
        unset($this->locationRequirements);

        Flux::modal('remove-location-requirement')->close();
        Flux::toast(variant: 'success', text: __('Requirement taken away.'));
    }

    /**
     * The location whose subcontractor requirements are open.
     */
    #[Computed]
    public function requirementsLocation(): ?Location
    {
        return $this->requirementsLocationId === null ? null : Location::query()->find($this->requirementsLocationId);
    }

    /**
     * The base checklist, then the open location's own requirements.
     *
     * @return Collection<int, ComplianceRequirement>
     */
    #[Computed]
    public function locationRequirements(): Collection
    {
        return ComplianceRequirement::query()
            ->active()
            ->where(fn ($query) => $query->whereNull('location_id')->orWhere('location_id', $this->requirementsLocationId ?? 0))
            ->ordered()
            ->get();
    }

    /**
     * The location whose service area is being edited.
     */
    #[Computed]
    public function serviceAreaLocation(): ?Location
    {
        return $this->serviceAreaLocationId === null ? null : Location::query()->find($this->serviceAreaLocationId);
    }

    /**
     * ZIP codes of the location being edited that another active location also
     * serves. No location is suggested for these, because there is no single answer.
     *
     * @return array<string, list<string>>  ZIP code => names of the other locations
     */
    #[Computed]
    public function sharedPostalCodes(): array
    {
        $location = $this->serviceAreaLocation;

        if ($location === null) {
            return [];
        }

        $shared = [];

        $others = ServiceAreaPostalCode::query()
            ->with('location')
            ->where('location_id', '!=', $location->id)
            ->whereIn('postal_code', $location->servicePostalCodes()->pluck('postal_code'))
            ->whereHas('location', fn ($query) => $query->where('is_active', true))
            ->orderBy('postal_code')
            ->get();

        foreach ($others as $other) {
            $shared[$other->postal_code][] = $other->location->name;
        }

        return $shared;
    }

    /**
     * Stop a location operating. Its history is kept and no grant covers it while inactive.
     */
    public function deactivate(int $locationId, DeactivateLocation $deactivateLocation): void
    {
        $location = Location::query()->findOrFail($locationId);

        $this->authorize('update', $location);

        $this->resetValidation('deactivation');

        // Refused, with the count, while the location still has active leads.
        $deactivateLocation->handle($location);

        Flux::toast(variant: 'success', text: __('Location deactivated.'));
    }

    /**
     * Open the confirmation dialog after resolving and authorizing the location.
     */
    public function openDeactivate(int $locationId): void
    {
        $location = Location::query()->findOrFail($locationId);

        $this->authorize('update', $location);

        $this->pendingDeactivationId = $location->id;
        $this->pendingDeactivationName = $location->name;
        $this->resetValidation('deactivation');

        Flux::modal('deactivate-location-confirmation')->show();
    }

    /**
     * Confirm deactivation after resolving and authorizing the locked target again.
     */
    public function confirmDeactivateLocation(DeactivateLocation $deactivateLocation): void
    {
        $this->deactivate((int) $this->pendingDeactivationId, $deactivateLocation);

        $this->reset('pendingDeactivationId', 'pendingDeactivationName');
        Flux::modal('deactivate-location-confirmation')->close();
    }

    /**
     * Bring a deactivated location back into operation.
     */
    public function reactivate(int $locationId, RecordAuditEvent $recordAuditEvent): void
    {
        $location = Location::query()->findOrFail($locationId);

        $this->authorize('update', $location);

        $this->resetValidation('deactivation');

        // A new Location is switched on from its checklist, once its required steps are done (step 37b).
        if ($location->isBeingSetUp()) {
            $this->redirectRoute('settings.locations.setup', ['location' => $location], navigate: true);

            return;
        }

        DB::transaction(function () use ($location, $recordAuditEvent): void {
            $location->update(['is_active' => true]);

            if ($location->wasChanged('is_active')) {
                $recordAuditEvent->handle(AuditAction::LocationReactivated, $location, location: $location);
            }
        });

        Flux::toast(variant: 'success', text: __('Location reactivated.'));
    }

    /**
     * @return array<int, mixed>
     */
    private function nameRules(?Location $ignore = null): array
    {
        return [
            'required',
            'string',
            'max:100',
            Rule::unique(Location::class, 'name')->ignore($ignore),
        ];
    }
}; ?>

<section class="mx-auto flex w-full max-w-5xl flex-col gap-6">
    <div class="flex flex-wrap items-end justify-between gap-4">
        <div>
            <flux:heading size="xl" level="1">{{ __('Locations') }}</flux:heading>
            <flux:subheading>{{ __('The operating locations of Banana Painting. Staff access is granted per location.') }}</flux:subheading>
        </div>

        @can('create', Location::class)
            <flux:modal.trigger name="add-location">
                <flux:button variant="primary" icon="plus" data-test="add-location-button">{{ __('Add location') }}</flux:button>
            </flux:modal.trigger>
        @endcan
    </div>

    @error('deactivation')
        <div role="alert" class="rounded-lg border border-amber-300 bg-amber-50 p-4 text-sm text-ink" data-test="deactivation-refused">
            <div class="font-semibold">{{ __('This location cannot be deactivated yet') }}</div>
            <div>{{ $message }}</div>
        </div>
    @enderror

    @if ($this->locations->isEmpty())
        <div class="flex flex-col items-center gap-3 rounded-xl border border-dashed border-zinc-300 bg-card px-6 py-12 text-center">
            <x-app-logo-icon class="h-12 w-auto" />
            <flux:heading size="lg">{{ __('No locations yet') }}</flux:heading>
            <flux:text class="max-w-md">{{ __('Add your first operating location to open the Marketing, Sales, Production, Finance and Color Studio centers.') }}</flux:text>
        </div>
    @else
        {{-- One card per location: each setting beside its own Change button, so nothing scrolls sideways (decision 205, point 3). --}}
        <ul class="flex flex-col gap-4">
            @foreach ($this->locations as $location)
                @php
                    $salesTarget = LocationSalesTarget::for($location->id, PayPeriods::now());
                    $yearGoal = LocationSalesTarget::forMonths($location->id, substr(PayPeriods::now(), 0, 4).'-01', 12);
                @endphp
                <li wire:key="location-{{ $location->id }}" class="flex flex-col gap-4 rounded-xl border border-zinc-200 bg-card p-5">
                    <div class="flex flex-wrap items-center justify-between gap-3">
                        <div class="flex flex-wrap items-center gap-3">
                            <flux:heading size="lg" level="2">{{ $location->name }}</flux:heading>
                            @if ($location->is_active)
                                <flux:badge size="sm" color="green" icon="check-circle">{{ __('Active') }}</flux:badge>
                            @elseif ($location->isBeingSetUp())
                                <flux:badge size="sm" color="amber" icon="wrench-screwdriver" data-test="location-being-set-up-{{ $location->id }}">{{ __('Being set up') }}</flux:badge>
                            @else
                                <flux:badge size="sm" color="zinc" icon="pause-circle">{{ __('Inactive') }}</flux:badge>
                            @endif
                        </div>

                        <div class="flex flex-wrap gap-2">
                            <flux:button size="sm" :variant="$location->isBeingSetUp() ? 'primary' : 'outline'" :href="route('settings.locations.setup', $location)" wire:navigate data-test="location-setup-{{ $location->id }}">{{ __('Set up') }}</flux:button>
                            <flux:button size="sm" wire:click="edit({{ $location->id }})">{{ __('Rename') }}</flux:button>
                            @can(Permission::ViewAuditLog)
                                <flux:button size="sm" :href="route('settings.audit_log', ['location' => $location->id])" wire:navigate data-test="location-changes-{{ $location->id }}">{{ __('Changes') }}</flux:button>
                            @endcan

                            @if ($location->is_active)
                                <flux:button size="sm" wire:click="openDeactivate({{ $location->id }})">{{ __('Deactivate') }}</flux:button>
                            @elseif ($location->isBeingSetUp())
                            @else
                                <flux:button size="sm" wire:click="reactivate({{ $location->id }})">{{ __('Reactivate') }}</flux:button>
                            @endif
                        </div>
                    </div>

                    <dl class="grid gap-x-6 gap-y-4 sm:grid-cols-2 lg:grid-cols-4">
                        <div class="flex flex-col items-start gap-1">
                            <dt class="text-sm text-zinc-500">{{ __('Timezone') }}</dt>
                            <dd data-test="location-timezone-{{ $location->id }}">{{ LocationTimezones::label($location->timezone) }}</dd>
                            <flux:button size="xs" wire:click="editTimezone({{ $location->id }})" :aria-label="__('Change the timezone')">{{ __('Change') }}</flux:button>
                        </div>

                        <div class="flex flex-col items-start gap-1">
                            <dt class="text-sm text-zinc-500">{{ __('Deposit') }}</dt>
                            <dd class="tabular-nums" data-test="location-deposit-{{ $location->id }}">{{ $location->deposit_percent }}%</dd>
                            <flux:button size="xs" wire:click="editDeposit({{ $location->id }})" data-test="deposit-policy-{{ $location->id }}" :aria-label="__('Change the deposit')">{{ __('Change') }}</flux:button>
                        </div>

                        <div class="flex flex-col items-start gap-1">
                            <dt class="text-sm text-zinc-500">{{ __('Target margin') }}</dt>
                            <dd class="tabular-nums" data-test="location-target-margin-{{ $location->id }}">{{ $location->target_margin_percent }}%</dd>
                            <flux:button size="xs" wire:click="editTargetMargin({{ $location->id }})" data-test="target-margin-{{ $location->id }}" :aria-label="__('Change the target margin')">{{ __('Change') }}</flux:button>
                        </div>

                        <div class="flex flex-col items-start gap-1">
                            <dt class="text-sm text-zinc-500">{{ __('Sales goal this month') }}</dt>
                            <dd class="tabular-nums" data-test="location-sales-target-{{ $location->id }}">{{ $salesTarget === null ? '—' : Money::format($salesTarget) }}</dd>
                            @if ($yearGoal !== null)
                                <dd class="text-xs tabular-nums text-zinc-500" data-test="location-year-goal-{{ $location->id }}">{{ __(':amount this year', ['amount' => Money::format($yearGoal)]) }}</dd>
                            @endif
                            <flux:button size="xs" wire:click="editSalesTarget({{ $location->id }})" data-test="sales-target-{{ $location->id }}" :aria-label="__('Change the sales goals')">{{ __('Change') }}</flux:button>
                        </div>

                        <div class="flex flex-col items-start gap-1">
                            <dt class="text-sm text-zinc-500">{{ __('Scorecard owner') }}</dt>
                            <dd data-test="location-scorecard-owner-{{ $location->id }}">{{ $location->scorecardOwner?->name ?? __('The Owner') }}</dd>
                            <flux:button size="xs" wire:click="editScorecard({{ $location->id }})" data-test="scorecard-setup-{{ $location->id }}" :aria-label="__('Change the scorecard')">{{ __('Change') }}</flux:button>
                        </div>

                        <div class="flex flex-col items-start gap-1">
                            <dt class="text-sm text-zinc-500">{{ __('ZIP codes served') }}</dt>
                            <dd class="tabular-nums">{{ $location->service_postal_codes_count }}</dd>
                            @can(\App\Enums\Permission::ManageTerritories, $location)
                                <flux:button size="xs" :href="route('settings.territories', ['location' => $location->id])" wire:navigate>{{ __('Territories') }}</flux:button>
                            @endcan
                            @unless ($location->territories_count)
                                <flux:button size="xs" wire:click="editServiceArea({{ $location->id }})" :aria-label="__('Change the service area')">{{ __('Service area') }}</flux:button>
                            @endunless
                        </div>

                        <div class="flex flex-col items-start gap-1">
                            <dt class="text-sm text-zinc-500">{{ __('Subcontractor requirements') }}</dt>
                            <dd class="text-sm text-zinc-600">{{ __('Beyond the base checklist') }}</dd>
                            <flux:button size="xs" wire:click="editRequirements({{ $location->id }})" data-test="subcontractor-requirements-{{ $location->id }}" :aria-label="__('Change the subcontractor requirements')">{{ __('Change') }}</flux:button>
                        </div>

                        <div class="flex flex-col items-start gap-1">
                            <dt class="text-sm text-zinc-500">{{ __('Access grants') }}</dt>
                            <dd class="tabular-nums">{{ $location->access_grants_count }}</dd>
                        </div>
                    </dl>
                </li>
            @endforeach
        </ul>
    @endif

    <flux:modal name="add-location" class="w-full max-w-md">
        <form wire:submit="create" class="flex flex-col gap-6">
            <div>
                <flux:heading size="lg">{{ __('Add location') }}</flux:heading>
                <flux:subheading>{{ __('Use the name staff know this location by, and its own time zone: its calling hours and its agreements use it.') }}</flux:subheading>
            </div>

            <flux:input wire:model="name" :label="__('Location name')" type="text" required autocomplete="off" />

            <flux:select wire:model="newTimezone" :label="__('Time zone')" :placeholder="__('Choose its time zone')" data-test="new-location-timezone">
                @foreach (LocationTimezones::options() as $identifier => $label)
                    <flux:select.option :value="$identifier">{{ __($label) }}</flux:select.option>
                @endforeach
            </flux:select>

            <div class="flex justify-end gap-2">
                <flux:modal.close>
                    <flux:button variant="ghost">{{ __('Cancel') }}</flux:button>
                </flux:modal.close>

                <flux:button type="submit" variant="primary">{{ __('Add location') }}</flux:button>
            </div>
        </form>
    </flux:modal>

    <flux:modal name="service-area" class="w-full max-w-lg">
        <form wire:submit="saveServiceArea" class="flex flex-col gap-5">
            <div>
                <flux:heading size="lg">{{ __('Service area: :location', ['location' => $this->serviceAreaLocation?->name]) }}</flux:heading>
                <flux:subheading>
                    {{ __('The ZIP codes this location normally serves. When a new lead\'s address is in one of them, this location is suggested. A location is never suggested just because it is nearby.') }}
                </flux:subheading>
            </div>

            <flux:textarea
                wire:model="postalCodes"
                :label="__('ZIP codes')"
                :description="__('One per line, or separated by commas or spaces.')"
                rows="8"
                class="tabular-nums"
            />

            @if (count($this->sharedPostalCodes) > 0)
                <div class="rounded-lg border border-amber-300 bg-amber-50 p-3 text-sm" data-test="shared-postal-codes">
                    <div class="font-medium text-ink">{{ __('Also in another location\'s service area') }}</div>
                    <flux:text class="text-sm">{{ __('No location is suggested for these, because there is more than one answer.') }}</flux:text>
                    <ul class="mt-1 tabular-nums">
                        @foreach ($this->sharedPostalCodes as $postalCode => $names)
                            <li wire:key="shared-{{ $postalCode }}">{{ $postalCode }} &middot; {{ implode(', ', $names) }}</li>
                        @endforeach
                    </ul>
                </div>
            @endif

            <div class="flex justify-end gap-2">
                <flux:modal.close>
                    <flux:button variant="ghost">{{ __('Cancel') }}</flux:button>
                </flux:modal.close>

                <flux:button type="submit" variant="primary">{{ __('Save') }}</flux:button>
            </div>
        </form>
    </flux:modal>

    <flux:modal name="location-target-margin" class="w-full max-w-md">
        <form wire:submit="saveTargetMargin" class="flex flex-col gap-6">
            <div>
                <flux:heading size="lg">{{ __('Target gross margin') }}</flux:heading>
                <flux:subheading>
                    {{ __('The share of the contract a job here aims to keep after its direct costs. Every job\'s budget reads it as it is now.') }}
                </flux:subheading>
            </div>

            <flux:input wire:model="targetMarginPercent" inputmode="numeric" :label="__('Percent of the contract')" class="max-w-40" data-test="target-margin-percent" />

            <div class="flex justify-end gap-2">
                <flux:modal.close>
                    <flux:button variant="ghost">{{ __('Cancel') }}</flux:button>
                </flux:modal.close>

                <flux:button type="submit" variant="primary" data-test="save-target-margin">{{ __('Save') }}</flux:button>
            </div>
        </form>
    </flux:modal>

    <flux:modal name="location-sales-target" class="w-full max-w-2xl">
        <form wire:submit="saveSalesTarget" class="flex flex-col gap-6">
            <div>
                <flux:heading size="lg">{{ __('Sales goals') }}</flux:heading>
                <flux:subheading>
                    {{ __('The sold revenue this Location aims for, each month by itself: a busy month and a slow one need not be alike. The quarter and the year add up from the months. The Executive Board compares against them.') }}
                </flux:subheading>
            </div>

            <div class="flex flex-wrap items-center justify-between gap-3">
                <div class="flex items-center gap-2">
                    <flux:button type="button" size="sm" icon="chevron-left" wire:click="shiftGoalYear(-1)" :aria-label="__('The year before')" data-test="goal-year-before" />
                    <span class="font-nav text-lg font-bold tabular-nums text-ink" data-test="goal-year">{{ $goalYear }}</span>
                    <flux:button type="button" size="sm" icon="chevron-right" wire:click="shiftGoalYear(1)" :aria-label="__('The year after')" data-test="goal-year-after" />
                </div>
                <div class="flex items-end gap-2">
                    <flux:input wire:model="goalEach" size="sm" inputmode="decimal" icon="currency-dollar" :label="__('The same every month')" class="w-40" data-test="goal-each" />
                    <flux:button type="button" size="sm" wire:click="fillGoals" data-test="goal-fill">{{ __('Fill in') }}</flux:button>
                </div>
            </div>
            <flux:error name="goalEach" />
            <flux:error name="goalYear" />

            @php
                $goalCents = array_map(fn (string $typed): int => Money::toCents($typed) ?? 0, $goalMonths + array_fill(1, 12, ''));
            @endphp

            <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4" data-test="goal-quarters">
                @foreach (range(1, 4) as $quarter)
                    <div wire:key="goal-quarter-{{ $quarter }}" class="flex flex-col gap-3 rounded-lg bg-zinc-50 p-3">
                        <div class="flex items-baseline justify-between gap-2">
                            <span class="font-semibold text-ink">{{ __('Quarter :number', ['number' => $quarter]) }}</span>
                            <span class="text-sm tabular-nums text-zinc-600" data-test="goal-quarter-{{ $quarter }}">{{ Money::format(array_sum(array_slice($goalCents, ($quarter - 1) * 3, 3))) }}</span>
                        </div>
                        @foreach (range(($quarter - 1) * 3 + 1, $quarter * 3) as $month)
                            <div wire:key="goal-month-{{ $month }}">
                                <flux:input wire:model.blur="goalMonths.{{ $month }}" size="sm" inputmode="decimal" icon="currency-dollar" :label="\Carbon\CarbonImmutable::create($goalYear ?: 2026, $month, 1)->format('F')" data-test="goal-month-{{ $month }}" />
                                <flux:error name="goalMonths.{{ $month }}" />
                            </div>
                        @endforeach
                    </div>
                @endforeach
            </div>

            <div class="flex flex-wrap items-center justify-between gap-3">
                <span class="text-ink">{{ __('The year:') }} <span class="font-nav text-lg font-bold tabular-nums" data-test="goal-year-total">{{ Money::format(array_sum($goalCents)) }}</span></span>

                <div class="flex gap-2">
                    <flux:modal.close>
                        <flux:button variant="ghost">{{ __('Cancel') }}</flux:button>
                    </flux:modal.close>

                    <flux:button type="submit" variant="primary" data-test="save-sales-target">{{ __('Save') }}</flux:button>
                </div>
            </div>
        </form>
    </flux:modal>

    <flux:modal name="location-scorecard" class="w-full max-w-md">
        <form wire:submit="saveScorecard" class="flex flex-col gap-6">
            <div>
                <flux:heading size="lg">{{ __('Weekly scorecard') }}</flux:heading>
                <flux:subheading>
                    {{ __('Who owns this Location\'s scorecard, its general manager, and the targets it is measured against. The sales target and target margin are set on their own.') }}
                </flux:subheading>
            </div>

            @php
                $scorecardLocation = $scorecardLocationId === null ? null : $this->locations->firstWhere('id', $scorecardLocationId);
            @endphp

            <flux:select wire:model="scorecardOwnerId" :label="__('Owner')" data-test="scorecard-owner">
                <flux:select.option value="">{{ __('The Owner, until one is chosen') }}</flux:select.option>
                @if ($scorecardLocation !== null)
                    @foreach (ScorecardOwnership::candidates($scorecardLocation) as $candidate)
                        <flux:select.option :value="$candidate->id">{{ $candidate->name }}</flux:select.option>
                    @endforeach
                @endif
            </flux:select>
            <flux:input wire:model="scorecardNsliTarget" inputmode="decimal" icon="currency-dollar" :label="__('NSLI target')" :description="__('Net sales per Lead issued.')" data-test="scorecard-nsli-target" />
            <flux:input wire:model="scorecardCostPerCloseTarget" inputmode="decimal" icon="currency-dollar" :label="__('Cost per close target')" :description="__('Marketing spend for each sale, at most.')" data-test="scorecard-cost-per-close-target" />
            <flux:input wire:model="scorecardNetProfitTarget" inputmode="numeric" icon:trailing="percent-badge" :label="__('Net Profit % target')" :description="__('Net income over income, as this Location\'s QuickBooks reports it.')" class="max-w-48" data-test="scorecard-net-profit-target" />

            <div class="flex justify-end gap-2">
                <flux:modal.close>
                    <flux:button variant="ghost">{{ __('Cancel') }}</flux:button>
                </flux:modal.close>

                <flux:button type="submit" variant="primary" data-test="save-scorecard-setup">{{ __('Save') }}</flux:button>
            </div>
        </form>
    </flux:modal>

    <flux:modal name="location-deposit" class="w-full max-w-md">
        <form wire:submit="saveDeposit" class="flex flex-col gap-6">
            <div>
                <flux:heading size="lg">{{ __('Deposit: :location', ['location' => $this->depositLocation?->name]) }}</flux:heading>
                <flux:subheading>
                    {{ __('The share of the sold price, before tax, asked for as a deposit on every job here. A manager may lower or waive it on one job, with a reason. Invoices already recorded do not change.') }}
                </flux:subheading>
            </div>

            <flux:input wire:model="depositPercent" inputmode="numeric" :label="__('Percent of the sold price')" icon-trailing="percent-badge" class="max-w-40" data-test="deposit-percent" />

            <div class="flex justify-end gap-2">
                <flux:modal.close>
                    <flux:button variant="ghost">{{ __('Cancel') }}</flux:button>
                </flux:modal.close>

                <flux:button type="submit" variant="primary" data-test="save-deposit-policy">{{ __('Save') }}</flux:button>
            </div>
        </form>
    </flux:modal>

    <flux:modal name="location-timezone" class="w-full max-w-md">
        <form wire:submit="saveTimezone" class="flex flex-col gap-6">
            <div>
                <flux:heading size="lg">{{ __('Timezone: :location', ['location' => $this->timezoneLocation?->name]) }}</flux:heading>
                <flux:subheading>
                    {{ __('Calling hours for this location are applied in this timezone. Changing it moves no attempt that is already scheduled. Other screens keep company time.') }}
                </flux:subheading>
            </div>

            <flux:select wire:model="editingTimezone" :label="__('Timezone')">
                @foreach (LocationTimezones::options() as $identifier => $label)
                    <flux:select.option :value="$identifier">{{ __($label) }} ({{ $identifier }})</flux:select.option>
                @endforeach
            </flux:select>

            <div class="flex justify-end gap-2">
                <flux:modal.close>
                    <flux:button variant="ghost">{{ __('Cancel') }}</flux:button>
                </flux:modal.close>

                <flux:button type="submit" variant="primary">{{ __('Save') }}</flux:button>
            </div>
        </form>
    </flux:modal>

    <flux:modal name="rename-location" class="w-full max-w-md">
        <form wire:submit="rename" class="flex flex-col gap-6">
            <flux:heading size="lg">{{ __('Rename location') }}</flux:heading>

            <flux:input wire:model="editingName" :label="__('Location name')" type="text" required autocomplete="off" />

            <div class="flex justify-end gap-2">
                <flux:modal.close>
                    <flux:button variant="ghost">{{ __('Cancel') }}</flux:button>
                </flux:modal.close>

                <flux:button type="submit" variant="primary">{{ __('Save') }}</flux:button>
            </div>
        </form>
    </flux:modal>

    {{-- A location's own subcontractor requirements (slice 12, step 12b). --}}
    <flux:modal name="subcontractor-requirements" class="w-full max-w-lg">
        <div class="flex flex-col gap-5" data-test="subcontractor-requirements">
            <div>
                <flux:heading size="lg">{{ __('Subcontractor requirements: :location', ['location' => $this->requirementsLocation?->name]) }}</flux:heading>
                <flux:subheading>{{ __('What every subcontractor working here must have. The base checklist applies everywhere; add what this location needs beyond it.') }}</flux:subheading>
            </div>

            <ul class="flex flex-col divide-y divide-zinc-200">
                @foreach ($this->locationRequirements as $requirement)
                    <li wire:key="requirement-{{ $requirement->id }}" class="flex items-center justify-between gap-3 py-2" data-test="location-requirement">
                        <span class="text-ink">
                            {{ $requirement->name }}
                            <span class="text-sm text-zinc-500">&middot; {{ $requirement->location_id === null ? __('everywhere') : __('this location') }}@if ($requirement->expires) &middot; {{ __('expires') }}@endif</span>
                        </span>
                        @if ($requirement->location_id !== null)
                            <flux:button size="sm" variant="ghost" wire:click="confirmRemoveRequirement({{ $requirement->id }})" data-test="remove-location-requirement">{{ __('Take away') }}</flux:button>
                        @endif
                    </li>
                @endforeach
            </ul>

            <form wire:submit="addRequirement" class="flex flex-col gap-3 border-t border-zinc-200 pt-4">
                <flux:input wire:model="requirementName" :label="__('Add a requirement')" maxlength="{{ ComplianceRequirement::NAME_LENGTH }}" data-test="requirement-name" />
                <flux:checkbox wire:model="requirementExpires" :label="__('It expires and has to be renewed')" data-test="requirement-expires" />

                <div class="flex flex-wrap justify-between gap-2">
                    <flux:button type="button" size="sm" variant="ghost" wire:click="useNewMexicoWaiver" data-test="use-new-mexico-waiver">{{ __('Fill in the New Mexico waiver certificate') }}</flux:button>

                    <div class="flex gap-2">
                        <flux:modal.close>
                            <flux:button type="button" variant="ghost">{{ __('Done') }}</flux:button>
                        </flux:modal.close>
                        <flux:button type="submit" variant="primary" data-test="add-location-requirement">{{ __('Add') }}</flux:button>
                    </div>
                </div>
            </form>
        </div>
    </flux:modal>

    <x-confirmation-modal
        name="remove-location-requirement"
        :title="__('Take away this requirement?')"
        :description="__('What was recorded is kept.')"
        action="removeRequirement"
        :confirm-label="__('Take away')"
        confirm-test="remove-location-requirement-confirmed"
        wire:close="confirmRemoveRequirement(null)"
        error="requirementName"
    >
        @if ($confirmingRequirementId !== null)
            <p class="font-medium" data-test="confirm-remove-location-requirement">
                {{ $this->requirementsLocation?->name }} · {{ $this->locationRequirements->find($confirmingRequirementId)?->name }}
            </p>
        @endif
    </x-confirmation-modal>

    <x-confirmation-modal
        name="deactivate-location-confirmation"
        :title="__('Deactivate :name?', ['name' => $pendingDeactivationName])"
        :description="__('Staff will no longer be able to work in this location until it is reactivated.')"
        action="confirmDeactivateLocation"
        :confirm-label="__('Deactivate')"
        error="deactivation"
    />
</section>
