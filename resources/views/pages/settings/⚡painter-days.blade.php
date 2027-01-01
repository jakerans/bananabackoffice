<?php

use App\Actions\Audit\RecordAuditEvent;
use App\Actions\ContactCenter\PainterDays;
use App\Enums\AuditAction;
use App\Enums\Permission;
use App\Models\Location;
use App\Models\PainterDay;
use App\Support\Queue\CallingHours;
use Flux\Flux;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

return new #[Title('Painter for a Day')] class extends Component {
    #[Locked]
    public int $locationId;
    public string $price = '';
    public int $minutes = 5;
    public ?int $area = null;
    public ?int $painter = null;
    public string $date = '';

    public function mount(Location $location): void
    {
        $this->locationId = $location->id;
        $office = $this->office();
        $this->price = $office->painter_day_price_cents ? number_format($office->painter_day_price_cents / 100, 2, '.', '') : '';
        $this->minutes = $office->painter_hold_minutes;
    }

    private function office(bool $lock = false): Location
    {
        $office = Location::query()->when($lock, fn ($query) => $query->lockForUpdate())->findOrFail($this->locationId);
        $this->authorize(Permission::ManageTerritories, $office);

        return $office;
    }

    public function savePrice(): void
    {
        $this->validate(['price' => 'required|numeric|decimal:0,2|min:0.01|max:999999.99', 'minutes' => 'required|integer|min:1|max:1440']);
        DB::transaction(function (): void {
            $office = $this->office(true);
            $this->authorize(Permission::ManagePricing);
            $settings = ['painter_day_price_cents' => (int) round((float) $this->price * 100), 'painter_hold_minutes' => $this->minutes];
            $before = $office->only(array_keys($settings));
            $office->forceFill($settings)->save();
            app(RecordAuditEvent::class)->handle(AuditAction::PainterDaySettings, $office, Auth::user(), before: $before, after: $settings, location: $office);
        });
        Flux::toast(text: __('Day price and hold updated.'));
    }

    public function publish(PainterDays $days): void
    {
        $this->validate(['area' => 'required|integer', 'painter' => 'required|integer', 'date' => 'required|date_format:Y-m-d']);
        $days->publish(Auth::user() ?? abort(403), $this->office()->id, (int) $this->area, (int) $this->painter, $this->date);
        $this->reset('date');
        Flux::toast(text: __('Painter day added.'));
    }

    public function withdraw(int $id): void
    {
        DB::transaction(function () use ($id): void {
            $office = $this->office(true);
            $day = PainterDay::query()->whereRelation('territory', 'location_id', $office->id)->lockForUpdate()->findOrFail($id);
            if ($day->occupied()) {
                throw ValidationException::withMessages(['schedule' => __('This date is held or booked. Refresh availability.')]);
            }
            $day->forceFill(['available' => false])->save();
            app(RecordAuditEvent::class)->handle(AuditAction::PainterDayAvailability, $office, Auth::user(), after: ['day' => $id, 'available' => false], location: $office);
        });
    }

    /** @return array<string, mixed> */
    public function with(): array
    {
        $office = $this->office();
        $today = now(CallingHours::timezoneFor($office))->toDateString();

        return [
            'office' => $office,
            'areas' => $office->territories()->where('is_active', true)->where('large_only', false)->orderBy('name')->get(),
            'roster' => app(PainterDays::class)->roster($office),
            'days' => PainterDay::query()->whereRelation('territory', 'location_id', $office->id)
                ->where('available', true)->where('work_date', '>=', $today)->with(['territory', 'subcontractor', 'bookings'])->orderBy('work_date')->get(),
        ];
    }
};
?>

<section class="mx-auto max-w-5xl space-y-6">
    <flux:button variant="ghost" icon="arrow-left" :href="route('settings.territories', ['location' => $office->id])" wire:navigate>{{ __('Territory Manager') }}</flux:button>
    <div>
        <flux:heading size="xl" level="1">{{ __('Painter for a Day') }} · {{ $office->name }}</flux:heading>
        <flux:text>{{ __('One painter per day, 8 AM–5 PM local time. Each date can be offered in one territory.') }}</flux:text>
    </div>
    <div class="rounded-xl border border-zinc-200 p-5 dark:border-zinc-700">
        @can(\App\Enums\Permission::ManagePricing)
            <form wire:submit="savePrice" class="flex flex-wrap items-end gap-4">
                <flux:input class="flex-1" wire:model="price" label="Pre-tax day price ($)" type="number" step="0.01" min="0.01" required />
                <flux:input class="flex-1" wire:model="minutes" label="Hold (minutes)" type="number" min="1" max="1440" required />
                <flux:button type="submit">{{ __('Save terms') }}</flux:button>
            </form>
        @else
            <flux:heading>{{ $office->painter_day_price_cents ? '$'.number_format($office->painter_day_price_cents / 100, 2) : __('Ask a pricing manager to set the day price') }} · {{ $office->painter_hold_minutes }} {{ __('minute hold') }}</flux:heading>
        @endcan
        <flux:text class="mt-2">{{ __('The deposit is 75% of the day price. Changing terms requires a fresh quote on open holds.') }}</flux:text>
    </div>
    <form wire:submit="publish" class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4 lg:items-end">
        <flux:select wire:model="area" label="Full-service territory" placeholder="Choose territory">
            @foreach ($areas as $option)
                <flux:select.option :value="$option->id">{{ $option->name }}</flux:select.option>
            @endforeach
        </flux:select>
        <flux:select wire:model="painter" label="Active painter" placeholder="Choose painter">
            @foreach ($roster as $sub)
                <flux:select.option :value="$sub->id">{{ $sub->business_name }}</flux:select.option>
            @endforeach
        </flux:select>
        <flux:input wire:model="date" type="date" label="Work date" />
        <flux:button type="submit" variant="primary" icon="plus">{{ __('Add day') }}</flux:button>
    </form>
    @if ($roster->isEmpty())
        <flux:text>{{ __('No active subcontractors meet the compliance requirements at this location.') }}</flux:text>
    @endif
    <flux:error name="schedule" />
    <flux:heading size="lg">{{ __('Upcoming days') }}</flux:heading>
    <div class="divide-y divide-zinc-200 dark:divide-zinc-700">
        @forelse ($days as $day)
            <div wire:key="day-{{ $day->id }}" class="flex flex-wrap items-center gap-3 py-3">
                <strong>{{ \Carbon\CarbonImmutable::parse($day->work_date)->format('D, M j, Y') }}</strong>
                <span class="flex-1">{{ $day->subcontractor->business_name }} · {{ $day->territory->name }}</span>
                @if ($day->bookings->whereNotNull('confirmed_at')->isNotEmpty())
                    <flux:badge color="green">{{ __('Booked') }}</flux:badge>
                @elseif ($day->occupied())
                    <flux:badge color="amber">{{ __('Held') }}</flux:badge>
                @else
                    <flux:badge>{{ $day->territory->is_active && ! $day->territory->large_only && $roster->contains($day->subcontractor) ? __('Open') : __('Unavailable') }}</flux:badge>
                    <flux:button size="sm" wire:click="withdraw({{ $day->id }})">{{ __('Withdraw') }}</flux:button>
                @endif
            </div>
        @empty
            <flux:text>{{ __('No upcoming days. Add a date to make it available to setters.') }}</flux:text>
        @endforelse
    </div>
</section>
