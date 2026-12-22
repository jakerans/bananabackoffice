@use('App\Support\Money')
@use('App\Actions\Estimates\ChangeEstimateDeposit')
@use('App\Models\Estimate')

@php
    $priceBeforeTax = $priced->subtotalCents - $priced->discountCents;
    $depositNow = $estimate->depositCentsOn($priceBeforeTax);
@endphp
<flux:modal name="estimate-settings" class="quote-dialog estimate-settings" aria-label="{{ __('Estimate Settings') }}">
    <form wire:submit="confirmEstimateSettings" data-test="estimate-settings"
        x-data="{
            section: 'general', query: '', searching: false,
            matches(key, element) {
                return this.query.trim() ? element.textContent.toLowerCase().includes(this.query.trim().toLowerCase()) : this.section === key
            }
        }"
        x-on:estimate-settings-opened.window="section = 'general'; searching = false; query = ''">
        <h2 class="quote-heading">{{ __('Estimate Settings') }}</h2>
        <div class="estimate-settings-body">
            <nav class="flex flex-wrap items-center gap-2" aria-label="{{ __('Estimate settings sections') }}">
                @foreach (['general' => __('General'), 'presentations' => __('Presentations'), 'terms' => __('Terms'), 'advanced' => __('Advanced')] as $key => $label)
                    <button type="button" x-bind:aria-pressed="section === '{{ $key }}' && !query.trim()" x-on:click="section = '{{ $key }}'; query = ''; searching = false"
                        x-on:keydown.right.prevent="$el.nextElementSibling?.focus()" x-on:keydown.left.prevent="$el.previousElementSibling?.focus()">{{ $label }}</button>
                @endforeach
                <button type="button" class="ms-auto" aria-label="{{ __('Search settings') }}" x-bind:aria-pressed="searching" x-ref="searchSettings" x-on:keydown.left.prevent="$el.previousElementSibling?.focus()"
                    x-on:click="searching = !searching; query = ''; if (searching) $nextTick(() => $refs.search.focus())">
                    <flux:icon.magnifying-glass variant="micro" />
                </button>
            </nav>
            <input type="search" x-cloak x-show="searching" x-model="query" x-ref="search" aria-label="{{ __('Search settings') }}" placeholder="{{ __('Search settings') }}"
                x-on:keydown.enter.prevent x-on:keydown.escape.stop.prevent="query = ''; searching = false; $refs.searchSettings.focus()"
                class="mt-3 w-full rounded-lg border border-slate-300 bg-white px-3 py-2">
            <section x-show="matches('general', $el)">
                <h3>{{ __('Estimate') }}</h3>
                <div class="estimate-setting-group">
                    <div><span>{{ __('Estimate Type') }}</span><span class="estimate-setting-value">{{ $shortType }}</span></div>
                    <div>
                        <span>{{ __('Estimate Template') }}</span>
                        @if ($editable)
                            <flux:dropdown position="bottom" align="end">
                                <flux:button size="sm" type="button" icon:trailing="chevron-down">
                                    <span class="max-w-44 truncate">{{ $this->savedEstimateTemplates->find($this->option->estimate_template_id)?->name ?? __('Select') }}</span>
                                </flux:button>
                                <flux:menu class="max-h-80 max-w-72 overflow-y-auto">
                                    @foreach ($this->savedEstimateTemplates as $template)
                                        <flux:menu.item wire:click="reviewEstimateTemplate('{{ $template->selection() }}')" wire:key="settings-template-{{ $template->selection() }}">{{ $template->name }}</flux:menu.item>
                                    @endforeach
                                    <flux:menu.item icon="plus" wire:click="openSaveEstimateTemplate">{{ __('Save as Template') }}</flux:menu.item>
                                </flux:menu>
                            </flux:dropdown>
                        @else
                            <span>{{ $this->option->estimate_template_id ? __('Applied') : __('None') }}</span>
                        @endif
                    </div>
                    <div>
                        <span>{{ __('Status') }}</span>
                        @include('partials.estimate-status', ['placementName' => 'settings', 'inDetails' => false])
                    </div>
                    <div>
                        <span>{{ __('Estimate Name') }}</span>
                        @if ($editable)
                            <button type="button" class="estimate-setting-value" wire:click="editOption"><span class="truncate">{{ $title }}</span><flux:icon.pencil variant="micro" /></button>
                        @else
                            <span>{{ $title }}</span>
                        @endif
                    </div>
                </div>
            </section>
            <section x-show="matches('presentations', $el)">
                <h3>{{ __('Presentations') }}</h3>
                <div class="estimate-setting-group">
                    <div>
                        <span>{{ __('Homeowner presentation') }}</span>
                        @if ($editable)
                            <button type="button" wire:click="editPresentation" class="estimate-setting-value">{{ $estimate->homeowner_presentation ? __('Custom') : __('Default') }} <flux:icon.pencil variant="micro" /></button>
                        @else
                            <span>{{ $estimate->homeowner_presentation ? __('Custom') : __('Default') }}</span>
                        @endif
                    </div>
                </div>
            </section>
            <section x-show="matches('terms', $el)">
                <h3>{{ __('Terms') }}</h3>
                <div class="estimate-setting-group flex flex-col gap-3 py-4" data-test="estimate-deposit">
                    @if ($errors->hasAny(['depositKind', 'depositValue']))
                        <span x-init="section = 'terms'; query = ''"></span>
                    @endif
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
                </div>
            </section>
            <section x-show="matches('advanced', $el)">
                <h3>{{ __('Advanced') }}</h3>
                <div class="estimate-setting-group">
                    <div>
                        <span>{{ $estimate->priceBook?->label() ?? __('No price book') }} · {{ __('prices from :date', ['date' => $estimate->priced_at->timezone(config('app.display_timezone'))->format('M j, Y g:i a')]) }}</span>
                        @if ($editable)
                            <button type="button" wire:click="openReprice" class="estimate-setting-value" data-test="reprice">{{ __('Reprice') }}</button>
                        @endif
                    </div>
                </div>
            </section>
            <p class="estimate-settings-empty mt-6 text-center">{{ __('No matching settings.') }}</p>
        </div>
        <footer class="quote-footer">
            <button type="submit" class="ms-auto" data-test="confirm-settings">{{ __('Confirm') }}</button>
        </footer>
    </form>
</flux:modal>
@include('partials.estimate-calculations')
