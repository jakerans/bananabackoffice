@php
    $mayRecord = auth()->user()->can('managePreProduction', $project);
    $updatedToday = $package->latestDailyUpdate?->work_day->isSameDay($today);
    $current = $today->between($package->scheduled_first_day, $package->scheduled_last_day);
    $job = $jobLink($package);
@endphp
<div class="mt-2 grid gap-4 md:grid-cols-2" data-test="field-stop">
    <div class="production-note space-y-2">
        <div class="flex flex-wrap items-center justify-between gap-2">
            <strong>{{ $project->property->address }}</strong>
            <a href="https://www.google.com/maps/dir/?api=1&amp;destination={{ rawurlencode($project->property->address) }}" target="_blank" rel="noopener noreferrer"
                class="inline-flex min-h-10 items-center gap-1 font-semibold text-wall-teal hover:underline">
                <flux:icon.map-pin variant="micro" /> {{ __('Directions in Google Maps') }}
            </a>
        </div>
        @if ($crew && $package->scheduled_first_day->isSameDay($first))
            <p>{{ __('First-day arrival') }} · {{ $package->arrivalWindowForCrew() ?? __('Time not confirmed') }}</p>
        @endif
        @if ($crew && $package->arrival_contact_phone)
            <a class="inline-flex min-h-10 items-center gap-2 font-semibold text-wall-teal" href="tel:{{ preg_replace('/[^0-9+]/', '', $package->arrival_contact_phone) }}">
                <flux:icon.phone variant="micro" /> {{ $package->arrival_contact_name ?? __('Arrival contact') }} · {{ $package->arrival_contact_phone }}
            </a>
        @endif
        <details>
            <summary class="cursor-pointer py-2 font-medium text-wall-teal">{{ __('Scope and access') }}</summary>
            <p class="whitespace-pre-line">{{ $package->scope }}</p>
            @if (filled($project->handoff?->access))
                <p class="mt-2 whitespace-pre-line"><strong>{{ __('Access') }}</strong> · {{ $project->handoff->access }}</p>
            @endif
        </details>
    </div>
    <div class="space-y-3 max-md:row-start-1">
        @if ($package->open_blockers_count)
            <a class="block rounded-lg bg-amber-100 p-3 font-semibold text-amber-900" href="{{ $job.'#work-progress-'.$package->id }}" wire:navigate>
                {{ trans_choice(':count open blocker|:count open blockers', $package->open_blockers_count) }} · {{ __('Review field log') }}
            </a>
        @endif
        @if ($package->latestDailyUpdate)
            <p>{{ __('Last update') }} · {{ $package->latestDailyUpdate->work_day->format('M j, Y') }} · {{ $package->latestDailyUpdate->recorded_by_name }}</p>
        @endif
        <div class="flex flex-wrap gap-2">
            @if ($crew && $mayRecord && $current && ! $package->hasFinished())
                @if ($package->hasStarted() && ! $updatedToday)
                    <flux:button variant="primary" :href="$jobLink($package, ['daily_update' => $package->id]).'#work-progress-'.$package->id" wire:navigate>{{ __('Log daily update') }}</flux:button>
                @elseif (! $package->hasStarted())
                    <flux:button variant="primary" :href="$job.'#crew-start-'.$package->id" wire:navigate>{{ __('Confirm crew started') }}</flux:button>
                @endif
            @elseif (! $crew && $package->payout_cents !== null && auth()->user()->can('managePayouts', $project) && $canMove($package))
                <flux:button variant="primary" :href="$jobLink($package, ['assign_crew' => $package->id]).'#work-package-'.$package->id" wire:navigate>{{ __('Assign crew') }}</flux:button>
            @endif
            @if ($crew && auth()->user()->can('viewPayouts', $project))
                <flux:button :href="route('projects.work-order', ['project' => $project, 'workPackage' => $package, 'via' => 'journey', ...$queue])" wire:navigate>{{ __('Work order') }}</flux:button>
            @endif
            <flux:button :href="$job.'#work-progress-'.$package->id" wire:navigate>{{ __('Field log') }}</flux:button>
            <flux:button :href="$job.'#work-photos-'.$package->id" wire:navigate>{{ __('Job photos') }}</flux:button>
            @if ($canMove($package))
                <flux:button :href="$jobLink($package, ['reschedule_package' => $package->id]).'#work-schedule-'.$package->id" wire:navigate>{{ __('Reschedule') }}</flux:button>
            @endif
        </div>
        <div class="flex flex-wrap gap-x-4 text-sm font-medium text-wall-teal">
            @if ($mayRecord && $crew && $package->hasStarted() && ! $package->hasFinished())
                <a class="inline-flex min-h-10 items-center hover:underline" href="{{ $jobLink($package, ['finish_package' => $package->id]).'#work-progress-'.$package->id }}" wire:navigate>{{ __('Mark crew work finished') }}</a>
            @endif
            @if (in_array($project->production_state, [\App\Enums\ProjectProductionState::WorkComplete, \App\Enums\ProjectProductionState::SignedOff], true))
                <a class="inline-flex min-h-10 items-center hover:underline" href="{{ $jobLink($package, ['stage' => 'completion']) }}" wire:navigate>{{ __('Walkthrough & signoff') }}</a>
            @endif
            <a class="inline-flex min-h-10 items-center hover:underline" href="{{ $jobLink($package, ['panel' => 'changes']) }}" wire:navigate>{{ __('Change orders') }}</a>
        </div>
    </div>
</div>
