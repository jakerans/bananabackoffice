<?php

use App\Actions\Projects\ResolveWorkPackageBlocker;
use App\Models\WorkPackageDailyUpdate;
use App\Support\Access\CurrentLocation;
use App\Support\Attention\MyWorkToday;
use Flux\Flux;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Locked;
use Livewire\Component;

return new class extends Component
{
    #[Locked]
    public ?int $resolvingId = null;

    public function openResolve(int $id): void
    {
        $blocker = $this->selectedBlocker($id, openOnly: true);
        $this->resolvingId = $blocker->id;
        Flux::modal('resolve-crew-blocker')->show();
    }

    public function confirmResolve(ResolveWorkPackageBlocker $resolve): void
    {
        abort_if($this->resolvingId === null, 404);
        $blocker = $this->selectedBlocker($this->resolvingId);
        $resolve->handle($blocker->workPackage->project, $blocker->work_package_id, $blocker->id, Auth::user());
        $this->resolvingId = null;
        Flux::modal('resolve-crew-blocker')->close();
        Flux::toast(variant: 'success', text: __('Blocker marked resolved.'));
    }

    private function selectedBlocker(int $id, bool $openOnly = false): WorkPackageDailyUpdate
    {
        $user = Auth::user();
        $context = app(CurrentLocation::class)->context($user);
        abort_if($context === null, 403);
        $query = (new MyWorkToday($user, $context))->assignedCrewUpdates();
        $blocker = $query->when($openOnly, fn ($entries) => $entries->openBlockers())->findOrFail($id);
        $this->authorize('resolveCrewBlocker', $blocker->workPackage->project);

        return $blocker;
    }
}; ?>

@inject('shell', \App\Support\Navigation\Shell::class)
@php
    $context = $shell->locationContext();
    $queueUrl = $shell->shortcutUrl('marketing.call_center.queue');
    $work = $context === null ? null : new MyWorkToday(auth()->user(), $context);
    $tasks = $work?->tasks() ?? [];
    $crewStarts = $work?->upcomingCrewStarts() ?? [];
    $crewUpdates = $work?->updatedCrewsToday() ?? [];
    $blockers = $work?->assignedCrewUpdates()->openBlockers()->with('workPackage.currentAward')->orderBy('work_day')->orderBy('id')->get() ?? collect();
    $blockerFinishLinks = $blockers->toBase()->unique('work_package_id')->mapWithKeys(fn ($entry) => [$entry->id => $work->crewFinishUrl($entry->workPackage)])
        ->filter()->diff(array_column($tasks, 'finishUrl'));
@endphp

<section aria-label="{{ __('Daily tasks and work lists') }}" class="flex flex-col gap-4 rounded-xl border border-zinc-200 bg-card p-5">
    @if ($blockers->isNotEmpty())
        <section aria-labelledby="open-crew-blockers">
            <h2 id="open-crew-blockers" class="font-nav text-lg font-bold text-ink">{{ __('Open crew blockers') }}</h2>
            <ul class="mt-2 flex flex-col gap-2">
                @foreach ($blockers as $blocker)
                    @php
                        $package = $blocker->workPackage;
                        $job = $package->project;
                        $url = route('customers.journey', ['account' => $job->account_id, 'project' => $job->id, 'stage' => 'production', 'queue' => 'home']).'#crew-blocker-'.$blocker->id;
                    @endphp
                    <li wire:key="crew-blocker-{{ $blocker->id }}" class="flex flex-wrap items-start justify-between gap-3 rounded-lg border border-amber-200 bg-amber-50 p-3">
                        <div class="flex min-w-0 flex-1 flex-col gap-1">
                            <flux:link :href="$url" wire:navigate class="font-semibold">{{ $job->customerAndJobNumber() }}</flux:link>
                            <p class="text-sm text-zinc-600">{{ $package->name }} · {{ $job->location->name }}</p>
                            <p class="whitespace-pre-line break-words text-sm font-medium text-ink">{{ $blocker->blocker }}</p>
                            <p class="text-sm text-zinc-700">{{ __('Owner · :name', ['name' => auth()->user()->name]) }} · {{ __('Reported :day', ['day' => $blocker->work_day->format('M j, Y')]) }}</p>
                        </div>
                        <div class="flex flex-wrap items-center gap-2">
                            <flux:button size="sm" wire:click="openResolve({{ $blocker->id }})">{{ __('Mark resolved') }}</flux:button>
                            @if (isset($blockerFinishLinks[$blocker->id]))
                                <flux:link class="text-sm" :href="$blockerFinishLinks[$blocker->id]" wire:navigate>{{ __('Mark crew work finished') }}</flux:link>
                            @endif
                        </div>
                    </li>
                @endforeach
            </ul>
        </section>
    @endif
    @if ($tasks !== [])
        <h2 class="font-nav text-lg font-bold text-ink">{{ __('Next customer tasks') }}</h2>
        <ul class="divide-y divide-zinc-200">
            @foreach ($tasks as $task)
                <li class="flex flex-wrap items-center justify-between gap-3 py-3">
                    <div class="min-w-0 flex-1 basis-64 wrap-anywhere">
                        <div class="font-semibold">
                            @if ($task['customerUrl'] !== null)
                                <flux:link :href="$task['customerUrl']" wire:navigate>{{ $task['customer'] }}</flux:link>
                            @else
                                {{ $task['customer'] }}
                            @endif
                        </div>
                        <flux:text size="sm">{{ $task['detail'] }}</flux:text>
                        @isset($task['status'])
                            <p class="mt-1 text-sm font-medium text-ink">{{ $task['status'] }}</p>
                        @endisset
                    </div>
                    <div class="flex max-w-full min-w-0 flex-col items-start gap-2 sm:items-end">
                        <flux:button size="sm" class="max-w-full h-auto! min-h-9 whitespace-normal! py-2 text-start wrap-anywhere" :variant="$loop->first ? 'primary' : 'outline'" :href="$task['url']" wire:navigate>{{ $task['action'] }}</flux:button>
                        @isset($task['finishUrl'])
                            <flux:link class="text-sm" :href="$task['finishUrl']" wire:navigate>{{ __('Mark crew work finished') }}</flux:link>
                        @endisset
                        @foreach ($task['otherVisits'] ?? [] as $visit)
                            <flux:button size="sm" class="max-w-full h-auto! min-h-9 whitespace-normal! py-2 text-start wrap-anywhere" :href="$visit['url']" wire:navigate>{{ $visit['action'] }} · {{ $visit['detail'] }}</flux:button>
                        @endforeach
                        @foreach ($task['callbacks'] ?? [] as $callback)
                            <flux:link class="text-sm" :href="$callback['url']" wire:navigate>{{ $callback['label'] }}</flux:link>
                        @endforeach
                    </div>
                </li>
            @endforeach
        </ul>
    @endif
    @can(\App\Enums\Permission::ProductionAccess)
        @if ($work?->awaitingCosts()->exists())
            <flux:link :href="route('production.awaiting-costs')" wire:navigate>{{ __('View all jobs awaiting costs') }}</flux:link>
        @endif
    @endcan
    @if ($crewStarts !== [])
        <section aria-label="{{ __('Upcoming crew starts') }}">
            <h2 class="font-nav text-lg font-bold text-ink">{{ __('Upcoming crew starts') }}</h2>
            <ul class="divide-y divide-zinc-200">
                @foreach ($crewStarts as $start)
                    <li class="flex flex-wrap items-center justify-between gap-2 py-2">
                        <div>
                            <span class="font-semibold text-ink">{{ $start['customer'] }}</span>
                            <flux:text size="sm">{{ $start['package'] }} · {{ $start['location'] }}</flux:text>
                        </div>
                        <div class="flex flex-col items-start gap-1 sm:items-end">
                            <span class="text-sm font-medium text-ink">{{ $start['date'] }}</span>
                            <flux:link class="text-sm" :href="$start['url']" wire:navigate>{{ __('View scheduled work') }}</flux:link>
                        </div>
                    </li>
                @endforeach
            </ul>
        </section>
    @endif
    @if ($crewUpdates !== [])
        <section aria-label="{{ __('Crew updates logged today') }}">
            <h2 class="font-nav text-lg font-bold text-ink">{{ __('Crew updates logged today') }}</h2>
            <ul class="divide-y divide-zinc-200">
                @foreach ($crewUpdates as $update)
                    <li class="flex flex-wrap items-center justify-between gap-2 py-2">
                        <div>
                            <span class="font-semibold text-ink">{{ $update['customer'] }}</span>
                            <flux:text size="sm">{{ $update['package'] }} · {{ __('Updated today by :name', ['name' => $update['author']]) }}</flux:text>
                        </div>
                        <div class="flex flex-wrap items-center gap-3">
                            <flux:link class="text-sm" :href="$update['url']" wire:navigate>{{ __('View daily update') }}</flux:link>
                            @isset($update['finishUrl'])
                                <flux:button size="sm" :href="$update['finishUrl']" wire:navigate>{{ __('Mark crew work finished') }}</flux:button>
                            @endisset
                        </div>
                    </li>
                @endforeach
            </ul>
        </section>
    @endif
    <h2 class="font-nav text-lg font-bold text-ink">{{ __('Open a work list') }}</h2>
    <div class="flex flex-wrap gap-2 *:h-auto! *:min-h-10 *:max-w-full *:py-2 *:text-center *:whitespace-normal!">
        @if ($queueUrl !== null)
            <flux:button :href="$queueUrl" wire:navigate>{{ __('Work the call queue') }}</flux:button>
        @endif
        @can(\App\Enums\Permission::SalesAccess)
            <flux:button :href="route('sales.workspace')" wire:navigate>{{ __('Open today’s sales visits') }}</flux:button>
        @endcan
        @can(\App\Enums\Permission::ProductionAccess)
            <flux:button :href="route('production.workspace', ['location' => $context?->location?->id])" wire:navigate>{{ __('Open production jobs') }}</flux:button>
        @endcan
        @can(\App\Enums\Permission::FinanceAccess)
            <flux:button :href="route('finance.receivables', ['location' => $context?->location?->id])" wire:navigate>{{ __('Review customer receivables') }}</flux:button>
            <flux:button :href="route('finance.job-costing', ['location' => $context?->location?->id])" wire:navigate>{{ __('Review job costs and close jobs') }}</flux:button>
        @endcan
        @can(\App\Enums\Permission::ManageLeads)
            @can(\App\Enums\Permission::ViewAccounts)
                <flux:button :href="route('customers', ['intake' => 1])" wire:navigate>{{ __('Find a customer or start an inquiry') }}</flux:button>
            @endcan
        @endcan
    </div>
    @if ($blockers->isNotEmpty())
        <x-confirmation-modal name="resolve-crew-blocker" :title="__('Mark this blocker resolved?')"
            :description="__('It will leave your Home list. The original update stays in the job history.')"
            action="confirmResolve" :confirm-label="__('Mark resolved')" confirm-variant="primary">
            @if (($selected = $blockers->firstWhere('id', $resolvingId)) !== null)
                <div class="flex flex-col gap-1 text-sm">
                    <p class="font-semibold text-ink">{{ $selected->workPackage->project->customerAndJobNumber() }} · {{ $selected->workPackage->name }}</p>
                    <p class="whitespace-pre-line break-words">{{ $selected->blocker }}</p>
                </div>
            @endif
        </x-confirmation-modal>
    @endif
</section>
