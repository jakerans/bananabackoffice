<?php

use App\Actions\Leads\QualifyLead;
use App\Actions\Leads\StartWorkingLead;
use App\Actions\Leads\UpdateLeadDetails;
use App\Enums\LeadStatus;
use App\Models\Lead;
use App\Models\LeadCadence;
use App\Models\ProjectSize;
use App\Models\Service;
use App\Support\Addresses\StructuredAddress;
use App\Support\Leads\ServiceSelection;
use App\Support\Queue\QueueEligibility;
use App\Support\ServiceAreas\TerritoryCoverage;
use Flux\Flux;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;

return new class extends Component {
    #[Locked]
    public int $leadId;
    #[Locked]
    public int $version;
    #[Locked]
    public ?string $holdToken = null;
    #[Locked]
    public string $details;
    public string $zip = '';
    public string $street = '';
    public string $unit = '';
    public string $city = '';
    public string $state = '';
    public ?int $sizeId = null;
    public ?int $serviceId = null;
    public bool $linking = false;

    public function mount(Lead $lead, ?string $holdToken = null): void
    {
        app(QueueEligibility::class)->authorizeWorkspace(Auth::user() ?? abort(403));
        $this->authorize('view', $lead);
        $this->leadId = $lead->id;
        $this->holdToken = $holdToken;
        $this->fillJob($lead->refresh());
    }

    private function fingerprint(Lead $lead): string
    {
        return hash('sha256', json_encode([$lead->property_id, $lead->inquiry_address, $lead->project_size_id,
            $lead->services->modelKeys(), $lead->primaryService()?->id], JSON_THROW_ON_ERROR));
    }

    private function fillJob(Lead $lead): void
    {
        $this->version = $lead->lifecycle_version;
        $this->details = $this->fingerprint($lead);
        $this->sizeId = $lead->project_size_id;
        $this->serviceId = $lead->primaryService()?->id;
        $address = $lead->property ? StructuredAddress::ofProperty($lead->property) : StructuredAddress::ofLead($lead);
        $this->zip = (string) $address?->postalCode;
        $this->street = (string) $address?->line1;
        $this->unit = (string) $address?->line2;
        $this->city = (string) $address?->city;
        $this->state = (string) $address?->state;
    }

    private function job(): Lead
    {
        $actor = Auth::user() ?? abort(403);
        $lead = Lead::query()->lockForUpdate()->findOrFail($this->leadId);
        abort_unless(app(QueueEligibility::class)->mayWork($actor, $lead), 403);
        $cadence = LeadCadence::query()->where('lead_id', $lead->id)->where('hold_token', $this->holdToken)->where('held_by_user_id', $actor->id)->lockForUpdate()->first();
        if (! $this->holdToken || ! $cadence?->isHeldAt(now()) || $this->version !== $lead->lifecycle_version || $this->details !== $this->fingerprint($lead)) {
            throw ValidationException::withMessages(['stale' => __('The queue hold or lead changed. Reopen the lead before saving.')]);
        }

        return $lead;
    }

    public function saveJob(): void
    {
        DB::transaction(function (): void {
            $lead = $this->job();
            $this->validate(['sizeId' => 'required|integer', 'serviceId' => 'required|integer']);
            $address = StructuredAddress::ofLead($lead);
            if (! $lead->property_id) {
                $this->validate(['street' => 'required|string|max:150', 'unit' => 'nullable|string|max:100', 'city' => 'required|string|max:80', 'state' => 'required|alpha:ascii|size:2', 'zip' => ['required', 'regex:/^\d{5}(-\d{4})?$/']]);
                $address = StructuredAddress::manual($this->street, $this->unit, $this->city, strtoupper($this->state), $this->zip);
            }
            $primary = Service::query()->active()->findOrFail($this->serviceId);
            $services = ServiceSelection::fromIds([...$lead->services->modelKeys(), $primary->id], $primary->id);
            app(UpdateLeadDetails::class)->handle($lead, [
                'name' => $lead->inquiry_name, 'phone' => $lead->inquiry_phone, 'email' => $lead->inquiry_email,
                'business_name' => $lead->inquiry_business_name, 'message' => $lead->inquiry_message,
            ], $lead->channel, $lead->leadSource, $lead->marketingSource, ProjectSize::query()->findOrFail($this->sizeId), $services, $address);
        });
        $this->saved();
        Flux::toast(text: __('Job details saved.'));
    }

    public function qualify(): void
    {
        DB::transaction(function (): void {
            $lead = $this->job();
            $actor = Auth::user() ?? abort(403);
            if ($lead->status === LeadStatus::New) {
                $this->authorize('startWorking', $lead);
                app(StartWorkingLead::class)->handle($lead, $actor, $this->version);
                $lead->refresh();
            }
            $this->authorize('changeStatus', $lead);
            app(QualifyLead::class)->handle($lead, $actor, $lead->lifecycle_version);
        });
        $this->saved();
    }

    #[On('workspace-linked.{leadId}')]
    public function saved(): void
    {
        $lead = Lead::query()->findOrFail($this->leadId);
        $this->authorize('view', $lead);
        $this->linking = false;
        $this->fillJob($lead);
        $this->dispatch('qualification-saved.'.$this->leadId);
        $this->dispatch('lead-changed')->to('pages::leads.appointment');
    }

    /** @return array<string,mixed> */
    public function with(): array
    {
        app(QueueEligibility::class)->authorizeWorkspace(Auth::user() ?? abort(403));
        $lead = Lead::query()->findOrFail($this->leadId);
        $this->authorize('view', $lead);
        $sizes = ProjectSize::query()->ordered()->get();
        $match = TerritoryCoverage::lookup($this->zip, $sizes->find($this->sizeId)?->key);
        $different = $match->territory && $match->territory->location_id !== $lead->location_id;

        return ['match'=>$match, 'different'=>$different, 'lead'=>$lead, 'sizes'=>$sizes, 'services'=>Service::query()->active()->ordered()->get()];
    }
}; ?>

<div class="space-y-3 rounded-xl bg-cream p-3 text-sm text-zinc-900">
    <strong>{{ __('Qualify the job') }}</strong>
    <p>{{ __('“What would you like painted? How many surfaces, what condition and how high? Any special prep, equipment or finishes? When do you need it done? What’s the full job address?”') }}</p>
    <div class="flex flex-wrap items-center gap-3">
        <div class="w-32">
            <flux:input size="sm" label="Job ZIP" wire:model.live.debounce.300ms="zip" inputmode="numeric" maxlength="10" autocomplete="off" />
        </div>
        <div class="min-w-0 flex-1" role="status">
            <strong>{{ $match->label }}</strong>
            @if ($match->issue)
                <p>{{ $match->issue }}</p>
            @endif
            @if ($different)
                <p>{{ __('Review the lead’s location before booking.') }}</p>
            @endif
            <p class="text-zinc-600">{{ __('Preview only. Booking uses the saved property and project size.') }}</p>
        </div>
    </div>
    @if ($holdToken && in_array($lead->status, [LeadStatus::New, LeadStatus::Working, LeadStatus::Qualified], true))
        @foreach (['stale', 'lead', 'status', 'serviceIds', 'primaryServiceId', 'qualification'] as $field)
            <flux:error :name="$field" />
        @endforeach
        @can('update', $lead)
            <details @if (! $lead->property_id) open @endif>
                <summary class="cursor-pointer font-semibold">{{ __('Address, service and size') }}</summary>
                <form wire:submit="saveJob" class="mt-3 space-y-3">
                    @if ($lead->property_id)
                        <p>{{ $lead->property?->address }}</p>
                    @else
                        <flux:input wire:model="street" label="Street" />
                        <flux:input wire:model="unit" label="Unit (optional)" />
                        <div class="grid grid-cols-2 gap-2">
                            <flux:input wire:model="city" label="City" />
                            <flux:input wire:model="state" label="State" maxlength="2" />
                        </div>
                    @endif
                    <flux:select wire:model="serviceId" label="Primary service" placeholder="Choose service">
                        @foreach ($services as $service)
                            <flux:select.option :value="$service->id">{{ $service->name }}</flux:select.option>
                        @endforeach
                    </flux:select>
                    <flux:select wire:model.live="sizeId" label="Project size" placeholder="Choose size">
                        @foreach ($sizes as $size)
                            <flux:select.option :value="$size->id">{{ $size->name }} · {{ $size->rangeLabel() }}</flux:select.option>
                        @endforeach
                    </flux:select>
                    <flux:button type="submit" class="w-full">{{ __('Save job details') }}</flux:button>
                </form>
            </details>
        @endcan
        @can('resolveCustomer', $lead)
            <flux:button size="sm" wire:click="$set('linking', true)">{{ $lead->property_id ? __('Review customer and property') : __('Link customer and property') }}</flux:button>
            <flux:modal wire:model.self="linking" class="w-full max-w-3xl">
                @if ($linking)
                    <livewire:pages::leads.customer :lead="$lead" :workspace="true" :key="'resolve-'.$lead->id" />
                @endif
            </flux:modal>
        @endcan
        @if ($lead->status === LeadStatus::Qualified)
            <flux:badge color="green">{{ __('Qualified') }}</flux:badge>
        @elseif (empty(array_diff($lead->qualificationGaps(), $lead->status === LeadStatus::New ? ['assignee'] : [])))
            @can($lead->status === LeadStatus::New ? 'startWorking' : 'changeStatus', $lead)
                <flux:button variant="primary" wire:click="qualify">{{ $lead->status === LeadStatus::New ? __('Start work and qualify') : __('Qualify lead') }}</flux:button>
            @endcan
        @else
            <p>{{ __('Still needed') }} · {{ implode(', ', $lead->qualificationGaps()) }}</p>
        @endif
    @endif
</div>
