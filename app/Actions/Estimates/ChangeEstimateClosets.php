<?php

namespace App\Actions\Estimates;

use App\Models\Estimate;
use App\Models\EstimateOption;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;

/**
 * Take an option's closets out of its price, or put them back
 * (docs/slice-40-estimate-and-presentation-plan.md, step 40b; decision 240).
 *
 * The rooms and line items marked as closets stay on the estimate as they
 * were measured and priced; taken out, they are left out of the option's
 * price and of what the customer is shown, until they are put back.
 */
class ChangeEstimateClosets
{
    public function __construct(private ChangeEstimate $changeEstimate) {}

    /**
     * Whoever may build the estimate.
     *
     * @throws AuthorizationException
     */
    public function handle(Estimate $estimate, EstimateOption $option, bool $out, User $actor): void
    {
        $this->changeEstimate->handle($estimate, $actor, function (Estimate $estimate) use ($option, $out): void {
            ChangeEstimate::ensureBelongs($estimate, $option);

            $option->forceFill(['closets_out' => $out])->save();
        });
    }
}
