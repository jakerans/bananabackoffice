@props(['lead', 'job', 'visit', 'queue' => []])

@php
    $location = $job?->location ?? $lead?->location;
    $salesperson = $job?->salesperson_name ?? $visit?->salesperson_name ?? ($lead?->isWithSales() ? $lead->assignee?->name : null) ?? __('Sales');
    $manager = $job?->production_manager_name ?? __('The assigned Production Manager');
    $pendingApproval = $job?->awaiting_deposit && \App\Support\Projects\Payments::for($job)->depositPaymentsAwaitingApproval()->isNotEmpty();
@endphp

<section class="rounded-xl border border-zinc-200 bg-card p-4 sm:p-5" data-test="handoff-ownership">
    <flux:heading level="2">{{ $job === null ? __('If the homeowner buys') : __('Who owns the handoff') }}</flux:heading>
    <dl class="mt-3 divide-y divide-zinc-200">
        <div class="py-2">
            <dt class="font-semibold text-ink">{{ __('Visit report and sales handoff') }} · {{ $salesperson }}</dt>
            <dd class="text-sm text-zinc-700">
                @if ($job === null)
                    {{ __('After the visit, :name records the outcome. A sale opens the handoff for the agreed scope and promises.', ['name' => $salesperson]) }}
                @else
                    @if ($visit !== null)
                        @if ($visit->rest_of_report_due)
                            {{ __(':name still needs to finish the visit report.', ['name' => $visit->salesperson_name]) }}
                            @can('closeOutAppointment', [$lead, $visit])
                                <flux:link :href="route('leads.report', [$lead, $visit])" wire:navigate>{{ __('Open visit report') }}</flux:link>
                            @endcan
                        @else
                            {{ __('Visit report saved.') }}
                        @endif
                    @endif
                    @if ($job->handoff !== null)
                        {{ __('Handoff completed by :name.', ['name' => $job->handoff->completed_by_name ?? $salesperson]) }}
                    @elseif ($job->production_state !== \App\Enums\ProjectProductionState::NewFromSales)
                        {{ __('No sales handoff is on file for this job.') }}
                    @else
                        {{ __(':name prepares the agreed scope and promises for Production.', ['name' => $salesperson]) }}
                    @endif
                @endif
            </dd>
        </div>
        <div class="py-2">
            <dt class="font-semibold text-ink">{{ __('Deposit') }} · {{ __('Finance') }}</dt>
            <dd class="text-sm text-zinc-700">
                @if ($job === null)
                    {{ __('Finance checks any required deposit while Sales prepares the handoff.') }}
                @elseif ($job->awaiting_deposit)
                    {{ $pendingApproval ? __('Payment recorded. Finance must verify it against the bank before it counts toward the deposit.') : __('Waiting for the required deposit to be collected or waived.') }}
                    @if (! $job->hasHandoff() && $job->production_state === \App\Enums\ProjectProductionState::NewFromSales)
                        {{ __('Sales can complete the handoff in the meantime.') }}
                    @endif
                    @can('recordPayments', $job)
                        <flux:link :href="route('projects.show', ['project' => $job, ...$queue]).'#project-step-payments'" wire:navigate>{{ __('View payments') }}</flux:link>
                    @endcan
                @elseif ($job->deposit_paid_at !== null)
                    {{ __('Deposit paid.') }}
                @else
                    {{ __('No deposit hold on this job.') }}
                @endif
            </dd>
        </div>
        <div class="py-2">
            <dt class="font-semibold text-ink">{{ __('Assign the job') }} · {{ $location === null ? __('Local Production') : __('Production at :location', ['location' => $location->name]) }}</dt>
            <dd class="text-sm text-zinc-700">
                @if ($job?->production_manager_id !== null)
                    {{ __(':name is the Production Manager for this job.', ['name' => $manager]) }}
                @elseif ($job !== null && ! $job->awaiting_deposit && $job->hasHandoff())
                    {{ __('Unassigned. A local Production Manager can claim this job now, or a location manager can assign one.') }}
                    @if (auth()->user()->cannot('take', $job) && auth()->user()->can('assignProductionManager', $job))
                        <flux:link :href="route('customers.journey', ['account' => $job->account_id, 'project' => $job->id, 'stage' => 'production', ...$queue]).'#project-step-owner'" wire:navigate>{{ __('Open Production assignment') }}</flux:link>
                    @endif
                @else
                    {{ __('After handoff and deposit clearance, a local Production Manager can claim the job or a location manager can assign one.') }}
                @endif
            </dd>
        </div>
        <div class="pt-2">
            <dt class="font-semibold text-ink">{{ __('Welcome call') }} · {{ $manager }}</dt>
            <dd class="text-sm text-zinc-700">
                @if ($job?->welcome_call_on !== null)
                    {{ __('Recorded for :day.', ['day' => $job->welcome_call_on->format('M j, Y')]) }}
                @else
                    {{ __('The Production Manager calls the homeowner to review the promised work and discuss timing.') }}
                @endif
            </dd>
        </div>
    </dl>
</section>
