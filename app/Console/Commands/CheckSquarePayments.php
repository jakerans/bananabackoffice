<?php

namespace App\Console\Commands;

use App\Actions\Projects\CheckSquarePayment;
use App\Models\ProjectPayment;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('backoffice:square-payments')]
#[Description('Recheck pending Square card payments without charging customers')]
class CheckSquarePayments extends Command
{
    public function handle(CheckSquarePayment $check): int
    {
        $failed = false;
        foreach (ProjectPayment::query()->where('provider', ProjectPayment::SQUARE)->where('outcome', ProjectPayment::PENDING)
            ->whereNull('reversed_at')->lazyById(50) as $payment) {
            if (! $check->handle($payment)) {
                $failed = true;
            }
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
