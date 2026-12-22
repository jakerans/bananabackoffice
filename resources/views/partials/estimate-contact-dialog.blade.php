@use('App\Enums\ContactRole')

@php
    $mode = $contactReview['mode'] ?? '';
@endphp
<flux:modal name="estimate-contact" class="quote-dialog quote-contact-dialog" aria-labelledby="contact-title"
    x-on:close="if ($wire.contactReview) $wire.closeEstimateContact(); contactTrigger?.focus({ preventScroll: true })">
    @if ($mode)
        @php
            $selecting = $mode === 'pick';
            $confirming = in_array($mode, ['swap', 'original'], true);
            $heading = match ($mode) {
                'edit' => __('Edit Contact'), 'create' => __('Create New Contact'),
                'pick' => __('Select a Contact'), 'address' => __('Edit Job Address'),
                'original' => __('Use Original Recipient'), default => __('Swap Contact'),
            };
        @endphp
        <form wire:key="contact-mode-{{ $mode }}" @class(['flex min-h-0 flex-col', 'recipient-choices' => $selecting && $contactFromEmail]) data-test="estimate-contact-{{ $mode }}"
            @if ($selecting) x-on:submit.prevent @else wire:submit="saveEstimateContact" @endif
            x-data x-init="$nextTick(() => $el.querySelector('[autofocus]')?.focus())">
            <h2 class="quote-heading" id="contact-title">{{ $heading }}</h2>
            <div class="quote-content space-y-5 p-4!">
                @if ($contactFromEmail && ! $selecting)
                    <p class="rounded bg-amber-50 px-3 py-2 text-sm text-amber-950">{{ __('Changing the recipient resets your subject and message. Review the new draft before sending.') }}</p>
                @endif
                @foreach (['contactReview', 'contact', 'account', 'property', 'addressLine1', 'sameAddress', 'contactFirstName', 'contactRoles'] as $error)
                    <flux:error :name="$error" />
                @endforeach
                @if ($selecting)
                    <div class="flex items-end gap-4">
                        <div class="relative min-w-0 flex-1">
                            <flux:input type="search" wire:model.live.debounce.200ms="contactQuery" :loading="false" :label="__('Contact')" :placeholder="$contactFromEmail ? __('Search') : __('Search existing contacts')" icon="magnifying-glass" autofocus maxlength="255" data-test="estimate-contact-query"
                                x-on:keydown.down.prevent="$el.closest('form').querySelector('[data-test=estimate-contact-results] button')?.focus()" />
                            @if (! $contactFromEmail && filled($contactQuery))
                                <span class="contact-count pointer-events-none absolute end-3 bottom-0 hidden h-10 items-center text-sm text-slate-600 sm:flex" aria-hidden="true">
                                    {{ trans_choice('{0} No matches|{1} 1 result|[2,*] :count results', count($this->matchingEstimateContacts)) }}
                                </span>
                            @endif
                        </div>
                        <flux:button type="button" class="rounded! border-blue-600! text-blue-600!" icon="plus" wire:click="openEstimateContact('create')" data-test="estimate-new-contact"
                            :aria-label="__('New account contact')" :title="__('Create a contact on this account')">{{ __('New') }}</flux:button>
                    </div>
                    @if ($contactFromEmail || filled($contactQuery))
                        <div aria-live="polite" data-test="estimate-contact-results"
                            x-on:keydown.down.prevent="$event.target.nextElementSibling?.focus()"
                            x-on:keydown.up.prevent="($event.target.previousElementSibling?.matches('button') ? $event.target.previousElementSibling : $el.closest('form').querySelector('input'))?.focus()">
                            @if ($contactFromEmail && ! $this->matchingEstimateContacts)
                                <p class="text-center text-sm text-slate-500">{{ __('No options') }}</p>
                            @else
                                <p @class(['mb-2 text-sm text-slate-500', 'sr-only' => $contactFromEmail, 'sm:sr-only' => ! $contactFromEmail])>{{ trans_choice('{0} No matches on this account|{1} 1 result|[2,*] :count results', count($this->matchingEstimateContacts)) }}</p>
                            @endif
                            @foreach ($this->matchingEstimateContacts as $person)
                                <button type="button" wire:key="contact-result-{{ $person['id'] }}" class="flex w-full flex-wrap justify-between gap-2 border-t border-slate-200 px-2 py-3 text-start hover:bg-slate-50"
                                    wire:click="openEstimateContact('swap', {{ $person['id'] }})">
                                    <span class="min-w-0 font-medium wrap-anywhere">{{ $person['name'] }}</span>
                                    <span class="min-w-0 text-slate-500 wrap-anywhere">{{ $person['email'] }}</span>
                                </button>
                            @endforeach
                        </div>
                    @endif
                @elseif ($confirming)
                    @php
                        $name = $mode === 'swap' ? $contactReview['name'] : $estimate->lead->displayName();
                        $email = $mode === 'swap' ? $contactReview['email'] : $estimate->lead->inquiry_email;
                    @endphp
                    <p>{{ __('Use this recipient for this estimate and its agreement?') }}</p>
                    <div class="rounded-lg bg-slate-50 p-4">
                        <strong>{{ $name }}</strong>
                        <p>{{ $email ?: __('No email address. Email delivery will be unavailable.') }}</p>
                    </div>
                    <p>{{ __('The previous invitation will close. Send a new link when ready. The original inquiry stays unchanged.') }}</p>
                @elseif ($mode === 'address')
                    <flux:input wire:model="contactForm.label" :label="__('Identifier')" maxlength="100" autofocus />
                    <div class="grid gap-4 sm:grid-cols-[2fr_1fr]">
                        <flux:input wire:model="contactForm.street" :label="__('Address')" :placeholder="__('Enter address')" maxlength="255" required data-test="estimate-address-street" />
                        <flux:input wire:model="contactForm.unit" :label="__('Unit')" maxlength="255" />
                    </div>
                    <div class="grid gap-4 sm:grid-cols-3">
                        <flux:input wire:model="contactForm.city" :label="__('City')" :placeholder="__('Enter city')" maxlength="255" />
                        <flux:input wire:model="contactForm.state" :label="__('State / Province')" :placeholder="__('Enter state / province')" maxlength="100" />
                        <flux:input wire:model="contactForm.postal" :label="__('Zip / Postal')" :placeholder="__('Enter ZIP / postal code')" maxlength="20" />
                    </div>
                    <div>
                        <flux:button type="button" wire:click="useInquiryAddress" :disabled="blank($estimate->lead->inquiry_address)" class="rounded! border-blue-600! text-blue-600!" data-test="copy-inquiry-address">{{ __('Use Inquiry Address') }}</flux:button>
                        <p class="mt-2 text-sm text-slate-600">{{ $estimate->lead->inquiry_address ?: __('The original inquiry has no address. Enter the job address above.') }}</p>
                    </div>
                    <p class="text-sm text-slate-600">{{ __('This updates the shared property wherever it is used. Changing the address closes the current invitation.') }}</p>
                @else
                    <div class="grid gap-x-4 gap-y-5 sm:grid-cols-2">
                        <flux:input wire:model="contactForm.first_name" :label="__('First Name')" maxlength="255" autofocus data-test="estimate-contact-first" />
                        <flux:input wire:model="contactForm.last_name" :label="__('Last Name')" maxlength="255" />
                        <flux:input type="tel" wire:model="contactForm.phone" :label="__('Phone')" maxlength="50" />
                        <flux:input type="tel" wire:model="contactForm.alternate_phone" :label="__('Alternate Phone')" maxlength="50" />
                        <flux:input type="email" wire:model="contactForm.email" :label="__('Email')" :placeholder="__('Email Address')" maxlength="255" data-test="estimate-contact-email" />
                        @if ($mode === 'create')
                            <flux:select wire:model="contactForm.role" :label="__('Relationship to customer')" required>
                                <option value="">{{ __('Choose a role') }}</option>
                                @foreach (ContactRole::cases() as $role)
                                    <option value="{{ $role->value }}">{{ $role->label() }}</option>
                                @endforeach
                            </flux:select>
                        @endif
                    </div>
                    @if ($mode === 'edit')
                        <p class="text-sm text-slate-600">{{ __('Changes update this person’s contact information wherever they’re used in Backoffice.') }}</p>
                    @endif
                    @if ($swapContact)
                        <div class="space-y-2 rounded-lg bg-slate-50 p-4">
                            <p class="text-sm">{{ __('Current recipient') }} · {{ $estimate->recipientName() }} · {{ $estimate->recipientEmail() ?: __('No email') }}</p>
                            <flux:checkbox wire:model="useContactRecipient" :label="__('Use this name and email for this estimate and its agreement')" data-test="use-contact-recipient" />
                            <p class="text-sm text-slate-600">{{ __('Changing the recipient closes the previous link. Send a new invitation when ready. The original inquiry stays unchanged.') }}</p>
                        </div>
                    @endif
                @endif
            </div>
            @unless ($selecting)
                <footer class="quote-footer">
                    <button type="button" wire:click="closeEstimateContact" class="min-h-10 px-2" @if ($confirming) autofocus @endif data-test="cancel-contact">{{ __('Cancel') }}</button>
                    <flux:button type="submit" variant="primary" wire:loading.attr="disabled" data-test="save-estimate-contact">{{ __('Confirm') }}</flux:button>
                </footer>
            @endunless
        </form>
    @endif
</flux:modal>
