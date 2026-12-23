@php
    $slotName = $placementName ?? ($inDetails ? 'details' : 'document');
    $resultUrl = fn (string $action) => route('leads.show', ['lead' => $leadId, $action.'_estimate' => $estimateId]).'#estimates';
@endphp
<flux:dropdown :align="$slotName === 'details' ? 'start' : 'end'" position="bottom">
    <button type="button" data-test="status-{{ $slotName }}" aria-label="{{ __('Estimate status, :status', ['status' => $status]) }}"
        @class(['inline-flex items-center gap-2 rounded-lg hover:bg-slate-100 aria-expanded:bg-zinc-100',
            'estimate-setting-value' => $slotName === 'settings',
            'mt-2 px-2 py-1 text-sm' => $slotName === 'document',
            'bg-green-100 text-green-800' => $slotName === 'document' && $status === __('Accepted'),
            'bg-red-50 text-red-800' => $slotName === 'document' && $status === __('Declined')])>
        <span class="size-2.5 rounded-full {{ $statusColor }}"></span>{{ $status }}
        @if ($slotName === 'settings') <flux:icon.chevron-down variant="micro" /> @endif
    </button>
    <flux:menu class="w-[200px]" data-test="status-menu-{{ $slotName }}">
        @foreach ($statusColors as $label => $color)
            @php
                $action = match ($label) {
                    __('Draft') => $editable && $status !== __('Draft')
                        ? ['wire:click' => "openDraftAction('duplicate')", 'title' => __('Duplicate as a draft')] : [],
                    __('Sent') => $editable && $this->options->count() === 1
                        ? ['wire:click' => 'openEstimateEmail', 'title' => __('Review email')] : [],
                    __('On Hold') => match (true) {
                        ! $canReport => [],
                        $estimate->proposal !== null => ['href' => $resultUrl('hold'), 'wire:navigate' => true],
                        $canPresent => ['href' => $resultUrl('present'), 'wire:navigate' => true],
                        default => ['x-on:click' => "\$flux.modal('estimate-hold').show()"],
                    },
                    __('Viewed') => [
                        'x-on:click' => $slotName === 'settings'
                            ? "\$flux.modal('estimate-activity').show()"
                            : 'details = true; $refs.activity.open = true; $nextTick(() => $refs.activity.firstElementChild.focus())',
                        'title' => __('Review activity'),
                    ],
                    __('Accepted') => ['href' => $preview, 'wire:navigate' => true, 'title' => $estimate->isSettled() ? __('Preview') : __('Preview/Accept')],
                    __('Declined') => $canReport && $estimate->proposal?->isOpen()
                        ? ['href' => $resultUrl('decline'), 'wire:navigate' => true] : [],
                    __('Invoiced') => $payments ? ['href' => $payments] : ($editable ? ['x-on:click' => "\$flux.modal('estimate-invoice').show()"] : []),
                };
                $attributesForStatus = $action;
                if ($label === $status) {
                    $attributesForStatus['aria-current'] = 'true';
                }
                if (! $action) {
                    $attributesForStatus['title'] = $label === $status ? __('Current status') : match ($label) {
                        __('Declined') => __('Requires an open estimate and permission to record a sales result.'),
                        __('On Hold') => __('Requires permission to record a sales result.'),
                        __('Sent') => __('Requires an editable estimate with a single option.'),
                        __('Invoiced') => __('No invoice is available for this estimate.'),
                        default => __('This estimate cannot be duplicated.'),
                    };
                }
            @endphp
            <flux:menu.item :attributes="new \Illuminate\View\ComponentAttributeBag($attributesForStatus)" :disabled="! $action"
                :class="$label === $status ? 'min-h-9 bg-slate-100' : 'min-h-9'">
                <span class="inline-flex items-center gap-2"><span class="size-2.5 rounded-full {{ $color }}"></span>{{ $label }}</span>
                @if ($label === $status)
                    <flux:icon.check class="ms-auto" variant="micro" />
                @endif
            </flux:menu.item>
        @endforeach
    </flux:menu>
</flux:dropdown>
