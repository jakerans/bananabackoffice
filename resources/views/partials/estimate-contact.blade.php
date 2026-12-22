@if ($contactPage || $swapContact)
    <flux:dropdown position="bottom" align="start">
        <button type="button" data-test="contact-{{ $placement }}" class="text-start hover:text-blue-700 hover:underline">{{ $customer }}</button>
        <flux:menu>
            @if ($editContact)
                <flux:menu.item icon="pencil" :href="route('customers.show', ['account' => $account, 'lead' => $leadId, 'edit_contact' => $estimate->lead->contact_id])" wire:navigate>{{ __('Edit Contact') }}</flux:menu.item>
            @elseif ($contactPage)
                <flux:menu.item icon="user" :href="$contactPage" wire:navigate>{{ __('View Contact') }}</flux:menu.item>
            @endif
            @if ($swapContact)
                <flux:menu.item icon="users" :href="route('leads.customer', $leadId)" wire:navigate>{{ __('Swap or Create Contact') }}</flux:menu.item>
            @endif
        </flux:menu>
    </flux:dropdown>
@else
    {{ $customer }}
@endif
