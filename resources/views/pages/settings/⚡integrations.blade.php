<?php

use App\Actions\QuickBooks\DisconnectQuickBooks;
use App\Actions\QuickBooks\ShareQuickBooks;
use App\Enums\Permission;
use App\Models\Location;
use App\Models\QuickBooksConnection;
use App\Support\QuickBooks\QuickBooksClient;
use App\Support\QuickBooks\QuickBooksUnavailable;
use App\Support\Twilio\TwilioConnection;
use Flux\Flux;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

/** The Owner connects a company once, then maps its tracking locations. */
return new #[Title('Integrations')] class extends Component
{
    #[Locked]
    public ?int $disconnectingId = null;

    /** @var array{verified: bool, message: string, lines: array<string,string>}|null */
    #[Locked]
    public ?array $twilioResult = null;

    public function checkTwilio(TwilioConnection $connection): void
    {
        $this->authorize(Permission::ManageLocations);
        $this->twilioResult = $connection->check();
    }

    /**
     * Active Locations and those being set up, so a new Location's QuickBooks
     * company can be connected before it is switched on (decision 224).
     *
     * @return Collection<int, Location>
     */
    #[Computed]
    public function locations(): Collection
    {
        return Location::query()->where(fn ($query) => $query->where('is_active', true)->orWhereNull('opened_at'))->orderBy('name')->get();
    }

    /**
     * @return Collection<int, QuickBooksConnection>
     */
    #[Computed]
    public function connections(): Collection
    {
        return QuickBooksConnection::query()->get()->keyBy('location_id');
    }

    #[Locked]
    public ?int $companyOffice = null;

    #[Locked]
    public string $companyHash = '';

    /** @var array<int|string,string> */
    #[Locked]
    public array $departments = [];

    public int $otherOffice = 0;

    public string $firstTag = '';

    public string $secondTag = '';

    public function openSharing(int $id, ShareQuickBooks $share): void
    {
        $this->resetValidation();
        $this->reset('departments', 'firstTag', 'secondTag', 'otherOffice');
        $owner = Location::query()->findOrFail($id);
        $this->authorize('update', $owner);
        $this->companyOffice = $id;
        $this->companyHash = hash('sha256', QuickBooksConnection::query()->where('location_id', $id)->firstOrFail()->realm_id);
        try {
            $this->departments = $share->departments($owner, Auth::user());
        } catch (QuickBooksUnavailable $e) {
            $this->addError('mapping', $e->getMessage());

            return;
        }
        Flux::modal('share-company')->show();
    }

    public function mapBooks(ShareQuickBooks $share): void
    {
        $owner = Location::query()->findOrFail($this->companyOffice ?? abort(404));
        $other = $this->locations->firstWhere('id', $this->otherOffice);
        if (! $other) {
            $this->addError('mapping', __('Choose a second operating location.'));

            return;
        }
        try {
            $share->handle($owner, $other, $this->firstTag, $this->secondTag, Auth::user(), $this->companyHash);
        } catch (QuickBooksUnavailable $e) {
            $this->addError('mapping', $e->getMessage());

            return;
        }
        Flux::modal('share-company')->close();
        Flux::toast(text: __('Shared QuickBooks locations saved.'));
    }

    public function openDisconnect(int $locationId): void
    {
        $location = Location::query()->findOrFail($locationId);
        $this->authorize('update', $location);

        $this->disconnectingId = $location->id;
        Flux::modal('disconnect-quickbooks')->show();
    }

    public function disconnect(DisconnectQuickBooks $disconnectQuickBooks): void
    {
        $location = Location::query()->findOrFail($this->disconnectingId ?? abort(404));

        $disconnectQuickBooks->handle($location, Auth::user());

        $this->reset('disconnectingId');
        unset($this->connections);

        Flux::modal('disconnect-quickbooks')->close();
        Flux::toast(variant: 'success', text: __('QuickBooks is disconnected from :location.', ['location' => $location->name]));
    }
}; ?>

<section class="mx-auto flex w-full max-w-4xl flex-col gap-6" data-test="integrations">
    @php
        $status = session('quickbooks_status');
        $timezone = (string) config('app.display_timezone');
    @endphp

    <div>
        <flux:heading size="xl" level="1">{{ __('Integrations') }}</flux:heading>
        <flux:subheading>{{ __('Other systems Backoffice works with.') }}</flux:subheading>
    </div>

    @if (is_array($status))
        <flux:callout :color="['success' => 'green', 'warning' => 'amber'][$status['variant']] ?? 'rose'" icon="information-circle" data-test="quickbooks-status">
            <flux:callout.text>{{ $status['text'] }}</flux:callout.text>
        </flux:callout>
    @endif

    <div class="flex flex-col gap-4 rounded-xl border border-zinc-200 bg-card p-5" data-test="quickbooks">
        <div>
            <flux:heading size="lg" level="2">{{ __('QuickBooks Online') }}</flux:heading>
            <flux:subheading>
                {{ __('Connect a company once. For shared books, choose two different tracking locations from that company. Each operating location keeps its own projects and permissions.') }}
            </flux:subheading>
        </div>

        @if (! QuickBooksClient::isConfigured())
            <flux:callout icon="key" color="zinc" data-test="quickbooks-not-configured">
                <flux:callout.text>{{ __('QuickBooks is not set up on this server yet: the app\'s keys from Intuit go in the server\'s settings first.') }}</flux:callout.text>
            </flux:callout>
        @elseif (QuickBooksClient::isSandbox())
            <flux:text class="text-sm" data-test="quickbooks-sandbox">{{ __('This server reads Intuit\'s test companies, with made-up numbers.') }}</flux:text>
        @endif

        @if ($this->locations->isEmpty())
            <flux:text data-test="quickbooks-no-locations">
                {{ __('There are no Locations to connect yet.') }}
                <flux:link :href="route('settings.locations')" wire:navigate>{{ __('Add a Location first') }}</flux:link>
            </flux:text>
        @endif

        <ul class="flex flex-col divide-y divide-zinc-200">
            @foreach ($this->locations as $location)
                @php
                    $mapping=DB::table('quickbooks_locations')->where('location_id',$location->id)->first();
                    $connection = $this->connections->get($mapping->owner_id??$location->id);
                @endphp
                <li wire:key="quickbooks-{{ $location->id }}" class="flex flex-col gap-2 py-3 first:pt-0 last:pb-0 sm:flex-row sm:items-center sm:justify-between" data-test="quickbooks-location-{{ $location->id }}">
                    <div class="flex flex-col gap-1">
                        <span class="font-semibold text-ink">{{ $location->name }}@if ($location->isBeingSetUp()) <span class="font-normal text-zinc-500">{{ __("(being set up)") }}</span>@endif</span>
                        @if($mapping)<flux:text>{{ __('Shared books') }} · {{ $mapping->department_name }}</flux:text>@endif
                        @if ($connection === null)
                            <span class="text-sm text-zinc-500">{{ __('Not connected') }}</span>
                        @else
                            <span class="text-sm text-zinc-600">
                                {{ __('Connected to :company by :name on :date.', ['company' => $connection->company_name ?? __('its QuickBooks company'), 'name' => $connection->connected_by_name ?? __('someone'), 'date' => $connection->connected_at->timezone($timezone)->format('j F Y')]) }}
                            </span>
                            @if ($connection->needsReconnecting())
                                <flux:badge size="sm" color="rose" class="self-start">{{ __('Needs connecting again') }}</flux:badge>
                            @endif
                        @endif
                    </div>

                    <div class="flex flex-wrap gap-2">
                        @if(!$mapping && $connection)<flux:button size="sm" wire:click="openSharing({{ $location->id }})">{{ __('Share company') }}</flux:button>@endif
                        @if ((!$mapping || $mapping->owner_id==$location->id) && QuickBooksClient::isConfigured())
                            <flux:button size="sm" :href="route('quickbooks.connect', $location)" :variant="$connection === null ? 'primary' : 'filled'" data-test="quickbooks-connect-{{ $location->id }}">
                                {{ $connection === null ? __('Connect') : __('Connect again') }}
                            </flux:button>
                        @endif
                        @if ($connection !== null && (!$mapping || $mapping->owner_id==$location->id))
                            <flux:button size="sm" variant="ghost" wire:click="openDisconnect({{ $location->id }})" data-test="quickbooks-disconnect-{{ $location->id }}">{{ __('Disconnect') }}</flux:button>
                        @endif
                    </div>
                </li>
            @endforeach
        </ul>
    </div>

    <div class="flex flex-col gap-4 rounded-xl border border-zinc-200 bg-card p-5" data-test="twilio">
        <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
            <div>
                <flux:heading size="lg" level="2">{{ __('Twilio') }}</flux:heading>
                <flux:subheading>{{ __('Check the six local lines for Albuquerque and Four Corners. Backoffice cannot place calls, send texts or change routing.') }}</flux:subheading>
            </div>
            @if (TwilioConnection::isConfigured())
                <flux:button size="sm" wire:click="checkTwilio" wire:loading.attr="disabled" wire:target="checkTwilio">
                    {{ __('Check connection') }}
                </flux:button>
            @endif
        </div>
        @if (! TwilioConnection::isConfigured())
            <flux:text>{{ __('The read-only Twilio credentials have not been set up on this server.') }}</flux:text>
        @endif
        <div role="status" aria-live="polite">
            <span wire:loading wire:target="checkTwilio">{{ __('Checking Twilio…') }}</span>
            @if ($twilioResult !== null)
                <div wire:loading.remove wire:target="checkTwilio">
                    <flux:callout :color="$twilioResult['verified'] ? 'green' : 'amber'">
                        <flux:callout.text>{{ $twilioResult['message'] }}</flux:callout.text>
                    </flux:callout>
                    <ul class="divide-y divide-zinc-200">
                        @foreach ($twilioResult['lines'] as $label => $status)
                            <li class="flex flex-wrap justify-between gap-2 py-2 text-sm">
                                <span class="font-medium text-ink">{{ $label }}</span>
                                <span>{{ $status }}</span>
                            </li>
                        @endforeach
                    </ul>
                </div>
            @endif
        </div>
    </div>

    <flux:error name="mapping"/>
    <x-confirmation-modal name="share-company" :title="__('Share QuickBooks company?')" :description="__('Use one company for new transactions and refresh both locations’ reports. This will not migrate previous transactions. Check both tracking locations before saving.')" action="mapBooks" :confirm-label="__('Save mapping')" error="mapping">
        @if(count($departments)<2)<flux:text>{{ __('Enable location tracking in QuickBooks and create both locations first.') }}</flux:text>@endif
        <flux:select wire:model="firstTag" :label="$this->locations->firstWhere('id',$companyOffice)?->name??__('Connected location')" required>
            <option value="">{{ __('Select QuickBooks location') }}</option>
            @foreach($departments as $key=>$name)<option value="{{ $key }}">{{ $name }}</option>@endforeach
        </flux:select>
        <flux:select wire:model="otherOffice" :label="__('Second Backoffice location')" required>
            <option value="0">{{ __('Select location') }}</option>
            @foreach($this->locations as $office)@if($office->id!==$companyOffice && !$this->connections->has($office->id))<option value="{{ $office->id }}">{{ $office->name }}</option>@endif @endforeach
        </flux:select>
        <flux:select wire:model="secondTag" :label="__('Second QuickBooks location')" required>
            <option value="">{{ __('Select QuickBooks location') }}</option>
            @foreach($departments as $key=>$name)<option value="{{ $key }}">{{ $name }}</option>@endforeach
        </flux:select>
    </x-confirmation-modal>
    <x-confirmation-modal
        name="disconnect-quickbooks"
        :title="__('Disconnect QuickBooks?')"
        :description="__('Disconnecting stops sync for every location using this connection. Reconnect the same company to resume.')"
        action="disconnect"
        :confirm-label="__('Disconnect')"
    />
</section>
