<?php

namespace App\Actions\ContactCenter;

use App\Actions\Audit\RecordAuditEvent;
use App\Enums\AuditAction;
use App\Enums\LeadStatus;
use App\Enums\Permission;
use App\Enums\SubcontractorStanding;
use App\Models\Lead;
use App\Models\LeadCadence;
use App\Models\Location;
use App\Models\PainterDay;
use App\Models\PainterDayBooking;
use App\Models\ProjectSize;
use App\Models\Subcontractor;
use App\Models\User;
use App\Support\Queue\CallingHours;
use App\Support\Queue\QueueEligibility;
use App\Support\ServiceAreas\TerritoryCoverage;
use App\Support\Subcontractors\Compliance;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final class PainterDays
{
    public function __construct(private RecordAuditEvent $audit) {}

    public function authorize(Lead $lead, User $actor): void
    {
        Gate::forUser($actor)->authorize('bookAppointment', $lead);
        abort_unless(app(QueueEligibility::class)->mayWork($actor, $lead), 403);
    }

    /** @return \Illuminate\Database\Eloquent\Collection<int,Subcontractor> */
    public function roster(Location $location): Collection
    {
        return Subcontractor::query()->where('standing', SubcontractorStanding::Active)
            ->whereRelation('locations', 'locations.id', $location->id)
            ->with(['locations', 'complianceRecords'])->orderBy('business_name')->get()
            ->filter(fn (Subcontractor $sub) => Compliance::for($sub)->isCompliant());
    }

    public function publish(User $actor, int $locationId, int $territoryId, int $painterId, string $date): void
    {
        DB::transaction(function () use ($actor, $locationId, $territoryId, $painterId, $date): void {
            $office = Location::query()->active()->lockForUpdate()->findOrFail($locationId);
            Gate::forUser($actor)->authorize(Permission::ManageTerritories, $office);
            Validator::make(['date' => $date], ['date' => ['required', 'date_format:Y-m-d', 'after:'.now(CallingHours::timezoneFor($office))->toDateString()]])->validate();
            $area = $office->territories()->where('is_active', true)->where('large_only', false)->lockForUpdate()->find($territoryId);
            $sub = Subcontractor::query()->lockForUpdate()->find($painterId);
            if (! $area || ! $sub || ! $this->roster($office)->contains($sub)) {
                throw ValidationException::withMessages(['schedule' => __('Choose an eligible painter and a full-service territory here.')]);
            }
            $day = PainterDay::query()->where('subcontractor_id', $sub->id)->where('work_date', $date)->lockForUpdate()->first();
            if ($day && ($day->available || $day->occupied() || $day->territory->location_id !== $office->id || $day->bookings()->whereNotNull('authorized_at')->exists())) {
                throw ValidationException::withMessages(['schedule' => __('This painter already has a day or payment on this date. Check all territories.')]);
            }
            $day ??= new PainterDay;
            $day->forceFill(['work_date' => $date, 'subcontractor_id' => $sub->id, 'territory_id' => $area->id, 'available' => true])->save();
            $this->audit->handle(AuditAction::PainterDayAvailability, $office, $actor, after: $day->only('id', 'territory_id', 'subcontractor_id', 'work_date', 'available'), location: $office);
        });
    }

    public function issue(Lead $lead): ?string
    {
        $coverage = TerritoryCoverage::forLead($lead);
        if ($coverage->issue) {
            return $coverage->issue;
        }
        if ($lead->status !== LeadStatus::Qualified || $lead->qualificationGaps() || $lead->contact?->isArchived()
            || blank($lead->property?->address_line1) || blank($lead->property->address_city) || blank($lead->property->address_state)) {
            return __('Finish qualification and confirm the customer, contact and full job address first.');
        }
        if ($lead->standingAppointment() || $lead->projectSize?->key !== ProjectSize::SMALL || $coverage->territory?->large_only
            || $lead->services->contains(fn ($service) => preg_match('/cabinet|spray|limewash|specialty stain/i', $service->name) === 1)) {
            return __('Use the estimate path for this scope or existing appointment.');
        }
        if (! $lead->location->painter_day_price_cents) {
            return __('The day price has not been set for this location.');
        }

        return null;
    }

    /** @return Collection<int,PainterDay> */
    public function openings(Lead $lead): Collection
    {
        $office = $lead->location;

        return PainterDay::query()->where('territory_id', TerritoryCoverage::forLead($lead)->territory?->id)
            ->where('available', true)->where('work_date', '>', now(CallingHours::timezoneFor($office))->toDateString())
            ->whereIn('subcontractor_id', $this->roster($office)->modelKeys())
            ->whereDoesntHave('bookings', fn ($q) => $q->whereNotNull('confirmed_at')->orWhere('expires_at', '>', now()))
            ->orderBy('work_date')->with('subcontractor')->get();
    }

    public function terms(Lead $lead): string
    {
        return hash('sha256', json_encode([$lead->location_id, $lead->location?->painter_day_price_cents, $lead->account_id, $lead->assigned_user_id,
            $lead->contact_id, $lead->contact?->phone, $lead->contact?->email, $lead->property_id,
            $lead->property?->address, $lead->property?->address_postal_code, $lead->project_size_id, $lead->services->modelKeys(),
            TerritoryCoverage::forLead($lead)->territory?->id], JSON_THROW_ON_ERROR));
    }

    public function valid(Lead $lead, PainterDay $day, string $terms): bool
    {
        return ! $this->issue($lead) && hash_equals($this->terms($lead), $terms)
            && $day->available && $day->territory_id === TerritoryCoverage::forLead($lead)->territory?->id
            && $day->work_date > now(CallingHours::timezoneFor($lead->location))->toDateString()
            && $this->roster($lead->location)->contains('id', $day->subcontractor_id);
    }

    public function hold(User $actor, int $leadId, int $dayId, string $terms, string $priorities, string $paint, bool $accepted, ?string $token = null): PainterDayBooking
    {
        return DB::transaction(function () use ($actor, $leadId, $dayId, $terms, $priorities, $paint, $accepted, $token): PainterDayBooking {
            $lead = Lead::query()->lockForUpdate()->findOrFail($leadId);
            $this->authorize($lead, $actor);
            $cadence = LeadCadence::query()->where('lead_id', $leadId)->lockForUpdate()->first();
            if (($token || $cadence?->isInQueue()) && (! $cadence?->isHeldAt(now()) || $cadence->held_by_user_id !== $actor->id || $cadence->hold_token !== $token)) {
                throw ValidationException::withMessages(['checkout' => __('The queue hold has changed. Reopen this lead.')]);
            }
            Validator::make(compact('priorities', 'paint', 'accepted'), [
                'priorities' => ['required', 'string', 'max:1500', 'not_regex:/(?:\d[ -]?){13,19}/'],
                'paint' => 'required|in:owner,pickup', 'accepted' => 'accepted',
            ])->validate();
            $day = PainterDay::query()->lockForUpdate()->findOrFail($dayId);
            if (! $this->valid($lead, $day, $terms) || $day->occupied() || PainterDayBooking::current($leadId)) {
                throw ValidationException::withMessages(['checkout' => __('The job, price or opening changed. Refresh and review before holding a day.')]);
            }
            $price = $lead->location->painter_day_price_cents;
            $booking = new PainterDayBooking;
            $booking->forceFill(['lead_id' => $lead->id, 'setter_id' => $actor->id, 'painter_day_id' => $day->id, 'property_id' => $lead->property_id,
                'terms_hash' => $terms, 'script_version' => 'day-v1', 'priorities' => trim($priorities), 'paint' => $paint, 'price_cents' => $price,
                'deposit_cents' => intdiv($price * 75 + 50, 100), 'expires_at' => now()->addMinutes($lead->location->painter_hold_minutes)])->save();
            $this->audit->handle(AuditAction::PainterDayHeld, $lead, $actor, after: ['booking' => $booking->id, 'day' => $day->id, 'price' => $price, 'deposit' => $booking->deposit_cents, 'expires' => $booking->expires_at->toIso8601String()], location: $lead->location);

            return $booking;
        });
    }
}
