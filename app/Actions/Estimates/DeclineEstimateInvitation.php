<?php

namespace App\Actions\Estimates;

use App\Actions\Audit\RecordAuditEvent;
use App\Enums\AuditAction;
use App\Models\Estimate;
use App\Models\EstimateEmail;
use App\Models\Lead;
use Illuminate\Support\Facades\DB;

class DeclineEstimateInvitation
{
    public function __construct(private RecordAuditEvent $audit) {}

    /** Close only the reviewed invitation. Sales staff still decide the proposal result. */
    public function handle(Estimate $estimate, int $deliveryId): void
    {
        DB::transaction(function () use ($estimate, $deliveryId): void {
            $lead = Lead::query()->lockForUpdate()->findOrFail($estimate->lead_id);
            $locked = $lead->estimates()->lockForUpdate()->findOrFail($estimate->id);
            $delivery = EstimateEmail::query()->where('estimate_id', $locked->id)
                ->lockForUpdate()->findOrFail($deliveryId);
            $delivery->reviewableEstimate();
            $delivery->forceFill(['declined_at' => now()])->save();

            $this->audit->handle(AuditAction::LeadEstimateInvitationDeclined, $lead,
                after: ['estimate' => $locked->id, 'delivery' => $delivery->id], location: $locked->location);
        }, attempts: 3);
    }
}
