<?php

namespace App\Policies;

use App\Enums\Permission;
use App\Enums\ProposalResult;
use App\Models\Estimate;
use App\Models\Lead;
use App\Models\User;
use Illuminate\Support\Facades\Gate;

/**
 * Who may see and build a Lead's estimates (docs/slice-31-estimating-plan.md,
 * step 31c; decision 204): as for its proposals, anyone who may see the Lead
 * sees them; the salesperson the Lead is with, or a manager where the Lead
 * is, builds them; only a manager changes an estimate's hourly rate. Sold
 * and lost estimates stay locked except for the crew note after a sale.
 */
class EstimatePolicy
{
    public function view(User $user, Estimate $estimate): bool
    {
        return $estimate->archived_at === null && Gate::forUser($user)->allows('view', $estimate->lead);
    }

    /**
     * Start an estimate on a Lead.
     */
    public function create(User $user, Lead $lead): bool
    {
        return Gate::forUser($user)->allows('manageProposals', $lead);
    }

    public function update(User $user, Estimate $estimate): bool
    {
        // Read as it is now, not as it was when the estimate was loaded.
        $result = $estimate->proposal()->first()?->result;

        return $estimate->archived_at === null && ($result === null || $result === ProposalResult::Pending) && Gate::forUser($user)->allows('manageProposals', $estimate->lead);
    }

    public function updateSoldCrewNote(User $user, Estimate $estimate): bool
    {
        return $this->view($user, $estimate)
            && $estimate->location_id === $estimate->lead->location_id
            && Gate::forUser($user)->allows('manageProposals', $estimate->lead)
            && $estimate->proposal()->first()?->result === ProposalResult::Sold;
    }

    /**
     * Change the hourly rate an estimate is priced at: a manager only (decision 204, question 4).
     */
    public function changeHourlyRate(User $user, Estimate $estimate): bool
    {
        return $this->update($user, $estimate) && $user->hasPermissionAt(Permission::ManageAppointments, $estimate->location);
    }
}
