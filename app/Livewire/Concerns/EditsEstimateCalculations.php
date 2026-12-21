<?php

namespace App\Livewire\Concerns;

use App\Actions\Estimates\ChangeEstimateDeposit;
use App\Actions\Estimates\ChangeEstimateDiscounts;
use App\Actions\Estimates\ChangeEstimateHourlyRate;
use App\Actions\QuickBooks\SyncEstimateToQuickBooks;
use App\Models\Estimate;
use App\Support\Pricing\Decimal;
use Flux\Flux;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Locked;

/**
 * @property-read Estimate $estimate
 * @property-read bool $usesQuickBooksTax
 */
trait EditsEstimateCalculations
{
    /** @var array{string, string}|null */
    #[Locked]
    public ?array $originalDeposit = null;

    /** @var array{string, list<int|string>, string}|null */
    #[Locked]
    public ?array $originalCalculations = null;

    public function openEstimateSettings(): void
    {
        $this->authorize('view', $this->estimate);
        $this->resetValidation();
        $this->fillTerms();
        $this->originalDeposit = [$this->depositKind, $this->depositValue];
        $this->dispatch('estimate-settings-opened');
        Flux::modal('estimate-settings')->show();
    }

    public function confirmEstimateSettings(ChangeEstimateDeposit $deposit): void
    {
        $this->authorize('view', $this->estimate);
        abort_if($this->originalDeposit === null, 403);
        if ($this->originalDeposit !== [$this->depositKind, $this->depositValue]) {
            $this->saveDeposit($deposit);
        }
        $this->originalDeposit = null;
        Flux::modal('estimate-settings')->close();
    }

    public function openCalculations(): void
    {
        $this->authorize('view', $this->estimate);
        $this->resetValidation();
        $this->fillTerms();
        $this->hourlyRate = (string) Decimal::plain($this->hourlyRate);
        $this->originalCalculations = [$this->hourlyRate, $this->discountIds, $this->taxRateId];
        $this->dispatch('estimate-calculations-opened');
        Flux::modal('estimate-calculations')->show();
    }

    /** Refresh the saved estimate's tax without discarding the dialog's unsaved inputs. */
    public function refreshCalculationTax(SyncEstimateToQuickBooks $sync): void
    {
        $this->authorize('update', $this->estimate);
        abort_unless($this->originalCalculations !== null && $this->usesQuickBooksTax, 403);
        $draft = [$this->hourlyRate, $this->discountIds, $this->taxRateId];
        $this->fetchTax($sync);
        [$this->hourlyRate, $this->discountIds, $this->taxRateId] = $draft;
    }

    public function saveCalculations(ChangeEstimateHourlyRate $rate, ChangeEstimateDiscounts $discounts): void
    {
        $this->authorize('view', $this->estimate);
        abort_if($this->originalCalculations === null, 403);
        [$hourlyRate, $discountIds, $taxRateId] = $this->originalCalculations;
        $rateChanged = $this->hourlyRate !== $hourlyRate;
        $taxChanged = $this->taxRateId !== $taxRateId;
        $termsChanged = $this->discountIds !== $discountIds || $taxChanged;
        abort_if($taxChanged && $this->usesQuickBooksTax, 403);

        if ($rateChanged || $termsChanged) {
            DB::transaction(function () use ($rate, $discounts, $rateChanged, $termsChanged): void {
                if ($rateChanged) {
                    $rate->handle($this->estimate, $this->hourlyRate, $this->user());
                }
                if ($termsChanged) {
                    $tax = $this->usesQuickBooksTax || $this->taxRateId === '' ? null : $this->taxRateId;
                    $discounts->handle($this->estimate, $this->discountIds, $tax, $this->user());
                }
            });
            $this->changed();
        }

        $this->originalCalculations = null;
        $this->dispatch('estimate-calculations-saved');
        Flux::modal('estimate-calculations')->close();
    }
}
