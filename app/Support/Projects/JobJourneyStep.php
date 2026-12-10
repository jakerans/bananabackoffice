<?php

namespace App\Support\Projects;

use App\Enums\ProjectProductionState;
use App\Enums\Role;
use App\Models\Project;
use App\Models\ProjectCompletionStep;
use App\Models\ProjectPayment;
use App\Models\PunchItem;
use App\Models\User;
use App\Models\WarrantyCase;
use App\Models\WorkPackage;
use App\Support\Queue\CallingHours;
use Illuminate\Support\Facades\Gate;

/**
 * @phpstan-type Step array{stage:string, action:string, owner:string, detail:string, url:?string}
 */
final readonly class JobJourneyStep
{
    private function __construct(private Project $job, private User $viewer) {}

    /** @param array<string, string|int|null> $context */
    public static function reviewHandoffUrl(Project $project, array $context = []): string
    {
        if ($project->awaiting_deposit) {
            return route('projects.handoff-review', ['project' => $project, ...$context]);
        }

        return route('customers.journey', ['account' => $project->account_id, 'project' => $project->id, 'stage' => 'handoff', ...$context]).'#production-handoff-review';
    }

    /** @return Step */
    public static function for(Project $project, User $viewer): array
    {
        Gate::forUser($viewer)->authorize('viewOnJourney', [$project, $project->account_id]);

        return (new self($project, $viewer))->next();
    }

    /** @return Step */
    private function next(): array
    {
        $job = $this->job;
        $pm = $job->production_manager_name ?? __('Production Manager');

        if ($job->isCancelled()) {
            return $this->step('handoff', __('Sale cancelled'), __('Sales'), __('This job is kept for reference.'), null);
        }

        if ($job->production_state === ProjectProductionState::SignedOff) {
            return $this->afterSignoff();
        }

        if ($job->production_state === ProjectProductionState::WorkComplete && $job->production_manager_id !== null) {
            return $this->completion($pm);
        }

        $new = $job->production_state === ProjectProductionState::NewFromSales;
        if ($new && ! $job->hasHandoff() && (! $job->awaiting_deposit || $this->viewer->can('completeHandoff', $job) || ! $this->viewer->can('recordPayments', $job))) {
            return $this->step('handoff', __('Complete the sales handoff'), $job->salesperson_name ?? __('Sales'), $job->awaiting_deposit ? __('Sales can hand over what was promised while the deposit is outstanding.') : __('Confirm the scope and promises Production will receive.'), $this->journey('handoff', 'journey-handoff', 'completeHandoff'));
        }

        if ($new && $job->awaiting_deposit) {
            $canRecord = $this->viewer->can('recordPayments', $job);
            $payments = Payments::for($job);
            $pending = $payments->depositPaymentsAwaitingApproval();
            if ($pending->isNotEmpty()) {
                $approval = null;
                if ($this->viewer->can('approvePayments', $job)) {
                    $isOwner = $this->viewer->holdsRole(Role::Owner);
                    $approval = $pending->first(fn (ProjectPayment $payment): bool => $isOwner || $payment->recorded_by !== $this->viewer->id);
                }

                return $this->step('handoff', $approval !== null ? __('Review the deposit payment') : __('Waiting for deposit approval'), __('Finance at :location', ['location' => $job->location->name]), $approval !== null ? __('Verify the payment against the bank before approving it.') : __('A finance approver or the Owner must verify the payment against the bank.'), $approval !== null ? route('projects.show', $job).'#payment-'.$approval->id : null);
            }

            return $this->step('handoff', $canRecord ? __('Review the deposit') : __('Waiting for the deposit'), __('Finance at :location', ['location' => $job->location->name]), __('Production can take this job when its deposit is collected or waived.'), $canRecord ? route('projects.show', $job).'#project-step-payments' : null);
        }

        if ($job->production_manager_id === null) {
            $canTake = $this->viewer->can('take', $job);

            return $this->step('production', $canTake ? __('Review handoff') : __('Assign a Production Manager'), __('Production at :location', ['location' => $job->location->name]), __('The handoff is ready. A Production Manager can take the job, or a location manager can assign it.'), $canTake ? self::reviewHandoffUrl($job) : $this->journey('production', 'project-step-owner', 'assignProductionManager'));
        }

        $preparing = $new || $job->production_state === ProjectProductionState::PreProduction;
        if ($preparing && $job->welcome_call_on === null) {
            $due = RoughTimeframe::welcomeCallDueAt($job)?->timezone(CallingHours::timezoneFor($job->location));
            $detail = $due === null ? __('Introduce yourself and review the promises made at the sale.') : __('Welcome call due :when.', ['when' => $due->format('M j, g:i A T')]);

            return $this->step('production', __('Prepare welcome call'), $pm, $detail, $this->journey('production', 'project-step-welcome', 'managePreProduction'));
        }

        if ($preparing && RoughTimeframe::of($job) === null) {
            return $this->step('production', __('Set the rough timeframe'), $pm, __('Record the earliest and latest expected start before booking dates.'), $this->journey('production', 'project-step-timeframe', 'managePreProduction'));
        }

        $packages = $job->workPackages()->with(['currentAward', 'windows'])->get();
        $package = $packages->first(fn (WorkPackage $item): bool => $item->hasStarted() && ! $item->hasFinished())
            ?? $packages->first(fn (WorkPackage $item): bool => ! $item->hasFinished());

        if ($package === null) {
            return $this->step('production', __('Review the work package'), $pm, __('Set out the work and working days for the crew.'), $this->journey('production', 'project-step-work', 'managePreProduction'));
        }

        $anchor = 'work-package-'.$package->id;
        $today = RoughTimeframe::today($job->location);
        [$action, $ability] = match (true) {
            $package->hasStarted() => [__('Record work progress'), 'managePreProduction'],
            ! $package->isScheduled() && $package->windows->where('first_day', '>=', $today)->isEmpty() => [__('Record dates offered to the homeowner'), 'managePreProduction'],
            $package->currentAward === null => [__('Arrange the crew'), 'managePayouts'],
            ! $package->isScheduled() => [__('Record the homeowner’s confirmed dates'), 'managePreProduction'],
            default => [__('Record the start of work'), 'managePreProduction'],
        };

        return $this->step('production', $action, $pm, __('Work package: :name.', ['name' => $package->name]), $this->journey('production', $anchor, $ability));
    }

    /** @return Step */
    private function completion(string $pm): array
    {
        $steps = ProjectCompletionStep::query()->where('project_id', $this->job->id)->pluck('kind');
        [$action, $anchor] = match (true) {
            ! $steps->contains(ProjectCompletionStep::KIND_INSPECTION) => [__('Record the internal inspection'), 'completion-inspection'],
            ! $steps->contains(ProjectCompletionStep::KIND_WALKTHROUGH) => [__('Walk through the job with the homeowner'), 'completion-walkthrough'],
            PunchItem::query()->where('project_id', $this->job->id)->whereNull('done_on')->exists() => [__('Finish the open punch list'), 'completion-walkthrough'],
            default => [__('Record customer signoff'), 'completion-signoff'],
        };

        return $this->step('completion', $action, $pm, __('The crew has finished its work. Record the homeowner’s acceptance after the walkthrough and punch list.'), $this->journey('completion', $anchor, 'managePreProduction'));
    }

    /** @return Step */
    private function afterSignoff(): array
    {
        $job = $this->job;
        $payments = Payments::for($job);
        $paymentUrl = $this->viewer->can('recordPayments', $job) ? route('projects.show', $job).'#project-step-payments' : null;

        if ($payments->final() === null) {
            return $this->step('completion', __('Review final billing'), __('Finance at :location', ['location' => $job->location->name]), __('The job is signed off. Check the final invoice and any outstanding change orders.'), $paymentUrl);
        }

        if ($payments->hasOpenBalance()) {
            $due = $payments->balanceDueOn();

            $action = $payments->isToChaseToday() || $payments->inCollections() ? __('Follow up on the final balance') : __('Check final payment status');

            return $this->step('completion', $action, $payments->chasedBy(), $due === null ? __('The final invoice has a balance.') : __('Final balance due :day.', ['day' => $due->format('M j, Y')]), $paymentUrl);
        }

        $case = $job->warrantyCases()->whereIn('state', [WarrantyCase::OPEN, WarrantyCase::SCHEDULED])->oldest('id')->first();
        if ($case !== null) {
            return $this->step('completion', __('Review the open warranty case'), $case->owner_name ?? __('Location manager'), __('Track the reported concern separately from the completed job.'), route('projects.warranty-case', [$job, $case]));
        }

        return $this->step('completion', __('Job signed off and paid'), $job->production_manager_name ?? __('Production'), __('If the homeowner calls about the finished work, record a warranty concern on this job.'), null);
    }

    private function journey(string $stage, string $anchor, string $ability): ?string
    {
        return $this->viewer->can($ability, $this->job)
            ? route('customers.journey', ['account' => $this->job->account_id, 'project' => $this->job->id, 'stage' => $stage]).'#'.$anchor
            : null;
    }

    /** @return Step */
    private function step(string $stage, string $action, string $owner, string $detail, ?string $url): array
    {
        return compact('stage', 'action', 'owner', 'detail', 'url');
    }
}
