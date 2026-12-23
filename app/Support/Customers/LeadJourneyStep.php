<?php

namespace App\Support\Customers;

use App\Actions\Estimates\EmailEstimate;
use App\Actions\Leads\QualifyLead;
use App\Enums\LeadStatus;
use App\Enums\ProposalResult;
use App\Models\Appointment;
use App\Models\Estimate;
use App\Models\Lead;
use App\Models\User;
use App\Support\Sales\VisitContext;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Gate;

/**
 * Read the existing inquiry, visit and sale records each time the customer opens.
 *
 * @phpstan-type Step array{stage: string, action: string, owner: string, detail: string, url: ?string}
 */
final class LeadJourneyStep
{
    /** @return Step */
    public static function for(Lead $lead, User $viewer): array
    {
        Gate::forUser($viewer)->authorize('view', $lead);
        $owner = $lead->assignee->name ?? ($lead->status->isWithSales() ? __('Sales manager') : __('Contact Center'));

        return self::intake($lead, $viewer, $owner) ?? self::visit($lead, $viewer, $owner);
    }

    /** @return Step|null Guidance for the specific booked visit selected by the viewer. */
    public static function forVisit(Lead $lead, Appointment $visit, User $viewer): ?array
    {
        Gate::forUser($viewer)->authorize('view', $lead);
        if (! $visit->stands() || $visit->lead_id !== $lead->id || $visit->account_id !== $lead->account_id || $visit->location_id !== $lead->location_id) {
            return null;
        }

        return $visit->is($lead->standingAppointment()) ? self::for($lead, $viewer) : null;
    }

    /** @return Step */
    public static function reportForVisit(Lead $lead, Appointment $visit, User $viewer): array
    {
        return self::step('appointment', __('Finish the visit report'), $visit->salesperson_name ?: ($visit->salesperson->name ?? __('Sales manager')),
            $visit->rest_of_report_due ? __('The option is signed. Record any other estimates and finish the visit notes.') : __('Record the outcome of this visit.'),
            $viewer->can('closeOutAppointment', [$lead, $visit]) ? route('leads.report', [$lead, $visit]) : null);
    }

    /** @return Step|null */
    private static function intake(Lead $lead, User $viewer, string $owner): ?array
    {
        $intake = route('leads.show', ['lead' => $lead, 'from' => 'appointment']);

        if ($lead->status === LeadStatus::Lost || $lead->status === LeadStatus::Disqualified) {
            return self::step($lead->status === LeadStatus::Lost ? 'estimate' : 'lead', __('Inquiry closed'), __('No open assignment'), __('The recorded outcome is :outcome.', ['outcome' => $lead->status->label()]));
        }
        if ($lead->status === LeadStatus::Sold) {
            return self::step('handoff', __('Review the sold job'), __('Sales'), __('Choose the related job to see its handoff and the person responsible.'));
        }
        if ($lead->location_id === null) {
            return self::step('lead', __('Route the inquiry to a location'), __('Contact Center'), __('Choose the location that serves the property.'), $viewer->can('routeAnywhere', $lead) ? $intake.'#booking-location' : null);
        }
        if ($lead->status === LeadStatus::Nurture) {
            $when = $lead->follow_up_on?->format('M j, Y');

            return self::step('lead', __('Follow up with the customer'), $owner, $when === null ? __('Review the deferred inquiry.') : __('Callback scheduled for :date.', ['date' => $when]), $viewer->can('changeStatus', $lead) ? $intake.'#booking-qualification' : null);
        }
        if ($lead->status === LeadStatus::New) {
            $canStart = $viewer->can('startWorking', $lead);
            $detail = $canStart ? __('Contact the customer and confirm what work they need.')
                : ($lead->isAssigned() ? __('The assigned person will contact the customer.') : __('A manager or the Contact Center assigns this inquiry.'));

            return self::step('lead', __('Start working this inquiry'), $owner, $detail, $canStart ? $intake.'#booking-qualification' : null);
        }
        if ($lead->status === LeadStatus::Working) {
            $gaps = array_map(fn (string $gap): string => __(QualifyLead::REQUIREMENTS[$gap]), $lead->qualificationGaps());

            return self::step('lead', __('Finish qualification'), $owner, $gaps === [] ? __('The required details are ready for review.') : __('Still needed: :items.', ['items' => implode(', ', $gaps)]), $viewer->can('changeStatus', $lead) ? $intake.'#booking-qualification' : null);
        }

        return null;
    }

    /** @return Step */
    private static function visit(Lead $lead, User $viewer, string $owner): array
    {
        $visit = $lead->standingAppointment();
        $journey = fn (string $stage, string $anchor): string => ($lead->account_id === null
            ? route('leads.show', $lead)
            : route('customers.journey', array_filter(['account' => $lead->account_id, 'lead' => $lead->id, 'stage' => $stage, 'appointment' => $visit?->id]))).'#'.$anchor;
        if ($visit !== null && ($visit->salesperson_id === null || $visit->salesperson_id !== $lead->assigned_user_id)) {
            return self::step('appointment', __('Assign the visit to a salesperson'), __('Location manager'), __('The booked visit needs a current salesperson.'), $viewer->can('manageAppointment', $lead) ? $journey('appointment', 'lead-appointment') : null);
        }
        if ($visit !== null && $visit->followsAnother() && $visit->starts_at->lte(now()) && $lead->status === LeadStatus::AppointmentBooked) {
            $sameDay = $visit->starts_at->copy()->timezone($visit->timezone)->isSameDay(now()->timezone($visit->timezone));
            if (! $sameDay || $visit->ends_at->lte(now())) {
                $presentation = $sameDay ? self::presentation($lead, $visit, $viewer, VisitContext::estimatesForVisit($lead, $visit)) : null;
                if ($presentation !== null && $presentation['url'] !== null) {
                    return [...$presentation, 'action' => __('Resume visit')];
                }

                return [...self::reportForVisit($lead, $visit, $viewer), 'action' => __('Finish visit report')];
            }
        }
        if ($visit !== null && $visit->ends_at->lte(now())) {
            return self::step('appointment', __('Finish the visit report'), $visit->salesperson_name, __('The booked visit has ended. Record what happened and agree the next contact.'), $viewer->can('closeOutAppointment', [$lead, $visit]) ? route('leads.report', [$lead, $visit]) : null);
        }
        if ($lead->status === LeadStatus::AppointmentCancelled || $lead->wasReleasedFromSales() || $lead->isInRehash()) {
            return self::step('appointment', __('Arrange a return visit'), $owner, __('Contact the homeowner and agree a new appointment.'), $viewer->can('bookAppointment', $lead) ? $journey('appointment', 'lead-appointment') : null);
        }

        if ($visit === null && $lead->status === LeadStatus::Qualified) {
            $ready = $lead->bookingGaps() === [];

            return self::step('appointment', $ready ? __('Book the appointment') : __('Complete the booking details'), $owner,
                $ready ? __('Confirm the address, time and salesperson. Booking hands this lead to Sales.') : __('Link the customer and service address before booking.'),
                $viewer->can('bookAppointment', $lead) ? $journey('appointment', 'lead-appointment') : null);
        }

        $canManage = $viewer->can('manageProposals', $lead);
        $salesOwner = $visit->salesperson_name ?? $lead->assignee->name ?? __('Sales manager');
        if ($visit === null && $lead->status === LeadStatus::AppointmentRun) {
            $pending = $lead->proposals()->counted()->where('result', ProposalResult::Pending)
                ->reorder()->orderByRaw('case when follow_up_on is null then 1 else 0 end')->orderBy('follow_up_on')->orderBy('id')->first();
            if ($pending !== null) {
                $date = $pending->follow_up_on?->format('M j, Y');
                $detail = $date === null ? __('Agree the next contact for :estimate.', ['estimate' => $pending->name]) : __('Callback for :estimate on :date.', ['estimate' => $pending->name, 'date' => $date]);

                return self::step('estimate', __('Follow up on the estimate'), $salesOwner, $detail, $canManage ? $journey('estimate', 'estimate-follow-up-'.$pending->id) : null);
            }
        }
        $estimates = $visit === null ? $lead->estimates()->doesntHave('proposal')->with('options')->get() : VisitContext::estimatesForVisit($lead, $visit);
        if ($visit !== null && ($presentation = self::presentation($lead, $visit, $viewer, $estimates)) !== null) {
            return $presentation;
        }
        if ($estimates->count() === 1) {
            $estimate = $estimates->firstOrFail();
            if ($estimate->options->max('total_cents') > 0) {
                return self::pricedEstimate($lead, $estimate, $visit, $salesOwner, $canManage);
            }

            $url = route('leads.estimate', ['lead' => $lead, 'estimate' => $estimate, 'appointment' => $visit?->id]);

            return self::step('estimate', __('Build the estimate'), $salesOwner, __('Add the first room or item of work and its price.'), $canManage ? $url : null);
        }
        if ($estimates->isNotEmpty()) {
            return self::step('estimate', __('Choose the estimate for this visit'), $salesOwner, __('There are multiple drafts for this inquiry.'), $canManage ? $journey('estimate', 'estimates') : null);
        }

        if ($visit !== null) {
            $when = $visit->starts_at->copy()->timezone($visit->timezone)->format('M j, g:i A T');
            if ($lead->discovery !== null && $lead->discovery->answered() !== []) {
                return self::step('estimate', $canManage ? __('Build the estimate') : __('Sales is preparing the estimate'), $salesOwner,
                    $canManage
                        ? __(':when · Use the discovery notes to choose the work, add rooms and price each item.', ['when' => $when])
                        : __(':when · The salesperson has the discovery notes and can prepare the estimate.', ['when' => $when]),
                    $canManage ? $journey('estimate', 'estimates') : null);
            }

            return self::step('appointment', $canManage ? __('Review the visit and discovery') : __('Visit assigned to Sales'), $salesOwner,
                $canManage
                    ? __(':when · Ask what matters most, then note the scope, budget and timing in Discovery.', ['when' => $when])
                    : __(':when · The visit is booked. The salesperson will confirm the scope, budget and timing.', ['when' => $when]),
                $canManage ? $journey('appointment', 'discovery') : null);
        }
        if ($lead->status === LeadStatus::AppointmentRun) {
            if (filled($lead->appointments()->wereRun()->reorder('starts_at', 'desc')->orderByDesc('id')->value('no_demo_reason'))) {
                return self::step('appointment', __('Arrange a return visit'), $salesOwner, __('The visit ended without presenting an estimate. Agree the next visit with the homeowner.'), $viewer->can('bookAppointment', $lead) ? $journey('appointment', 'lead-appointment') : null);
            }

            return self::step('estimate', __('Review the visit outcome'), $salesOwner, __('Review the recorded estimate results before starting another option or arranging a return visit.'), $canManage ? $journey('estimate', 'estimates') : null);
        }

        return self::step('appointment', __('Review the appointment'), __('Location manager'), __('Check the booking and confirm who will attend.'), $viewer->can('manageAppointment', $lead) ? $journey('appointment', 'lead-appointment') : null);
    }

    /**
     * @param  Collection<int, Estimate>  $visitEstimates  Estimates resolved for this appointment.
     * @param  array{from?: string, who?: string}  $estimateOrigin
     * @return Step|null
     */
    public static function presentation(Lead $lead, Appointment $visit, User $viewer, Collection $visitEstimates, array $estimateOrigin = []): ?array
    {
        $priced = $visitEstimates->filter(fn (Estimate $estimate): bool => $estimate->options->max('total_cents') > 0);
        if ($priced->isEmpty()) {
            return null;
        }

        $owner = $visit->salesperson_name ?? $lead->assignee->name ?? __('Sales manager');
        $canManage = $viewer->can('manageProposals', $lead);
        if ($priced->count() === 1) {
            return self::pricedEstimate($lead, $priced->firstOrFail(), $visit, $owner, $canManage, $estimateOrigin);
        }

        $url = route('customers.journey', ['account' => $lead->account_id, 'lead' => $lead->id, 'stage' => 'estimate', 'appointment' => $visit->id]).'#visit-presentations';

        return self::step('estimate', __('Choose the estimate for this visit'), $owner, __('Several estimates have options ready to present.'), $canManage ? $url : null);
    }

    /**
     * @param  array{from?: string, who?: string}  $estimateOrigin
     * @return Step
     */
    private static function pricedEstimate(Lead $lead, Estimate $estimate, ?Appointment $visit, string $owner, bool $canManage, array $estimateOrigin = []): array
    {
        $parameters = ['lead' => $lead, 'estimate' => $estimate, 'appointment' => $visit?->id, ...$estimateOrigin];
        $url = route('leads.estimate.present', $parameters);
        if ($canManage && $estimate->proposal === null && $estimate->options->count() === 1
            && ($delivery = $estimate->latestDelivery) !== null
            && $delivery->version === EmailEstimate::version($estimate, $estimate->options->sole())) {
            if ($delivery->declined_at !== null) {
                return self::step('estimate', __('Review customer feedback'), $owner, __('The customer declined the invitation. Review Activity before recording a sales decision.'), route('leads.estimate', $parameters));
            }

            if ($delivery->expiresAt()->lte(now())) {
                return self::step('estimate', __('Review expired invitation'), $owner, __('The customer link expired. Confirm the scope and recipient before sending a new link.'), route('leads.estimate', $parameters));
            }

            return self::step('estimate', __('Review sent estimate'), $owner,
                $delivery->opened_at === null ? __('The estimate was sent. Confirm receipt and discuss the options.') : __('The customer opened this estimate. Review their questions and selected work.'), $url);
        }

        return self::step('estimate', __('Present the estimate'), $owner, __('The priced options are ready to show the homeowner.'), $canManage ? $url : null);
    }

    /** @return Step */
    private static function step(string $stage, string $action, string $owner, string $detail, ?string $url = null): array
    {
        return compact('stage', 'action', 'owner', 'detail', 'url');
    }
}
