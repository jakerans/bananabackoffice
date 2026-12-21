@php
    $project = $estimate->proposal?->project;
    $payments = $project && auth()->user()->can('view', $project) && auth()->user()->can('recordPayments', $project)
        ? route('projects.show', $project).'#project-step-payments' : null;
@endphp
@if ($editable || $payments)
    <flux:dropdown position="bottom" align="end">
        <flux:button size="sm" icon="chevron-down" :aria-label="__('Estimate actions')" data-test="action-list" />
        <flux:menu class="estimate-action-menu" data-test="estimate-actions">
            @if ($editable)
                @if ($this->options->count() === 1)
                    <flux:menu.item icon="clipboard-document-check" :href="$preview" wire:navigate data-test="menu-preview">{{ __('Preview/Accept') }}</flux:menu.item>
                @endif
                <flux:menu.item icon="arrow-uturn-left" wire:click="openStaffShare" data-test="share-with-staff">{{ __('Share with Staff') }}</flux:menu.item>
            @endif
            @if ($payments)
                <flux:menu.item icon="calculator" :href="$payments" data-test="create-invoice">{{ __('Create Invoice') }}</flux:menu.item>
            @else
                <flux:menu.item icon="calculator" x-on:click="$flux.modal('estimate-invoice').show()" data-test="create-invoice">{{ __('Create Invoice') }}</flux:menu.item>
            @endif
            @if ($editable)
                <flux:menu.separator />
                <flux:menu.item icon="document-duplicate" wire:click="openDraftAction('duplicate')" data-test="duplicate-estimate">{{ __('Duplicate') }}</flux:menu.item>
                <flux:menu.item icon="document" wire:click="openSaveEstimateTemplate" data-test="template-action">{{ __('Save as Template') }}</flux:menu.item>
                <flux:menu.separator />
                <flux:menu.submenu icon="link" :heading="__('Copy link')">
                    @if ($this->options->count() === 1)
                        <flux:menu.item icon="document-text" x-on:click="copyDocument(await $wire.currentEstimateLink())" data-test="copy-estimate">{{ __('Estimate') }}</flux:menu.item>
                    @endif
                    <flux:menu.item icon="eye" data-url="{{ route('leads.estimate.present', [$leadId, $estimateId, 'composer' => 1]) }}"
                        x-on:click="copyDocument($el.dataset.url)" data-test="copy-preview">
                        <span>{{ __('Estimate preview') }}<small class="block font-normal text-slate-500">{{ __('no view tracking') }}</small></span>
                    </flux:menu.item>
                    <flux:menu.item icon="clipboard-document-list" data-url="{{ route('leads.estimate', [$leadId, $estimateId, 'view' => 'work-order', 'option' => $this->option->id]) }}"
                        x-on:click="copyDocument($el.dataset.url)" data-test="copy-work-order">{{ __('Work Order') }}</flux:menu.item>
                </flux:menu.submenu>
                <flux:menu.submenu icon="document-arrow-down" :heading="__('Download')">
                    @foreach (['estimate' => __('Estimate'), 'work-order' => __('Work Order')] as $document => $name)
                        <flux:menu.item icon="document-arrow-down" :href="route('leads.estimate.download', [$leadId, $estimateId, $this->option, $document])"
                            data-test="download-{{ $document }}">{{ $name }}</flux:menu.item>
                    @endforeach
                </flux:menu.submenu>
            @endif
            <flux:menu.submenu icon="arrows-right-left" :heading="__('Integrations')">
                @foreach (['invoice' => __('Create Invoice in QuickBooks'), 'deposit' => __('Create Deposit in QuickBooks')] as $kind => $label)
                    @if ($payments)
                        <flux:menu.item :href="$payments" data-test="quickbooks-{{ $kind }}">{{ $label }}</flux:menu.item>
                    @else
                        <flux:menu.item x-on:click="$flux.modal('estimate-{{ $kind }}').show()" data-test="quickbooks-{{ $kind }}">{{ $label }}</flux:menu.item>
                    @endif
                @endforeach
            </flux:menu.submenu>
            @if ($editable && $this->canRemoveDraft)
                <flux:menu.separator />
                <flux:menu.item icon="archive-box" wire:click="openDraftAction('archive')" data-test="archive-estimate">{{ __('Archive') }}</flux:menu.item>
                <flux:menu.item icon="trash" variant="danger" wire:click="openDraftAction('delete')" data-test="delete-estimate">{{ __('Delete') }}</flux:menu.item>
            @endif
            @if ($editable)
                <flux:menu.separator />
                <flux:menu.item icon="cog-6-tooth" wire:click="openEstimateSettings">{{ __('Settings') }}</flux:menu.item>
            @endif
        </flux:menu>
    </flux:dropdown>
@endif
