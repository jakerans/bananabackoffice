<?php

namespace App\Actions\Agreements;

use App\Actions\QuickBooks\SyncEstimateToQuickBooks;
use App\Enums\AppointmentState;
use App\Models\Agreement;
use App\Models\AgreementWording;
use App\Models\Appointment;
use App\Models\Estimate;
use App\Models\EstimateEmail;
use App\Models\User;
use App\Support\Pricing\EstimatePricing;
use App\Support\Sales\VisitContext;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

class SignEmailedEstimate
{
    public function __construct(private SignAgreement $signAgreement) {}

    /** @param array<mixed> $selected */
    public static function eligible(EstimateEmail $delivery, array $selected): bool
    {
        try {
            $delivery = $delivery->fresh() ?? abort(410);
            $estimate = $delivery->reviewableEstimate();

            return $delivery->sender !== null && self::appointmentFor($estimate, $delivery->sender, $selected) !== null;
        } catch (ValidationException|HttpException) {
            return false;
        }
    }

    /**
     * Check the customer's choice on a freshly verified copy, both for the
     * preview and under the sale lock. A link can never mark a visit run.
     *
     * @param  array<mixed>  $selected
     */
    public static function appointmentFor(Estimate $estimate, User $actor, array $selected): ?Appointment
    {
        $lead = $estimate->lead;
        $visitId = VisitContext::estimateVisit($lead, $estimate);
        if ($visitId === null || $estimate->isSettled() || AgreementWording::current() === null
            || Gate::forUser($actor)->denies('manageProposals', $lead)
            || ($estimate->proposal !== null && ! $estimate->proposal->appointments()->whereKey($visitId)->exists())) {
            return null;
        }

        $visit = $lead->appointments()->where('state', AppointmentState::Run)->where('starts_at', '<=', now())->find($visitId);
        if ($visit === null || Gate::forUser($actor)->denies('closeOutAppointment', [$lead, $visit])) {
            return null;
        }

        $option = $estimate->options->sole();
        $original = $option->selectedExtras();
        $option->previewExtras($selected);

        // Only staff can request new tax figures from QuickBooks.
        if (SyncEstimateToQuickBooks::isAvailableFor($estimate)
            && ($original !== $option->selectedExtras() || SyncEstimateToQuickBooks::isBehind($estimate))) {
            return null;
        }

        return app(EstimatePricing::class)->price($estimate, $option)->totalCents > 0 ? $visit : null;
    }

    /** @param array<mixed> $selected */
    public function handle(
        EstimateEmail $delivery,
        array $selected,
        string $signerName,
        bool $agreed,
        mixed $signature,
        ?string $ip,
        ?string $userAgent,
        int $reviewedTotalCents,
        bool $typed = false,
    ): Agreement {
        $delivery = $delivery->fresh() ?? abort(410);
        $estimate = $delivery->reviewableEstimate();

        return $this->signAgreement->handle(
            $estimate->lead, $estimate, $estimate->options->sole(), $signerName, $agreed, $signature,
            $delivery->sender ?? abort(410), $ip, $userAgent, delivery: $delivery, selected: $selected, typed: $typed,
            reviewedTotalCents: $reviewedTotalCents,
        );
    }
}
