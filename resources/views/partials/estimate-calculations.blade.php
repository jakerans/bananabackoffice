@use('App\Support\Money')
@use('App\Support\Pricing\Decimal')
@use('App\Support\Projects\EstimateWorkOrder')

@php($totalHours = $priced->hours + $priced->prepHours)
<flux:modal name="estimate-calculations" class="quote-dialog estimate-calculations" aria-label="{{ __('Calculations') }}">
    <form wire:submit="saveCalculations" data-test="option-total" x-data="{ draftTotal: true }"
        x-on:estimate-calculations-opened.window="draftTotal = showTotal"
        x-on:estimate-calculations-saved.window="showTotal = draftTotal">
        <h2 class="quote-heading">{{ __('Calculations') }}</h2>
        <div class="estimate-calculations-body">
            <label class="estimate-rate" data-test="estimate-hourly-rate">
                {{ __('Hourly Rate ($)') }}
                <input type="text" wire:model="hourlyRate" inputmode="decimal" @disabled(! $this->rateEditable)
                    @if (! $this->rateEditable) title="{{ __('A manager changes the hourly rate.') }}" @endif data-test="hourly-rate">
            </label>
            <flux:error name="hourlyRate" />
            <details>
                <summary>{{ __('Subtotal') }}<strong>{{ number_format($priced->subtotalCents / 100, 2) }}</strong></summary>
                <dl>
                    <dt>{{ __('Hours') }}</dt><dd>{{ $priced->hours }}@if ($priced->prepHours > 0) + {{ $priced->prepHours }} {{ __('prep') }}@endif</dd>
                    <dt>{{ __('Labor') }}</dt><dd>{{ Money::format($priced->workCents) }}</dd>
                    <dt>{{ __('Paint') }}</dt><dd>{{ Money::format($priced->materialsCents) }}</dd>
                    <dt>{{ __('Line items') }}</dt><dd>{{ Money::format($priced->lineItemsCents) }}</dd>
                </dl>
            </details>
            <details @if ($errors->has('discountIds')) open @endif>
                <summary>{{ __('Discount') }}<strong>{{ number_format($priced->discountCents / 100, 2) }}</strong></summary>
                <div class="flex flex-col gap-3 py-2" data-test="estimate-discounts">
                    @foreach ($priced->discounts as $given)
                        <p>{{ $given['discount']->name }} · −{{ Money::format($given['cents']) }}</p>
                    @endforeach
                    @forelse ($this->bookDiscounts as $discount)
                        <flux:checkbox wire:model="discountIds" :value="(string) $discount->id" :label="$discount->is_active ? $discount->name : __(':name (retired)', ['name' => $discount->name])" :disabled="! $editable" wire:key="discount-{{ $discount->id }}" />
                    @empty
                        <flux:text class="text-sm">{{ __('No named discounts in this price book.') }}</flux:text>
                    @endforelse
                    <flux:error name="discountIds" />
                </div>
            </details>
            <details @if ($errors->hasAny(['taxRateId', 'quickBooksTax'])) open @endif>
                <summary>{{ __('Tax') }}<strong>{{ number_format($priced->taxCents / 100, 2) }}</strong></summary>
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
                                <flux:button type="button" size="sm" icon="arrow-path" wire:click="refreshCalculationTax" data-test="fetch-quickbooks-tax">{{ $estimate->taxIsFromQuickBooks() ? __('Check with QuickBooks again') : __('Get tax from QuickBooks') }}</flux:button>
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
            </details>
            <details class="estimate-calculated-total">
                <summary>{{ __('Total') }}<strong data-test="option-total-amount">{{ number_format($priced->totalCents / 100, 2) }}</strong></summary>
                <dl>
                    <dt>{{ __('Before tax') }}</dt><dd>{{ Money::format($priceBeforeTax, true) }}</dd>
                    <dt>{{ __('Tax') }}</dt><dd>{{ Money::format($priced->taxCents, true) }}</dd>
                    <dt>{{ __('Deposit') }}</dt><dd>{{ Money::format($depositNow, true) }}</dd>
                    @if ($priced->optionalCents)
                        <dt>{{ __('Optional work excluded') }}</dt><dd>{{ Money::format($priced->optionalCents, true) }}</dd>
                    @endif
                </dl>
            </details>
            <div class="estimate-stats">
                <div>{{ __('Total Hours') }}<strong>{{ EstimateWorkOrder::quantity($totalHours) }}</strong></div>
                <div title="{{ __('Price after discounts and before tax, divided by total hours') }}">{{ __('Sales Rate') }}<strong>{{ $totalHours > 0 ? Money::format((int) round($priceBeforeTax / $totalHours), true).'/hr' : '—' }}</strong></div>
            </div>
            <label class="flex items-center gap-2" title="{{ __('Show the total in this editor') }}">
                <input type="checkbox" x-model="draftTotal" class="size-4 accent-wall-teal"> {{ __('Show Total') }}
            </label>
        </div>
        <footer class="quote-footer">
            <flux:modal.close><button type="button">{{ __('Cancel') }}</button></flux:modal.close>
            <button type="submit" data-test="save-calculations">{{ __('Save') }}</button>
        </footer>
    </form>
</flux:modal>
