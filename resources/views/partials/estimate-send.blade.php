@use('App\Support\Attachments\EstimateMedia')
@use('App\Actions\Agreements\EmailAgreementCopy')
<flux:modal name="send-estimate" class="quote-dialog quote-send" :closable="false" aria-label="{{ __('Send Estimate') }}">
    @if ($emailReview)
        @php
            $from = auth()->user();
            $address = $emailReview['address'];
            $files = EstimateMedia::customer($this->option);
            $paused = ! config('mail.customers.enabled') || ! EmailAgreementCopy::mayEmail($address);
        @endphp
        <form wire:key="composer-{{ $emailReview['id'] }}" wire:submit="sendEstimate" data-test="estimate-composer">
            <header class="flex min-h-14 items-center justify-between border-b border-slate-200 px-4">
                <h2 class="flex items-center gap-2.5 text-lg font-medium"><flux:icon.paper-airplane class="size-5" /> {{ __('Send Estimate') }}</h2>
                <flux:modal.close>
                    <button type="button" class="grid size-8 place-items-center rounded hover:bg-slate-100" aria-label="{{ __('Close') }}"><flux:icon.x-mark variant="micro" /></button>
                </flux:modal.close>
            </header>
            <div class="px-4 pb-4">
                <div class="flex min-h-[60px] items-center gap-2 px-3.5">
                    <span class="text-slate-500">{{ __('From') }}</span>
                    <span class="grid size-6 shrink-0 place-items-center rounded-full bg-[#487cca] text-xs font-medium text-white">{{ $from->initials() }}</span>
                    <span>{{ $from->name }}</span>
                </div>
                <div class="rounded-xl border border-(--quote-border) shadow-xs">
                    <div class="flex min-h-[45px] items-center gap-3 border-b border-slate-200 px-3.5 py-2">
                        <span class="text-slate-500">{{ __('To') }}</span>
                        @if ($swapContact && $manageContact)
                            <button type="button" data-test="choose-email-recipient" aria-haspopup="dialog" aria-label="{{ __('Select a Contact') }}"
                                x-on:click="contactTrigger = $el" wire:click="chooseEmailRecipient"
                                class="flex min-h-8 min-w-0 flex-1 items-center gap-2 rounded-md bg-slate-100 px-2 py-1 text-start hover:text-blue-700">
                                <span data-test="email-recipient" class="min-w-0 wrap-anywhere">{{ $address ?: __('Select') }}</span>
                                <flux:icon.chevron-down variant="micro" class="ms-auto shrink-0 text-slate-500" />
                            </button>
                        @elseif ($address !== '')
                            <span data-test="email-recipient" class="min-w-0 rounded-md bg-slate-100 px-2 py-1 wrap-anywhere">{{ $address }}</span>
                        @elseif ($estimate->recipient_name !== null)
                            <span>{{ $editContact ? __('Use Edit Contact under Prepared for to add an email address.') : __('The estimate recipient has no email address.') }}</span>
                        @else
                            <a href="{{ route('leads.show', $estimate->lead_id) }}" class="text-blue-700 underline">{{ __('Add an email address on the lead') }}</a>
                        @endif
                    </div>
                    <input type="text" aria-label="{{ __('Subject') }}" wire:model="estimateSubject" data-test="email-subject"
                        x-on:keydown.enter.prevent required maxlength="180" class="h-11 w-full border-0 bg-transparent px-3.5 text-sm focus:outline-blue-600" />
                    <flux:error name="estimateSubject" />
                    <x-estimate-rich-text wire:model="estimateMessage" :label="__('Message')" :compact="true">
                        <x-slot:toolbar>
                            <flux:dropdown position="right" align="center">
                                <button type="button" x-on:mousedown.prevent class="estimate-editor-command font-mono font-semibold" title="{{ __('Insert Placeholder') }}" aria-label="{{ __('Insert Placeholder') }}" data-test="insert-placeholder">{ }</button>
                                <flux:menu class="estimate-placeholders">
                                    @foreach ($this->emailPlaceholders as $label => $value)
                                        <flux:menu.item x-on:click="insert($el.dataset.placeholder)" data-placeholder="{{ $value }}" data-test="email-placeholder-{{ $loop->index }}" wire:key="email-{{ $loop->index }}">
                                            <span class="block min-w-0">{{ __($label) }}<span class="block whitespace-pre-line text-sm text-slate-500 wrap-anywhere">{{ $value }}</span></span>
                                        </flux:menu.item>
                                    @endforeach
                                </flux:menu>
                            </flux:dropdown>
                        </x-slot:toolbar>
                    </x-estimate-rich-text>
                </div>
                @if ($files->isNotEmpty())
                    <section class="mt-3 rounded-xl border border-(--quote-border) px-3.5 py-3">
                        <h3 class="font-medium">{{ __('Attachments') }}</h3>
                        @foreach ($files as $file)
                            <div wire:key="mail-file-{{ $file->id }}" class="mt-2 flex items-center gap-2 text-sm">
                                <flux:icon.paper-clip variant="micro" />
                                <span class="min-w-0 wrap-anywhere">
                                    {{ $file->displayName() }}
                                    @if (filled($file->estimate_title))
                                        <span class="block text-xs text-slate-500">{{ $file->original_name }}</span>
                                    @endif
                                    @if (filled($file->estimate_description))
                                        <span class="block whitespace-pre-line text-slate-600">{{ $file->estimate_description }}</span>
                                    @endif
                                </span>
                                <span class="ms-auto shrink-0 text-slate-500">{{ $file->size() }}</span>
                            </div>
                        @endforeach
                    </section>
                @endif
                <div class="mt-4 flex flex-wrap justify-between gap-2 px-3.5 text-sm text-slate-600">
                    <span>{{ __('Private link to Estimate #:number · 30 days', ['number' => $estimate->id]) }}</span>
                    <span class="font-medium tabular-nums">{{ __('Total') }} {{ \App\Support\Money::format($priced->totalCents, true) }}</span>
                </div>
                @if ($address === '' && $swapContact && $manageContact)
                    <p class="mt-3 px-3.5 text-sm text-amber-800">{{ __('Select a contact with an email address to send this estimate.') }}</p>
                @elseif ($paused && $address !== '')
                    <p class="mt-3 px-3.5 text-sm text-amber-800">{{ ! config('mail.customers.enabled') ? __('Customer email is switched off.') : __('This server only emails approved test domains.') }}</p>
                @endif
                @if ($notice = $this->emailVisitNotice)
                    <p class="mt-3 rounded-lg bg-amber-50 px-3.5 py-2 text-sm text-amber-900" data-test="send-visit-notice">{{ $notice['detail'] }}</p>
                @endif
                <flux:error name="delivery" />
            </div>
            <div class="quote-footer">
                <flux:modal.close><button type="button" class="min-h-9 rounded px-1 font-medium text-slate-600 hover:underline" autofocus>{{ __('Cancel') }}</button></flux:modal.close>
                <div class="flex flex-wrap justify-end gap-2">
                    <flux:modal.trigger name="email-estimate-preview">
                        <button type="button" class="min-h-9 rounded bg-slate-100 px-3 font-medium hover:bg-slate-200" data-test="email-preview">{{ __('Preview') }}</button>
                    </flux:modal.trigger>
                    <button type="submit" wire:loading.attr="disabled" @disabled($address === '' || $paused || $priced->totalCents <= 0)
                        class="inline-flex min-h-9 items-center gap-2 rounded bg-[#0969ed] px-3 font-medium text-white hover:bg-blue-700 disabled:cursor-not-allowed disabled:opacity-50" data-test="send-estimate">
                        <flux:icon.paper-airplane class="size-4" /> {{ __('Send Estimate') }}
                    </button>
                </div>
            </div>
        </form>
    @endif
</flux:modal>

<flux:modal name="email-estimate-preview" class="quote-email-preview" :closable="false" x-data="{ opened: false }" x-on:close="opened = false"
    aria-label="{{ __('Preview') }}">
    <div class="flex h-dvh flex-col" x-init="new MutationObserver(() => opened = $el.closest('dialog').open).observe($el.closest('dialog'), { attributes: true, attributeFilter: ['open'] })">
        <template x-if="opened">
            <iframe class="w-full flex-1" title="{{ __('Customer estimate') }}" src="{{ route('leads.estimate.present', [$leadId, $estimateId, 'appointment' => $visitId, 'composer' => 1]) }}"></iframe>
        </template>
        <flux:modal.close>
            <button type="button" class="m-3 inline-flex items-center gap-2 rounded bg-slate-800 px-3 py-2 font-medium text-white" data-test="exit-email-preview" autofocus>
                <flux:icon.arrow-left variant="micro" /> {{ __('Exit Preview') }}
            </button>
        </flux:modal.close>
    </div>
</flux:modal>
