@php
    $slotName = $inDetails ? 'details' : 'document';
    $resultUrl = fn (string $action) => route('leads.show', ['lead' => $leadId, $action.'_estimate' => $estimateId]).'#estimates';
@endphp
<flux:dropdown :align="$inDetails ? 'start' : 'end'" position="bottom">
    <button type="button" data-test="status-{{ $slotName }}" aria-label="{{ __('Estimate status, :status', ['status' => $status]) }}"
        @class(['inline-flex items-center gap-2 rounded-lg hover:bg-slate-100 aria-expanded:bg-zinc-100',
            'mt-2 px-2 py-1 text-sm' => ! $inDetails])>
        <span class="size-2.5 rounded-full {{ $statusColor }}"></span>{{ $status }}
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
                    __('Viewed') => ['x-on:click' => 'details = true; $refs.activity.open = true; $nextTick(() => $refs.activity.firstElementChild.focus())', 'title' => __('Review activity')],
                    __('Accepted') => ['href' => $preview, 'wire:navigate' => true, 'title' => __('Preview/Accept')],
                    __('Declined') => $canReport && $estimate->proposal?->isOpen()
                        ? ['href' => $resultUrl('decline'), 'wire:navigate' => true] : [],
                    __('Invoiced') => $payments ? ['href' => $payments] : ($editable ? ['x-on:click' => "\$flux.modal('estimate-invoice').show()"] : []),
                };
            @endphp
            <flux:menu.item :attributes="new \Illuminate\View\ComponentAttributeBag($action)" :disabled="! $action"
                :class="$label === $status ? 'min-h-9 bg-slate-100' : 'min-h-9'">
                <span class="inline-flex items-center gap-2"><span class="size-2.5 rounded-full {{ $color }}"></span>{{ $label }}</span>
            </flux:menu.item>
        @endforeach
    </flux:menu>
</flux:dropdown>
