<?php

use App\Enums\Permission;
use App\Models\Project;
use App\Notifications\ProjectNotice;
use App\Support\Access\Impersonation;
use App\Support\Projects\JobJourneyStep;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * The bell in the header (decision 91): how many notices the signed-in person
 * has not seen, and a short list of their latest, each a link.
 *
 * A notice belongs to one person and only that person's are ever read here.
 * Opening the list marks them seen, except while an Owner is viewing
 * Backoffice as that person: looking on their behalf must not use up their
 * notices.
 */
new class extends Component {
    /** How many of the latest notices the list shows. */
    public const int SHOWN = 10;

    /**
     * The notices that were unseen when the list was last opened, so they can
     * still be marked "New" in the list that marks them seen.
     *
     * @var list<string>
     */
    #[Locked]
    public array $newIds = [];

    #[Computed]
    public function unseen(): int
    {
        return Auth::user()->unreadNotifications()->count();
    }

    /**
     * @return Collection<int, DatabaseNotification>
     */
    #[Computed]
    public function notices(): Collection
    {
        return Auth::user()->notifications()->limit(self::SHOWN)->get();
    }

    /** @return Collection<int, Project> */
    #[Computed]
    public function handoffs(): Collection
    {
        $ids = $this->notices->where('data.kind', ProjectNotice::READY_FOR_PRODUCTION)->pluck('data.project_id');
        if ($ids->isEmpty()) {
            return collect();
        }

        $viewer = Auth::user();

        return Project::query()->visibleOnJourneyTo($viewer)->standing()->releasedToProduction()
            ->whereIn('location_id', $viewer->locationsWhere(Permission::ProductionAccess)->modelKeys())
            ->whereHas('handoff')->whereKey($ids->all())->with(['account', 'location'])->get()->keyBy('id');
    }

    /**
     * The list was opened: remember which notices were new, then mark them seen.
     */
    public function open(Impersonation $impersonation): void
    {
        $user = Auth::user();

        $this->newIds = $user->unreadNotifications()->limit(self::SHOWN)->pluck('id')->all();

        if (! $impersonation->isActive()) {
            $user->unreadNotifications()->update(['read_at' => now()]);
        }

        unset($this->unseen, $this->notices);
    }
}; ?>

<div data-test="notification-bell">
    <flux:dropdown position="bottom" align="end">
        <flux:button variant="ghost" size="sm" icon="bell" wire:click="open" :aria-label="$this->unseen > 0 ? trans_choice('{1} Notices, 1 new|[2,*] Notices, :count new', $this->unseen, ['count' => $this->unseen]) : __('Notices')" data-test="notification-bell-button">
            @if ($this->unseen > 0)
                {{-- On a phone the count sits on the bell, so the top bar fits the screen. --}}
                <span class="rounded-full bg-banana px-1.5 text-xs font-semibold tabular-nums text-ink max-sm:absolute max-sm:-top-1 max-sm:-right-1 max-sm:px-1 max-sm:text-[10px] max-sm:leading-4" data-test="notification-count">{{ $this->unseen > 99 ? '99+' : $this->unseen }}</span>
            @endif
        </flux:button>

        <flux:menu class="w-80 max-w-[90vw]">
            <div class="px-2 py-1.5">
                <flux:heading>{{ __('Notices') }}</flux:heading>
            </div>

            <flux:menu.separator />

            @forelse ($this->notices as $notice)
                @php
                    $message = $notice->data['message'] ?? __('You have a notice.');
                    $url = $notice->data['url'] ?? route('dashboard');
                    if (($notice->data['kind'] ?? null) === ProjectNotice::READY_FOR_PRODUCTION) {
                        $job = $this->handoffs->get($notice->data['project_id'] ?? null);
                        $url = $job === null ? route('dashboard') : JobJourneyStep::reviewHandoffUrl($job);
                        $message = match (true) {
                            $job === null => __('This handoff is no longer available.'),
                            $job->production_manager_id !== null => __(':customer at :location has a Production Manager: :manager.', ['customer' => $job->account->display_name, 'location' => $job->location->name, 'manager' => $job->production_manager_name]),
                            default => __('Review handoff for :customer at :location.', ['customer' => $job->account->display_name, 'location' => $job->location->name]),
                        };
                    }
                @endphp
                <flux:menu.item
                    wire:key="notice-{{ $notice->id }}"
                    :href="$url"
                    wire:navigate
                    class="!h-auto items-start whitespace-normal py-2"
                    data-test="notice"
                >
                    <span class="flex flex-col gap-0.5 text-start">
                        <span>
                            @if (in_array($notice->id, $newIds, true))
                                <span class="font-semibold" data-test="notice-new">{{ __('New') }}:</span>
                            @endif
                            {{ $message }}
                        </span>
                        <span class="text-xs opacity-70">{{ $notice->created_at?->diffForHumans() }}</span>
                    </span>
                </flux:menu.item>
            @empty
                <div class="px-2 py-3 text-sm" data-test="notice-empty">{{ __('Nothing yet.') }}</div>
            @endforelse
        </flux:menu>
    </flux:dropdown>
</div>
