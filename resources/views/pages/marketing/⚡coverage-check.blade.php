<?php

use App\Models\Lead;
use App\Support\Queue\QueueEligibility;
use App\Support\ServiceAreas\TerritoryCoverage;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Locked;
use Livewire\Component;

return new class extends Component {
    #[Locked]
    public int $leadId;
    public string $zip = '';

    public function mount(Lead $lead): void
    {
        app(QueueEligibility::class)->authorizeWorkspace(Auth::user() ?? abort(403));
        $this->authorize('view', $lead);
        $this->leadId = $lead->id;
        $this->zip = (string) ($lead->property_id ? $lead->property?->address_postal_code : $lead->address_postal_code);
    }

    /** @return array<string,mixed> */
    public function with(): array
    {
        app(QueueEligibility::class)->authorizeWorkspace(Auth::user() ?? abort(403));
        $lead = Lead::query()->findOrFail($this->leadId);
        $this->authorize('view', $lead);
        $match = TerritoryCoverage::lookup($this->zip,$lead->projectSize?->key);
        $different = $match->territory && $match->territory->location_id !== $lead->location_id;

        return ['match'=>$match, 'different'=>$different];
    }
}; ?>

<div class="flex flex-wrap items-center gap-4 rounded-xl bg-cream p-3">
    <div class="w-32">
        <flux:input size="sm" label="Job ZIP" wire:model.live.debounce.300ms="zip" inputmode="numeric" maxlength="10" autocomplete="off" />
    </div>
    <div class="min-w-0 flex-1 text-sm" role="status">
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
