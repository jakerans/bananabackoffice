<flux:modal name="share-estimate" class="quote-dialog quote-share" x-on:close="if ($wire.reviewingStaff) $wire.closeStaffShare()">
    <form wire:submit="shareEstimate" data-test="staff-share">
        <h2 class="quote-heading">{{ __('Share with Staff') }}</h2>
        <div class="quote-content">
            <p class="mb-2 text-sm">{{ __('Selected users are notified and can open this document') }}</p>
            <flux:error name="shareRecipients" />
            @if ($reviewingStaff)
                <div class="quote-choices">
                    @forelse ($this->shareableStaff as $person)
                        @php($role = $person->accessGrants->first(fn ($grant) => $grant->covers($estimate->location) && $grant->allows(\App\Enums\Permission::ViewLeads))?->role)
                        <label wire:key="staff-{{ $person->id }}" class="quote-choice relative cursor-pointer has-checked:bg-wall-teal/10 has-focus-visible:ring-2 has-focus-visible:ring-wall-teal">
                            <input type="checkbox" wire:model="shareRecipients" value="{{ $person->id }}" class="peer sr-only">
                            <span class="flex min-w-0 flex-col gap-1">{{ $person->name }}<small>{{ $role?->label() }}</small></span>
                            <flux:icon.check class="ms-auto hidden size-5 peer-checked:block" />
                        </label>
                    @empty
                        <p class="col-span-full">{{ __('No other active staff can view this estimate.') }}</p>
                    @endforelse
                </div>
            @endif
        </div>
        <footer class="quote-footer">
            <button type="submit" class="substrate-confirm ms-auto" x-bind:disabled="!$wire.shareRecipients.length" data-test="share-submit">{{ __('Share') }}</button>
        </footer>
    </form>
</flux:modal>
<flux:modal name="estimate-copy" class="quote-dialog quote-share" x-on:close="manualLink = ''">
    <h2 class="quote-heading">{{ __('Copy link') }}</h2>
    <div class="quote-content">
        <div x-show="manualLink">
            <label class="block text-sm">{{ __('Select and copy this private link') }}
                <input readonly type="text" class="mt-2 block w-full rounded border border-zinc-300 p-2" x-bind:value="manualLink" x-on:focus="$el.select()" x-on:click="$el.select()">
            </label>
        </div>
        <div x-show="!manualLink">
            <p>{{ __('Send this version to the customer first. You can then copy the active link from the delivery.') }}</p>
            <flux:button type="button" class="mt-4" x-on:click="$flux.modal('estimate-copy').close()" wire:click="openEstimateEmail">{{ __('Send Estimate') }}</flux:button>
        </div>
    </div>
</flux:modal>
@foreach (['invoice' => __('Create Invoice'), 'deposit' => __('Create Deposit in QuickBooks')] as $kind => $label)
    <flux:modal :name="'estimate-'.$kind" class="quote-dialog quote-share">
        <h2 class="quote-heading">{{ $label }}</h2>
        <div class="quote-content space-y-3">
            <div class="flex justify-between gap-2"><span>{{ $customer }}</span><strong>{{ \App\Support\Money::format($priced->totalCents, showCents: true) }}</strong></div>
            <div class="flex justify-between gap-2"><span>{{ __('Deposit') }}</span><strong>{{ \App\Support\Money::format($estimate->depositCentsOn($priced->subtotalCents - $priced->discountCents), showCents: true) }}</strong></div>
            <p>{{ $kind === 'invoice'
                ? __('Invoices belong to the sold job. After acceptance, use Payments on the project to review and create the invoice.')
                : __('QuickBooks creates the deposit invoice when the customer signs an eligible estimate. Review the deposit before signing.') }}</p>
        </div>
        <footer class="quote-footer">
            <flux:modal.close><flux:button variant="ghost">{{ __('Back') }}</flux:button></flux:modal.close>
            @if ($kind === 'deposit')
                <flux:button x-on:click="$flux.modal('estimate-deposit').close()" wire:click="openEstimateSettings">{{ __('Estimate Settings') }}</flux:button>
            @else
                <flux:button :href="$preview" wire:navigate>{{ __('Preview/Accept') }}</flux:button>
            @endif
        </footer>
    </flux:modal>
@endforeach
