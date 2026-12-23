@if ($placement === 'sidebar' && $contactPage)
    <a href="{{ $contactPage }}" wire:navigate class="hover:text-wall-teal hover:underline" data-test="contact-sidebar">{{ $customer }}</a>
@elseif ($contactPage || $swapContact)
    <flux:dropdown position="bottom" align="start">
        <button type="button" x-on:click="contactTrigger = $el" data-test="contact-{{ $placement }}" class="text-start hover:text-wall-teal hover:underline">{{ $customer }}</button>
        <flux:menu class="estimate-contact-menu">
            @if ($editContact)
                <flux:menu.item icon="pencil" wire:click="openEstimateContact('edit')" data-test="edit-estimate-contact">{{ __('Edit Contact') }}</flux:menu.item>
            @elseif ($contactPage)
                <flux:menu.item icon="user" :href="$contactPage" wire:navigate>{{ __('View Contact') }}</flux:menu.item>
            @endif
            @if ($swapContact && $manageContact)
                <flux:menu.item icon="users" wire:click="openEstimateContact('pick')" data-test="pick-estimate-contact">{{ __('Swap or Create Contact') }}</flux:menu.item>
                @if ($estimate->recipient_name !== null)
                    <flux:menu.item icon="arrow-uturn-left" wire:click="openEstimateContact('original')" data-test="original-estimate-contact">{{ __('Use Original Recipient') }}</flux:menu.item>
                @endif
            @elseif ($swapContact)
                <flux:menu.item icon="users" :href="route('leads.customer', $leadId)" wire:navigate>{{ __('Swap or Create Contact') }}</flux:menu.item>
            @endif
        </flux:menu>
    </flux:dropdown>
@else
    {{ $customer }}
@endif
