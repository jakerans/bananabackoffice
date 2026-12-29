<?php

use App\Notifications\AppointmentBooked;
use App\Notifications\AppointmentChanged;
use App\Notifications\AttentionNotice;
use App\Notifications\EstimateShared;
use App\Notifications\ProjectNotice;
use App\Support\Attention\BellNotices;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithPagination;

return new #[Title('Notice history')] class extends Component {
    use WithPagination;

    public const array GROUPS = [
        'Appointments' => [AppointmentBooked::class, AppointmentChanged::class],
        'Estimates' => [EstimateShared::class],
        'Jobs' => [ProjectNotice::class],
        'Needs attention' => [AttentionNotice::class],
    ];

    public string $group = '';

    public function updatedGroup(): void
    {
        $this->resetPage();
    }

    /** @return LengthAwarePaginator<int, DatabaseNotification> */
    #[Computed]
    public function notices(): LengthAwarePaginator
    {
        $query = Auth::user()->notifications();
        if ($this->group !== '') {
            $query->whereIn('type', self::GROUPS[$this->group] ?? []);
        }

        return $query->orderByDesc('id')->paginate(20);
    }

    /** @return array<string, array{message: string, url: string}> */
    #[Computed]
    public function rows(): array
    {
        return BellNotices::for(Auth::user(), collect($this->notices->items()));
    }
}; ?>

<section class="mx-auto flex max-w-5xl flex-col gap-5">
    <div class="flex flex-wrap items-end justify-between gap-4">
        <div>
            <flux:heading level="1" size="xl">{{ __('Notice history') }}</flux:heading>
            <flux:text>{{ __('Find an earlier update and return to the work it belongs to.') }}</flux:text>
        </div>
        <div class="w-full sm:w-60">
            <flux:select wire:model.live="group" :label="__('Work area')">
                <option value="">{{ __('All notices') }}</option>
                @foreach (array_keys($this::GROUPS) as $label)
                    <option value="{{ $label }}">{{ __($label) }}</option>
                @endforeach
            </flux:select>
        </div>
    </div>
    <div class="divide-y divide-zinc-200 rounded-xl border border-zinc-200 bg-card">
        @forelse ($this->notices as $notice)
            @php
                $row = $this->rows[$notice->id];
                $available = $row['url'] !== route('dashboard');
            @endphp
            <article wire:key="history-{{ $notice->id }}" class="flex flex-wrap items-center gap-x-6 gap-y-1 p-4 sm:px-6">
                <time class="text-sm tabular-nums text-zinc-600 sm:w-52" datetime="{{ $notice->created_at?->toAtomString() }}">
                    {{ $notice->created_at?->copy()->timezone(config('app.display_timezone'))->format('M j, Y · g:i A T') }}
                </time>
                @if ($available)
                    <a href="{{ $row['url'] }}" wire:navigate class="flex min-h-11 min-w-0 flex-1 basis-64 items-center justify-between gap-3 rounded-md font-medium wrap-anywhere text-wall-teal hover:underline">
                        {{ $row['message'] }}
                        <flux:icon.chevron-right variant="mini" class="shrink-0"/>
                    </a>
                @else
                    <p class="text-sm text-zinc-600">{{ $row['message'] }}</p>
                @endif
            </article>
        @empty
            <p class="p-6 text-zinc-600">{{ $group === '' ? __('No notices yet.') : __('No notices in this area. Choose All notices to see other updates.') }}</p>
        @endforelse
    </div>
    {{ $this->notices->links() }}
</section>
