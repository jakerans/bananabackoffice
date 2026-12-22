@use('App\Models\EstimateSurface')
@use('App\Models\EstimateArea')

@php
    $kind = match (true) {
        $target instanceof EstimateArea => 'area',
        $target instanceof EstimateSurface => 'surface',
        default => 'line-item',
    };
    $edit = match ($kind) {
        'area' => 'editArea',
        'surface' => 'editSurface',
        default => 'editLineItem',
    };
    $key = $target->scopeKey();
@endphp
<flux:dropdown position="bottom" align="end">
    <flux:button size="sm" variant="ghost" icon="ellipsis-horizontal" :aria-label="__('Actions for :name', ['name' => $target instanceof EstimateSurface ? $target->rateSnapshot()->customerName() : $target->name])" />
    <flux:menu class="estimate-action-menu">
        @if ($target->scope_status !== 'archived')
            <flux:menu.item icon="pencil" wire:click="{{ $openRoom ? 'editArea('.$room->id.', '.$target->id.')' : $edit.'('.$target->id.')' }}" data-test="edit-{{ $kind }}-{{ $target->id }}">{{ __('Edit') }}</flux:menu.item>
            @if ($kind === 'area')
                <flux:menu.item wire:click="newSurface({{ $target->id }})">{{ __('Add Substrate') }}</flux:menu.item>
                @if ($target->scope_status === 'included')
                    <flux:menu.item wire:click="newSurface({{ $target->id }}, true)">{{ __('Add Optional Substrate') }}</flux:menu.item>
                @endif
            @endif
            @if ($kind !== 'surface' || $row['area']->scope_status === 'included')
                @if ($target->scope_status !== 'included')
                    <flux:menu.item icon="arrow-up" wire:click="moveWork('included', '{{ $key }}')">{{ __('Move to Estimate') }}</flux:menu.item>
                @endif
                @if ($target->scope_status !== 'optional')
                    <flux:menu.item wire:click="moveWork('optional', '{{ $key }}')">{{ $target->scope_status === 'added' ? __('Move to Options') : __('Make Option') }}</flux:menu.item>
                @else
                    <flux:menu.item icon="plus-circle" wire:click="moveWork('added', '{{ $key }}')">{{ __('Move to Added Options') }}</flux:menu.item>
                @endif
            @endif
            <flux:menu.item icon="document-duplicate" wire:click="duplicateWork('{{ $key }}')">{{ __('Duplicate') }}</flux:menu.item>
            <flux:menu.item icon="archive-box" wire:click="moveWork('archived', '{{ $key }}')">{{ __('Archive') }}</flux:menu.item>
        @else
            <flux:menu.item wire:click="moveWork('included', '{{ $key }}')">{{ __('Move to Estimate') }}</flux:menu.item>
        @endif
        <flux:menu.separator />
        <flux:menu.item icon="trash" variant="danger" wire:click="confirmRemove('{{ $kind }}', {{ $target->id }})" data-test="remove-{{ $kind }}-{{ $target->id }}">{{ __('Delete') }}</flux:menu.item>
    </flux:menu>
</flux:dropdown>
