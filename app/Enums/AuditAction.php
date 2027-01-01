<?php

namespace App\Enums;

use Illuminate\Support\Str;

/**
 * The important changes Backoffice keeps a permanent record of.
 *
 * A stored value never changes once events exist that use it. Add a case in
 * the step that builds the change it records.
 */
enum AuditAction: string
{
    case StaffInvited = 'staff.invited';
    case StaffInvitationResent = 'staff.invitation_resent';
    case StaffInvitationAccepted = 'staff.invitation_accepted';
    case StaffAccessGranted = 'staff.access_granted';
    case StaffAccessRevoked = 'staff.access_revoked';
    case StaffDeactivated = 'staff.deactivated';
    case StaffReactivated = 'staff.reactivated';
    case StaffImpersonationStarted = 'staff.impersonation_started';
    case StaffImpersonationStopped = 'staff.impersonation_stopped';
    case StaffQueueManagerViewChanged = 'staff.queue_manager_view_changed';
    case StaffTwoFactorReset = 'staff.two_factor_reset';
    case LocationCreated = 'location.created';
    case PainterDaySettings = 'location.painter_day_settings';
    case PainterDayAvailability = 'location.painter_day_availability';
    case PainterDayHeld = 'lead.painter_day_held';
    case PainterDayAuthorized = 'lead.painter_day_authorized';
    case PainterDayInvoice = 'lead.painter_day_invoice';
    case PainterDayText = 'lead.painter_day_text';
    case PainterDayConfirmed = 'lead.painter_day_confirmed';
    case PainterDayReview = 'lead.painter_day_review';
    case LocationRenamed = 'location.renamed';
    case LocationDeactivated = 'location.deactivated';
    case LocationReactivated = 'location.reactivated';
    case LocationSwitchedOn = 'location.switched_on';
    case LocationServiceAreaChanged = 'location.service_area_changed';
    case TerritoryChanged = 'location.territory_changed';
    case LocationTimezoneChanged = 'location.timezone_changed';
    case ListOptionAdded = 'list_option.added';
    case ListOptionRenamed = 'list_option.renamed';
    case ListOptionReclassified = 'list_option.reclassified';
    case ListOptionMoved = 'list_option.moved';
    case ListOptionDeactivated = 'list_option.deactivated';
    case ListOptionReactivated = 'list_option.reactivated';
    case LeadReceived = 'lead.received';
    case LeadInquiryCorrected = 'lead.inquiry_corrected';
    case LeadAttributionChanged = 'lead.attribution_changed';
    case LeadWorkStarted = 'lead.work_started';
    case LeadServicesChanged = 'lead.services_changed';
    case LeadProjectSizeChanged = 'lead.project_size_changed';
    case LeadRouted = 'lead.routed';
    case LeadTransferred = 'lead.transferred';
    case LeadReturnedToCentral = 'lead.returned_to_central';
    case LeadAssigned = 'lead.assigned';
    case LeadReassigned = 'lead.reassigned';
    case LeadUnassigned = 'lead.unassigned';
    case LeadAppointmentBooked = 'lead.appointment_booked';
    case LeadAppointmentBookedInError = 'lead.appointment_booked_in_error';
    case LeadAppointmentRescheduled = 'lead.appointment_rescheduled';
    case LeadAppointmentMoved = 'lead.appointment_moved';
    case LeadAppointmentCancelled = 'lead.appointment_cancelled';
    case LeadAppointmentRebooked = 'lead.appointment_rebooked';
    case LeadReturnedFromSales = 'lead.returned_from_sales';
    case LeadTakenBackBySales = 'lead.taken_back_by_sales';
    case LeadAppointmentRun = 'lead.appointment_run';
    case LeadAppointmentNoShow = 'lead.appointment_no_show';
    case LeadAppointmentCloseOutCorrected = 'lead.appointment_close_out_corrected';
    case LeadAppointmentNoDemoReason = 'lead.appointment_no_demo_reason';
    case LeadProposalAdded = 'lead.proposal_added';
    case LeadProposalPresentedAgain = 'lead.proposal_presented_again';
    case LeadProposalSold = 'lead.proposal_sold';
    case LeadProposalLost = 'lead.proposal_lost';
    case LeadProposalStillPending = 'lead.proposal_still_pending';
    case LeadProposalResultCorrected = 'lead.proposal_result_corrected';
    case LeadProposalEdited = 'lead.proposal_edited';
    case LeadProposalAddedInError = 'lead.proposal_added_in_error';
    case LeadAgreementSigned = 'lead.agreement_signed';
    case LeadAgreementVoided = 'lead.agreement_voided';
    case LeadEstimateEmailed = 'lead.estimate_emailed';
    case LeadEstimateInvitationDeclined = 'lead.estimate_invitation_declined';
    case LeadEstimateShared = 'lead.estimate_shared';
    case LeadAgreementEmailed = 'lead.agreement_emailed';
    case LeadDiscoverySaved = 'lead.discovery_saved';
    case LeadEstimateStarted = 'lead.estimate_started';
    case LeadEstimateDuplicated = 'lead.estimate_duplicated';
    case LeadEstimateArchived = 'lead.estimate_archived';
    case LeadEstimateDeleted = 'lead.estimate_deleted';
    case LeadEstimateRestored = 'lead.estimate_restored';
    case LeadEstimateHourlyRateChanged = 'lead.estimate_hourly_rate_changed';
    case LeadEstimateDiscountsChanged = 'lead.estimate_discounts_changed';
    case LeadEstimateRepriced = 'lead.estimate_repriced';
    case LeadEstimateTaxFromQuickbooks = 'lead.estimate_tax_from_quickbooks';
    case LeadEstimateDepositChanged = 'lead.estimate_deposit_changed';
    case LeadEstimateRecipientChanged = 'lead.estimate_recipient_changed';
    case LeadEstimateNoteChanged = 'lead.estimate_note_changed';
    case LeadEstimateScopeChanged = 'lead.estimate_scope_changed';
    case LeadEstimateProductsSwapped = 'lead.estimate_products_swapped';
    case LeadEstimateTemplateSaved = 'lead.estimate_template_saved';
    case LeadEstimateTemplateApplied = 'lead.estimate_template_applied';
    case LeadMarkedLost = 'lead.marked_lost';
    case LeadLostUndone = 'lead.lost_undone';
    case ProjectCreated = 'project.created';
    case ProjectBroughtBack = 'project.brought_back';
    case ProjectCancelled = 'project.cancelled';
    case ProjectEdited = 'project.edited';
    case ProjectHandoffCompleted = 'project.handoff_completed';
    case ProjectHandoffChanged = 'project.handoff_changed';
    case ProjectProductionManagerAssigned = 'project.production_manager_assigned';
    case ProjectProductionManagerChanged = 'project.production_manager_changed';
    case ProjectTaken = 'project.taken';
    case ProjectWelcomeCallRecorded = 'project.welcome_call_recorded';
    case ProjectWelcomeCallUndone = 'project.welcome_call_undone';
    case ProjectTimeframeSet = 'project.timeframe_set';
    case ProjectTimeframeChanged = 'project.timeframe_changed';
    case ProjectColorsStarted = 'project.colors_started';
    case ProjectColorsNewVersion = 'project.colors_new_version';
    case ProjectColorLineAdded = 'project.color_line_added';
    case ProjectColorLineChanged = 'project.color_line_changed';
    case ProjectColorLineRemoved = 'project.color_line_removed';
    case ProjectColorsSentForApproval = 'project.colors_sent_for_approval';
    case ProjectColorsApproved = 'project.colors_approved';
    case ProjectWorkPackageAdded = 'project.work_package_added';
    case ProjectWorkPackageChanged = 'project.work_package_changed';
    case ProjectWorkPackageRemoved = 'project.work_package_removed';
    case ProjectWindowProposed = 'project.window_proposed';
    case ProjectWindowWithdrawn = 'project.window_withdrawn';
    case ProjectScheduleConfirmed = 'project.schedule_confirmed';
    case ProjectCrewArrivalChanged = 'project.crew_arrival_changed';
    case ProjectRescheduled = 'project.rescheduled';
    case ProjectPayoutSet = 'project.payout_set';
    case ProjectWorkAwarded = 'project.work_awarded';
    case ProjectAwardEnded = 'project.award_ended';
    case ProjectAwardAcceptedAgain = 'project.award_accepted_again';
    case ProjectWorkOrderSent = 'project.work_order_sent';
    case ProjectWorkStarted = 'project.work_started';
    case ProjectDailyUpdateLogged = 'project.daily_update_logged';
    case ProjectCrewBlockerResolved = 'project.crew_blocker_resolved';
    case ProjectWorkFinished = 'project.work_finished';
    case ProjectWorkExtended = 'project.work_extended';
    case ProjectInspected = 'project.inspected';
    case ProjectWalkthroughDone = 'project.walkthrough_done';
    case ProjectPunchItemAdded = 'project.punch_item_added';
    case ProjectPunchItemDone = 'project.punch_item_done';
    case ProjectSignedOff = 'project.signed_off';
    case ProjectNotSatisfied = 'project.not_satisfied';
    case InsuranceDeductionChanged = 'insurance_deduction.changed';
    case SubcontractorAdded = 'subcontractor.added';
    case SubcontractorChanged = 'subcontractor.changed';
    case SubcontractorStandingChanged = 'subcontractor.standing_changed';
    case SubcontractorVipSet = 'subcontractor.vip_set';
    case SubcontractorVipRemoved = 'subcontractor.vip_removed';
    case SubcontractorComplianceRecorded = 'subcontractor.compliance_recorded';
    case SubcontractorScored = 'subcontractor.scored';
    case ProjectInvoiceRecorded = 'project.invoice_recorded';
    case ProjectInvoiceVoided = 'project.invoice_voided';
    case ProjectInvoiceEmailReviewed = 'project.invoice_email_reviewed';
    case ProjectPaymentReviewed = 'project.payment_reviewed';
    case ProjectPaymentRecorded = 'project.payment_recorded';
    case ProjectPaymentApproved = 'project.payment_approved';
    case ProjectPaymentReversed = 'project.payment_reversed';
    case ProjectDepositChanged = 'project.deposit_changed';
    case ProjectReleasedToProduction = 'project.released_to_production';
    case ProjectCollectionContactRecorded = 'project.collection_contact_recorded';
    case ProjectChangeOrderDrafted = 'project.change_order_drafted';
    case ProjectChangeOrderSigned = 'project.change_order_signed';
    case ProjectChangeOrderWithdrawn = 'project.change_order_withdrawn';
    case ProjectWorkRevised = 'project.work_revised';
    case SourceAdded = 'reconciliation.source_added';
    case AccrualApproved = 'reconciliation.accrual_approved';
    case MonthReviewed = 'reconciliation.month_reviewed';
    case MonthLocked = 'reconciliation.month_locked';
    case AccrualReversed = 'reconciliation.accrual_reversed';
    case StatementImported = 'reconciliation.statement_imported';
    case HistoryImported = 'reconciliation.quickbooks_history_imported';
    case HistoryReviewed = 'reconciliation.quickbooks_history_reviewed';
    case EntryReviewed = 'reconciliation.entry_reviewed';
    case BooksMapped = 'location.books_mapped';
    case PurchaseChanged = 'location.purchase_changed';
    case ProjectCostRecorded = 'project.cost_recorded';
    case ProjectCostVoided = 'project.cost_voided';
    case ProjectJobCostingSubmitted = 'project.job_costing_submitted';
    case ProjectJobCostingApproved = 'project.job_costing_approved';
    case ProjectFinanciallyClosed = 'project.financially_closed';
    case ProjectFinancialCloseReopened = 'project.financial_close_reopened';
    case ProjectAccuracyStrike = 'project.accuracy_strike';
    case LocationTargetMarginChanged = 'location.target_margin_changed';
    case LocationSalesTargetChanged = 'location.sales_target_changed';
    case LocationScorecardChanged = 'location.scorecard_changed';
    case QuickBooksConnected = 'location.quickbooks_connected';
    case QuickBooksDisconnected = 'location.quickbooks_disconnected';
    case ScorecardSubmitted = 'scorecard.submitted';
    case ScorecardLineCorrected = 'scorecard.line_corrected';
    case MarketingSpendRecorded = 'marketing.spend_recorded';
    case PricingImported = 'pricing.imported';
    case PricingCustomized = 'pricing.customized';
    case PricingHourlyRatesChanged = 'pricing.hourly_rates_changed';
    case PricingCategoryAdded = 'pricing.category_added';
    case PricingCategoryChanged = 'pricing.category_changed';
    case PricingRateAdded = 'pricing.rate_added';
    case PricingRateChanged = 'pricing.rate_changed';
    case PricingPaintAdded = 'pricing.paint_added';
    case PricingPaintChanged = 'pricing.paint_changed';
    case PricingDiscountAdded = 'pricing.discount_added';
    case PricingDiscountChanged = 'pricing.discount_changed';
    case PricingTaxRateAdded = 'pricing.tax_rate_added';
    case PricingTaxRateChanged = 'pricing.tax_rate_changed';
    case PricingAreaAdded = 'pricing.area_added';
    case PricingAreaChanged = 'pricing.area_changed';
    case PricingLineItemAdded = 'pricing.line_item_added';
    case PricingLineItemChanged = 'pricing.line_item_changed';
    case PricingListReordered = 'pricing.list_reordered';
    case PricingAgreementWordingSaved = 'pricing.agreement_wording_saved';
    case ProjectAmbassadorPackageRecorded = 'project.ambassador_package_recorded';
    case ProjectAmbassadorObligationHandled = 'project.ambassador_obligation_handled';
    case WarrantyCaseOpened = 'warranty.case_opened';
    case WarrantyCaseAssigned = 'warranty.case_assigned';
    case WarrantyCaseClosed = 'warranty.case_closed';
    case WarrantyBudgetApproved = 'warranty.budget_approved';
    case WarrantyVisitScheduled = 'warranty.visit_scheduled';
    case WarrantyCaseCompleted = 'warranty.case_completed';
    case WarrantyCostRecorded = 'warranty.cost_recorded';
    case WarrantyCostVoided = 'warranty.cost_voided';
    case ProjectAdjustmentRequested = 'project.adjustment_requested';
    case ProjectAdjustmentApproved = 'project.adjustment_approved';
    case ProjectAdjustmentDeclined = 'project.adjustment_declined';
    case ProjectRefundPaid = 'project.refund_paid';
    case PayPlanSet = 'compensation.plan_set';
    case CompensationAdjusted = 'compensation.adjusted';
    case PayrollFinalized = 'compensation.payroll_finalized';
    case PayrollPaid = 'compensation.payroll_paid';
    case PayrollImported = 'compensation.payroll_imported';
    case PayrollImportVoided = 'compensation.payroll_import_voided';
    case PayrollIdChanged = 'compensation.payroll_id_changed';
    case LocationDepositPolicyChanged = 'location.deposit_policy_changed';
    case AttachmentAdded = 'attachment.added';
    case AttachmentRemoved = 'attachment.removed';
    case AttachmentPurged = 'attachment.purged';
    case LocationComplianceRequirementAdded = 'location.compliance_requirement_added';
    case LocationComplianceRequirementRemoved = 'location.compliance_requirement_removed';
    case LeadReceivedTimeCorrected = 'lead.received_time_corrected';
    case LeadQualified = 'lead.qualified';
    case LeadReturnedToWorking = 'lead.returned_to_working';
    case LeadMovedToNurture = 'lead.moved_to_nurture';
    case LeadFollowUpRescheduled = 'lead.follow_up_rescheduled';
    case LeadResumedFromNurture = 'lead.resumed_from_nurture';
    case LeadDisqualified = 'lead.disqualified';
    case LeadDisqualificationCorrected = 'lead.disqualification_corrected';
    case LeadReopened = 'lead.reopened';
    case LeadReturnedToQueue = 'lead.returned_to_queue';
    case AccountCreated = 'account.created';
    case AccountEdited = 'account.edited';
    case AccountArchived = 'account.archived';
    case AccountRestored = 'account.restored';
    case LeadCustomerLinked = 'lead.customer_linked';
    case LeadCustomerLinkChanged = 'lead.customer_link_changed';
    case LeadCustomerUnlinked = 'lead.customer_unlinked';
    case ContactCreated = 'contact.created';
    case ContactDetailsEdited = 'contact.details_edited';
    case ContactConnected = 'account.contact_connected';
    case ContactDisconnected = 'account.contact_disconnected';
    case ContactReconnected = 'account.contact_reconnected';
    case ContactRolesChanged = 'account.contact_roles_changed';
    case PrimaryContactChanged = 'account.primary_contact_changed';
    case PropertyCreated = 'property.created';
    case PropertyEdited = 'property.edited';
    case PropertyArchived = 'property.archived';
    case PropertyRestored = 'property.restored';
    case NoteAddedWhileImpersonating = 'note.added_while_impersonating';
    case NoteRemoved = 'note.removed';
    case ProjectSizeRangeChanged = 'project_size.range_changed';
    case ContactCenterCadenceChanged = 'contact_center.cadence_changed';
    case ContactCenterReminderDraftChanged = 'contact_center.reminder_draft_changed';
    case ContactCenterCallingHoursChanged = 'contact_center.calling_hours_changed';
    case ContactCenterHoldLengthChanged = 'contact_center.hold_length_changed';
    case ContactCenterAutoDialChanged = 'contact_center.auto_dial_changed';
    case ContactCenterReleaseDaysChanged = 'contact_center.release_days_changed';
    case ContactCenterProposalValidDaysChanged = 'contact_center.proposal_valid_days_changed';

    /**
     * What each kind of record is called, by the first part of a stored value.
     */
    private const array NOUNS = [
        'staff' => 'Staff member',
        'location' => 'Location',
        'list_option' => 'List option',
        'lead' => 'Lead',
        'project' => 'Project',
        'insurance_deduction' => 'Insurance deduction',
        'subcontractor' => 'Subcontractor',
        'scorecard' => 'Scorecard',
        'marketing' => 'Marketing spend',
        'warranty' => 'Warranty case',
        'reconciliation' => 'Reconciliation',
        'compensation' => 'Pay',
        'attachment' => 'File',
        'account' => 'Customer',
        'contact' => 'Contact',
        'property' => 'Property',
        'note' => 'Note',
        'project_size' => 'Project size',
        'contact_center' => 'Contact Center settings',
        'pricing' => 'Pricing',
    ];

    /**
     * The Audit Log's areas (slice 29, decision 191), by the first part of a stored value.
     */
    private const array AREA_OF = [
        'lead' => 'leads',
        'project' => 'projects',
        'account' => 'customers',
        'contact' => 'customers',
        'property' => 'customers',
        'staff' => 'staff',
        'location' => 'settings',
        'list_option' => 'settings',
        'project_size' => 'settings',
        'contact_center' => 'settings',
        'insurance_deduction' => 'settings',
        'subcontractor' => 'subcontractors',
        'warranty' => 'warranty',
        'reconciliation' => 'finance',
        'compensation' => 'pay',
        'scorecard' => 'scorecards',
        'marketing' => 'marketing',
        'attachment' => 'files',
        'note' => 'files',
        'pricing' => 'pricing',
    ];

    /**
     * The areas the Audit Log can be narrowed to, in the order they are offered.
     */
    public const array AREAS = [
        'leads' => 'Leads',
        'projects' => 'Projects',
        'customers' => 'Customers',
        'staff' => 'Staff',
        'settings' => 'Locations and settings',
        'subcontractors' => 'Subcontractors',
        'warranty' => 'Warranty',
        'finance' => 'Finance',
        'pay' => 'Pay',
        'scorecards' => 'Scorecards',
        'marketing' => 'Marketing',
        'files' => 'Files and notes',
        'pricing' => 'Pricing',
    ];

    /**
     * What was done, in words, from the stored value: "Lead · Appointment booked".
     */
    public function label(): string
    {
        [$kind, $what] = explode('.', $this->value, 2);

        // The stored values keep "proposal"; people read "Estimate" (step 31e; decision 207, question 5).
        $what = $what === 'proposal_added' ? 'estimate_presented' : str_replace('proposal', 'estimate', $what);

        return __(self::NOUNS[$kind]).' · '.__(Str::ucfirst(str_replace('_', ' ', $what)));
    }

    /**
     * The key of the Audit Log area this change belongs to.
     */
    public function area(): string
    {
        return self::AREA_OF[explode('.', $this->value, 2)[0]];
    }

    /**
     * Every action in an area.
     *
     * @return list<self>
     */
    public static function inArea(string $area): array
    {
        return array_values(array_filter(self::cases(), fn (self $action): bool => $action->area() === $area));
    }
}
