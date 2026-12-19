<?php

namespace App\Actions\Staff;

use App\Actions\Audit\RecordAuditEvent;
use App\Actions\Leads\ReleaseUnworkableAssignments;
use App\Actions\Queue\EndQueueHold;
use App\Enums\AuditAction;
use App\Enums\Role;
use App\Models\AccessGrant;
use App\Support\Queue\QueueTransaction;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class RevokeAccess
{
    public function __construct(
        private RecordAuditEvent $recordAuditEvent,
        private ReleaseUnworkableAssignments $releaseUnworkableAssignments,
        private EndQueueHold $endQueueHold,
        private QueueTransaction $queueTransaction,
    ) {}

    /**
     * Remove an access grant, keeping at least one Owner who can sign in and manage the system.
     *
     * The grant itself is deleted, so the audit event keeps what it was. Any Lead
     * the person was responsible for and can no longer work becomes unassigned,
     * and a Lead they hold from the call queue and can no longer work is taken
     * back at once.
     *
     * If the database reports a deadlock or says it is busy, the person and
     * the grant are read again and the whole removal is tried again, checks
     * included (decision 87).
     *
     * @throws ValidationException
     */
    public function handle(AccessGrant $grant): void
    {
        $this->queueTransaction->attempt(
            function () use ($grant): void {
                $this->revoke($grant);
            },
            function () use ($grant): void {
                // The failed try deleted the grant in memory only.
                $grant->exists = AccessGrant::query()->whereKey($grant->getKey())->exists();
                $grant->user->refresh();
            },
        );
    }

    /**
     * @throws ValidationException
     */
    private function revoke(AccessGrant $grant): void
    {
        $staff = $grant->user;

        DB::transaction(function () use ($grant, $staff): void {
            $staff->lockForAccessRemoval();
            $current = $staff->accessGrants()->lockForUpdate()->find($grant->id);
            if ($current === null) {
                throw ValidationException::withMessages(['grant' => __('This access has already been removed.')]);
            }
            if ($current->role === Role::Owner && $staff->isLastUsableOwner()) {
                throw ValidationException::withMessages([
                    'grant' => __('This is the only Owner who can sign in. Make sure another Owner has signed in before removing this one.'),
                ]);
            }

            $removed = $current->auditSummary();
            $location = $current->location;

            $current->delete();

            $this->recordAuditEvent->handle(
                AuditAction::StaffAccessRevoked,
                $staff,
                before: $removed,
                location: $location,
            );

            $this->releaseUnworkableAssignments->handle($staff);

            $this->endQueueHold->forStaffMember($staff, onlyIfTheyMayNoLongerWorkIt: true);
        });

        $grant->exists = false;
        $staff->unsetRelation('accessGrants');
    }
}
