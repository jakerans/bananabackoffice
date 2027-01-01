<?php

use App\Actions\Locations\SaveTerritory;
use App\Enums\Permission;
use App\Enums\Role;
use App\Models\Location;
use App\Support\Access\CurrentLocation;
use Flux\Flux;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

return new #[Title('Territory Manager')] class extends Component {
    public int $locationId;
    #[Locked]
    public ?int $editingId = null;
    #[Locked]
    public int $revision = 0;
    #[Locked]
    public bool $editing = false;
    #[Locked]
    public bool $hasIneligibleStaff = false;
    public string $name = '';
    public string $postalCodes = '';
    public string $coverage = 'full';
    public bool $active = true;
    /** @var list<int|string> */
    public array $salespeople = [];
    /** @var list<int|string> */
    public array $managers = [];

    public function mount(CurrentLocation $current): void
    {
        $user = Auth::user() ?? abort(403);
        $this->authorize(Permission::ManageTerritories);
        $selected = $current->context($user)->location ?? $user->locationsWhere(Permission::ManageTerritories)->first() ?? abort(403);
        $this->locationId = request()->integer('location') ?: $selected->id;
        $this->location();
    }

    private function location(): Location
    {
        $location = Location::query()->findOrFail($this->locationId);
        $this->authorize(Permission::ManageTerritories, $location);

        return $location;
    }

    public function updatedLocationId(): void
    {
        $this->location();
        $this->cancel();
    }

    public function cancel(): void
    {
        $this->resetExcept('locationId');
        $this->resetValidation();
    }

    public function edit(?int $id = null): void
    {
        $location = $this->location();
        $this->cancel();
        $this->editing = true;
        if ($id === null) {
            return;
        }
        $territory = $location->territories()->findOrFail($id);
        $this->editingId = $territory->id;
        $this->revision = $territory->revision;
        $this->name = $territory->name;
        $this->postalCodes = $territory->postalCodes->pluck('postal_code')->implode(', ');
        $this->active = $territory->is_active;
        $this->coverage = $territory->large_only ? 'large' : 'full';
        $staff = app(SaveTerritory::class);
        $this->salespeople = array_values(array_intersect($territory->salespeople->modelKeys(), $staff->eligible($location, Role::SalesConsultant)->modelKeys()));
        $this->managers = array_values(array_intersect($territory->managers->modelKeys(), $staff->eligible($location, Role::ProductionManager)->modelKeys()));
        $this->hasIneligibleStaff = count($this->salespeople) !== $territory->salespeople->count()
            || count($this->managers) !== $territory->managers->count();
    }

    public function save(SaveTerritory $save): void
    {
        abort_unless($this->editing, 403);
        $location = $this->location();
        $this->validate([
            'name'=>'required|string|max:100', 'postalCodes'=>'nullable|string|max:20000',
            'coverage'=>'required|in:full,large', 'active'=>'boolean',
            'salespeople'=>'array','salespeople.*'=>'integer|distinct',
            'managers'=>'array','managers.*'=>'integer|distinct',
        ]);
        $save->handle($location,$this->editingId,$this->revision,$this->name,$this->postalCodes,
            $this->coverage === 'large',$this->active,array_map(intval(...),$this->salespeople),
            array_map(intval(...),$this->managers),Auth::user() ?? abort(403));
        $this->cancel();
        Flux::toast(variant:'success',text:__('Territory saved.'));
    }

    /** @return array<string,mixed> */
    public function with(): array
    {
        $location = $this->location();
        $save = app(SaveTerritory::class);
        return [
            'location'=>$location,
            'locations'=>(Auth::user() ?? abort(403))->locationsWhere(Permission::ManageTerritories),
            'territories'=>$location->territories()->with(['postalCodes','salespeople','managers'])->orderBy('name')->get(),
            'unassigned'=>$location->servicePostalCodes()->whereNull('territory_id')->pluck('postal_code'),
            'reps'=>$save->eligible($location,Role::SalesConsultant),
            'pms'=>$save->eligible($location,Role::ProductionManager),
        ];
    }
}; ?>

<section class="mx-auto w-full max-w-6xl space-y-6">
    <header class="flex flex-wrap items-end justify-between gap-4">
        <div>
            <flux:heading level="1" size="xl">{{ __('Territory Manager') }}</flux:heading>
            <flux:text>{{ __('Manage coverage and staff for each service area.') }}</flux:text>
        </div>
        <div class="flex flex-wrap items-end gap-3">
            <flux:select wire:model.live="locationId" label="Location to manage" :disabled="$editing">
                @foreach ($locations as $option)
                    <flux:select.option :value="$option->id">{{ $option->name }}</flux:select.option>
                @endforeach
            </flux:select>
            @unless ($editing)
                <flux:button :href="route('settings.painter-days', $location)" wire:navigate icon="calendar-days">{{ __('Painter days') }}</flux:button>
                <flux:button type="button" variant="primary" icon="plus" wire:click="edit">{{ __('Add territory') }}</flux:button>
            @endunless
        </div>
    </header>
    @if ($unassigned->isNotEmpty())
        <flux:callout variant="warning">
            <flux:callout.heading>{{ __('ZIPs without a territory') }}</flux:callout.heading>
            <flux:callout.text>{{ $unassigned->implode(', ') }}</flux:callout.text>
        </flux:callout>
    @endif
    @if ($editing)
        <form wire:submit="save" class="space-y-5 rounded-xl border border-zinc-200 bg-white p-5">
            <flux:heading size="lg">{{ $editingId ? __('Edit territory') : __('New territory') }} · {{ $location->name }}</flux:heading>
            <div class="grid gap-4 sm:grid-cols-2">
                <flux:input wire:model="name" label="Territory name" maxlength="100" required />
                <flux:select wire:model="coverage" label="Coverage">
                    <flux:select.option value="full">{{ __('Full service') }}</flux:select.option>
                    <flux:select.option value="large">{{ __('Large jobs only') }}</flux:select.option>
                </flux:select>
            </div>
            <flux:textarea wire:model="postalCodes" rows="4" label="ZIP codes" description="Separate ZIPs with spaces, commas or new lines. Remove a ZIP here before moving it to another territory." />
            @if ($hasIneligibleStaff)
                <flux:callout variant="warning">
                    <flux:callout.text>{{ __('Some assigned staff no longer have an active role here. Saving removes them from this territory.') }}</flux:callout.text>
                </flux:callout>
            @endif
            <div class="grid gap-5 sm:grid-cols-2">
                @foreach (['salespeople' => [__('Sales reps'), $reps], 'managers' => [__('Project managers'), $pms]] as $field => [$label, $people])
                    <fieldset class="space-y-2" wire:key="roster-{{ $field }}">
                        <legend class="mb-2 text-sm font-semibold">{{ $label }}</legend>
                        @forelse ($people as $person)
                            <flux:checkbox wire:model="{{ $field }}" :value="$person->id" :label="$person->name" wire:key="{{ $field }}-{{ $person->id }}" />
                        @empty
                            <flux:text>{{ __('No eligible staff at this location.') }}</flux:text>
                        @endforelse
                        <flux:error :name="$field" />
                    </fieldset>
                @endforeach
            </div>
            <flux:checkbox wire:model="active" label="Active" description="Inactive territories keep their ZIPs but stop matching new bookings." />
            <div class="flex justify-end gap-3">
                <flux:button type="button" wire:click="cancel">{{ __('Cancel') }}</flux:button>
                <flux:button variant="primary" type="submit">{{ __('Save territory') }}</flux:button>
            </div>
        </form>
    @else
        <div class="flex flex-wrap items-center gap-3 rounded-xl bg-ink px-5 py-4 text-white">
            <strong class="mr-auto">{{ $location->name }}</strong>
            <span>{{ $territories->where('is_active', true)->count() }} {{ __('active territories') }}</span>
            <span class="font-semibold text-banana">{{ $territories->where('is_active', true)->sum(fn ($area) => $area->postalCodes->count()) }} {{ __('ZIP codes') }}</span>
        </div>
        <div class="grid gap-4 lg:grid-cols-2">
            @forelse ($territories as $area)
                <article wire:key="area-{{ $area->id }}" class="space-y-4 rounded-xl border border-zinc-200 bg-white p-5 shadow-xs">
                    <div class="flex flex-wrap items-center gap-2">
                        <flux:heading size="lg">{{ $area->name }}</flux:heading>
                        <flux:badge size="sm" :color="!$area->is_active ? 'zinc' : ($area->large_only ? 'amber' : 'teal')">{{ !$area->is_active ? __('Inactive') : ($area->large_only ? __('Large jobs only') : __('Full service')) }}</flux:badge>
                        <flux:button type="button" class="ml-auto" size="sm" wire:click="edit({{ $area->id }})" :aria-label="__('Edit :name', ['name'=>$area->name])">{{ __('Edit') }}</flux:button>
                    </div>
                    <dl class="grid grid-cols-2 gap-3 text-sm">
                        @foreach ([__('Sales reps') => $area->salespeople->intersect($reps), __('Project managers') => $area->managers->intersect($pms)] as $label => $staff)
                            <div><dt class="text-zinc-500">{{ $label }}</dt><dd class="font-medium">{{ $staff->pluck('name')->implode(', ') ?: __('Unassigned') }}</dd></div>
                        @endforeach
                    </dl>
                    <details class="border-t border-zinc-200 pt-3 text-sm">
                        <summary class="cursor-pointer font-semibold">{{ $area->postalCodes->count() }} {{ __('ZIP codes') }}</summary>
                        <p class="mt-2 leading-7 tabular-nums">{{ $area->postalCodes->pluck('postal_code')->implode(' · ') }}</p>
                    </details>
                </article>
            @empty
                <flux:text>{{ __('Add a territory to assign ZIP codes and staff.') }}</flux:text>
            @endforelse
        </div>
    @endif
</section>
