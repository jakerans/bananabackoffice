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
    [$visits, $tasks] = collect($work?->tasks())->partition(fn (array $task) => isset($task['visit']));
    $hasStates = $tasks->contains(fn (array $task) => isset($task['state']));
    $crewStarts = $work?->crewStarts(today: false) ?? [];
    $crewsToday = $work?->crewStarts(today: true) ?? [];
    $crewUpdates = $work?->updatedCrewsToday() ?? [];
    $blockers = $work?->assignedCrewUpdates()->openBlockers()->with('workPackage.currentAward')->orderBy('work_day')->orderBy('id')->get() ?? collect();
    $blockerFinishLinks = $blockers->toBase()->unique('work_package_id')->mapWithKeys(fn ($entry) => [$entry->id => $work->crewFinishUrl($entry->workPackage)])
        ->filter()->diff($tasks->pluck('finishUrl'));
@endphp

<section aria-label="{{ __('Daily tasks and work lists') }}" class="flex flex-col gap-5">
    @canany([\App\Enums\Permission::SalesAccess, \App\Enums\Permission::ProductionAccess])
        <div class="grid gap-4 md:grid-cols-2">
            <x-attention.briefing />
            <x-attention.schedule :visits="$visits" :crews="$crewsToday" :location="$context?->location" />
        </div>
    @else
        <x-attention.briefing />
    @endcanany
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
    <section aria-labelledby="work-heading" class="rounded-xl border border-zinc-200 bg-card shadow-sm">
        <header class="flex min-h-14 items-center justify-between gap-3 px-4 sm:px-5">
            <h2 id="work-heading" class="font-nav text-base font-semibold tracking-tight text-ink">{{ __('My work today') }}</h2>
            @if ($tasks->isNotEmpty())
                <span class="text-xs text-zinc-600">{{ trans_choice('{1} 1 task|[2,*] :count tasks', $tasks->count()) }}</span>
            @endif
        </header>
        @if ($tasks->isNotEmpty())
            <table class="block w-full text-left text-sm text-ink md:table md:table-fixed">
                <caption class="sr-only">{{ __('Next customer tasks') }}</caption>
                <thead class="hidden border-y border-zinc-200 bg-ink/[0.035] text-xs text-zinc-600 md:table-header-group">
                    <tr>
                        <th scope="col" class="px-5 py-2.5 font-medium">{{ __('Customer / Job') }}</th>
                        <th scope="col" class="px-3 py-2.5 font-medium">{{ $hasStates ? __('Crew / Details') : __('Details') }}</th>
                        @if ($hasStates)
                            <th scope="col" class="w-1/5 px-3 py-2.5 font-medium">{{ __('Status') }}</th>
                        @endif
                        <th scope="col" class="px-5 py-2.5 text-right font-medium">{{ __('Next action') }}</th>
                    </tr>
                </thead>
                <tbody class="block divide-y divide-zinc-200 md:table-row-group">
                    @foreach ($tasks as $task)
                        <tr class="flex flex-col items-start gap-1 px-4 py-3 wrap-anywhere first:max-md:border-t first:max-md:border-zinc-200 md:table-row">
                            <th scope="row" class="text-left font-semibold md:px-5 md:py-3">
                                @if ($task['customerUrl'] !== null)
                                    <a href="{{ $task['customerUrl'] }}" wire:navigate class="hover:text-wall-teal hover:underline">{{ $task['customer'] }}</a>
                                @else
                                    {{ $task['customer'] }}
                                @endif
                                @isset($task['status'])
                                    <span class="mt-0.5 block text-xs font-normal text-zinc-600">{{ $task['detail'] }}</span>
                                @endisset
                            </th>
                            <td class="text-zinc-700 md:px-3 md:py-3">
                                @foreach ($task['crews'] ?? [] as $crew)
                                    <p class="font-medium text-ink">{{ $crew['name'] }}</p>
                                    @if ($crew['dates'])
                                        <p class="text-xs">{{ $crew['dates'] }}</p>
                                    @endif
                                @endforeach
                                <p @class(['mt-1 text-xs' => isset($task['crews'])])>{{ $task['status'] ?? $task['detail'] }}</p>
                            </td>
                            @if ($hasStates)
                                <td class="md:px-3 md:py-3">
                                    @isset($task['state'])
                                        <span @class([
                                            'inline-flex items-center gap-1.5 rounded-full px-2.5 py-1 text-xs font-medium',
                                            match ($task['state']) {
                                                \App\Enums\ProjectProductionState::Scheduled => 'bg-blue-100 text-blue-800',
                                                \App\Enums\ProjectProductionState::InProgress => 'bg-green-100 text-green-800',
                                                \App\Enums\ProjectProductionState::PreProduction => 'bg-amber-100 text-amber-900',
                                                default => 'bg-zinc-100 text-zinc-700',
                                            },
                                        ])>
                                            <span class="size-1.5 shrink-0 rounded-full bg-current"></span>{{ __($task['state']->label()) }}
                                        </span>
                                    @endisset
                                </td>
                            @endif
                            <td class="pt-1 md:px-5 md:py-3 md:text-right">
                                <x-attention.task-actions :task="$task" class="md:items-end" />
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        @else
            <p class="border-t border-zinc-200 px-4 py-4 text-sm text-zinc-600 sm:px-5">{{ __('Open a work list below to see what’s next.') }}</p>
        @endif
    </section>
    @can(\App\Enums\Permission::ProductionAccess)
        @if ($work?->awaitingCosts()->exists())
            <flux:link :href="route('production.awaiting-costs')" wire:navigate>{{ __('View all jobs awaiting costs') }}</flux:link>
        @endif
    @endcan
    @if ($crewStarts !== [])
        <section aria-label="{{ __('Upcoming crew starts') }}" class="rounded-xl border border-zinc-200 bg-card p-5 shadow-sm">
            <h2 class="font-nav text-lg font-bold text-ink">{{ __('Upcoming crew starts') }}</h2>
            <ul class="divide-y divide-zinc-200">
                @foreach ($crewStarts as $start)
                    <li class="flex flex-wrap items-center justify-between gap-2 py-2">
                        <div>
                            <span class="font-semibold text-ink">{{ $start['customer'] }}</span>
                            <flux:text size="sm">{{ $start['package'] }} · {{ $start['location'] }} @if ($start['crew']) · {{ $start['crew'] }} @endif</flux:text>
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
        <section aria-label="{{ __('Crew updates logged today') }}" class="rounded-xl border border-zinc-200 bg-card p-5 shadow-sm">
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
    <h2 class="font-nav text-lg font-bold text-ink">{{ $tasks->isEmpty() && $visits->isEmpty() && $blockers->isEmpty() ? __('Where to start') : __('Open a work list') }}</h2>
    <div class="grid gap-3 sm:grid-cols-2">
        @can(\App\Enums\Permission::ManageLeads)
            @can(\App\Enums\Permission::ViewAccounts)
                <x-attention.work-list-link :href="route('customers', ['intake' => 1])" icon="magnifying-glass" :label="__('Find a customer or start an inquiry')">
                    {{ __('Search by phone or name first to avoid creating a duplicate.') }}
                </x-attention.work-list-link>
            @endcan
        @endcan
        @if ($queueUrl !== null)
            <x-attention.work-list-link :href="$queueUrl" icon="phone" :label="__('Work the call queue')">
                {{ __('Call the next lead, record the outcome and book a visit.') }}
            </x-attention.work-list-link>
        @endif
        @can(\App\Enums\Permission::SalesAccess)
            <x-attention.work-list-link :href="route('sales.workspace')" icon="clipboard-document-check" :label="__('Open today’s sales visits')">
                {{ __('Prepare for upcoming visits, build estimates and finish visit reports.') }}
            </x-attention.work-list-link>
        @endcan
        @can(\App\Enums\Permission::ProductionAccess)
            <x-attention.work-list-link :href="route('production.workspace', ['location' => $context?->location?->id])" icon="clipboard-document-list" :label="__('Open production jobs')">
                {{ __('Review handoffs, take ready jobs and plan the work.') }}
            </x-attention.work-list-link>
        @endcan
        @can(\App\Enums\Permission::FinanceAccess)
            <x-attention.work-list-link :href="route('finance.receivables', ['location' => $context?->location?->id])" icon="banknotes" :label="__('Review customer receivables')">
                {{ __('Verify payments, resolve discrepancies and follow up on balances.') }}
            </x-attention.work-list-link>
            <x-attention.work-list-link :href="route('finance.job-costing', ['location' => $context?->location?->id])" icon="calculator" :label="__('Review job costs and close jobs')">
                {{ __('Check submitted costs and approve the final margin.') }}
            </x-attention.work-list-link>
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
