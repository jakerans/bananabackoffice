@use('App\Support\Money')
@use('App\Actions\Estimates\ChangeEstimateDeposit')
@use('App\Models\Estimate')
@use('App\Support\Pricing\Decimal')

<form wire:submit="saveDiscounts" class="flex flex-col gap-3 mt-4 border-t border-slate-200 pt-4" data-test="estimate-discounts">
    <flux:heading level="3">{{ __('Discounts and tax') }}</flux:heading>
    @forelse ($this->bookDiscounts as $discount)
        <flux:checkbox wire:model="discountIds" :value="(string) $discount->id" :label="$discount->is_active ? $discount->name : __(':name (retired)', ['name' => $discount->name])" :disabled="! $editable" wire:key="discount-{{ $discount->id }}" />
    @empty
        <flux:text class="text-sm">{{ __('No named discounts in this price book.') }}</flux:text>
    @endforelse
    <flux:error name="discountIds" />
    @if ($this->usesQuickBooksTax)
        <div class="flex flex-col gap-2 rounded-lg bg-zinc-50 p-3" data-test="quickbooks-tax">
            <div class="text-sm font-medium text-ink">{{ __('Tax') }}</div>
            @if ($estimate->taxIsFromQuickBooks())
                <flux:text class="text-sm" data-test="quickbooks-tax-rate">{{ $estimate->tax_percent === null ? __('QuickBooks charges no tax at this address.') : __(':percent%, worked out by QuickBooks from the job\'s address.', ['percent' => Decimal::plain($estimate->tax_percent)]) }}</flux:text>
            @else
                <flux:text class="text-sm">{{ __('QuickBooks works it out from the job\'s address, once something is priced.') }}</flux:text>
            @endif
            <flux:error name="quickBooksTax" />
            @if ($editable)
                <div>
                    <flux:button type="button" size="sm" icon="arrow-path" wire:click="fetchTax" data-test="fetch-quickbooks-tax">{{ $estimate->taxIsFromQuickBooks() ? __('Check with QuickBooks again') : __('Get tax from QuickBooks') }}</flux:button>
                </div>
            @endif
        </div>
    @else
        <flux:select wire:model="taxRateId" :label="__('Tax')" :disabled="! $editable" data-test="tax-rate">
            <flux:select.option value="">{{ __('No tax') }}</flux:select.option>
            @foreach ($this->taxRates as $taxRate)
                <flux:select.option :value="(string) $taxRate->id" wire:key="tax-{{ $taxRate->id }}">{{ $taxRate->name }} ({{ Decimal::plain($taxRate->percent) }}%){{ $taxRate->is_active ? '' : ' · '.__('retired') }}</flux:select.option>
            @endforeach
        </flux:select>
        <flux:error name="taxRateId" />
    @endif
    @if ($editable)
        <div class="flex justify-end">
            <flux:button type="submit" size="sm" variant="primary" data-test="save-discounts">{{ __('Save') }}</flux:button>
        </div>
    @endif
</form>

@php($priceBeforeTax = $priced->subtotalCents - $priced->discountCents)
@php($depositNow = $estimate->depositCentsOn($priceBeforeTax))
<form wire:submit="saveDeposit" class="flex flex-col gap-3 mt-4 border-t border-slate-200 pt-4" data-test="estimate-deposit">
    <flux:heading level="3">{{ __('Deposit') }}</flux:heading>
    <flux:text class="text-xs" data-test="estimate-deposit-now">{{ __(':amount before tax.', ['amount' => Money::format($depositNow)]) }}</flux:text>
    <flux:select wire:model.live="depositKind" :label="__('Deposit')" :disabled="! $editable" data-test="deposit-kind">
        <flux:select.option :value="ChangeEstimateDeposit::POLICY">{{ __(':percent% (the usual here)', ['percent' => (int) $estimate->location->deposit_percent]) }}</flux:select.option>
        <flux:select.option :value="ChangeEstimateDeposit::PERCENT">{{ __('Another percent') }}</flux:select.option>
        <flux:select.option :value="ChangeEstimateDeposit::FLAT">{{ __('A flat amount') }}</flux:select.option>
        <flux:select.option :value="ChangeEstimateDeposit::NONE">{{ __('No deposit') }}</flux:select.option>
    </flux:select>
    @if ($depositKind === ChangeEstimateDeposit::PERCENT)
        <flux:input wire:model="depositValue" :label="__('Percent of the price before tax')" inputmode="numeric" :disabled="! $editable" data-test="deposit-value" />
    @elseif ($depositKind === ChangeEstimateDeposit::FLAT)
        <flux:input wire:model="depositValue" :label="__('Deposit ($)')" inputmode="decimal" :disabled="! $editable" data-test="deposit-value" />
    @endif
    <flux:error name="depositKind" />
    @if ($priceBeforeTax > 0 && $depositNow * 100 < $priceBeforeTax * Estimate::ADVANCE_DEPOSIT_PERCENT)
        <flux:text class="text-xs text-amber-700" data-test="deposit-no-advance">{{ __('No deposit, or one under :percent% of the price, pays no commission advance on this job.', ['percent' => Estimate::ADVANCE_DEPOSIT_PERCENT]) }}</flux:text>
    @endif
    @if ($editable)
        <div class="flex justify-end">
            <flux:button type="submit" size="sm" variant="primary" data-test="save-deposit">{{ __('Save') }}</flux:button>
        </div>
    @endif
</form>

<form wire:submit="saveHourlyRate" class="flex flex-col gap-3 mt-4 border-t border-slate-200 pt-4" data-test="estimate-hourly-rate">
    <flux:input wire:model="hourlyRate" :label="__('Hourly rate ($)')" inputmode="decimal" :disabled="! $this->rateEditable" data-test="hourly-rate" />
    @if ($this->rateEditable)
        <div class="flex justify-end">
            <flux:button type="submit" size="sm" data-test="save-hourly-rate">{{ __('Save') }}</flux:button>
        </div>
    @else
        <flux:text class="text-xs">{{ __('A manager changes the hourly rate.') }}</flux:text>
    @endif
</form>
