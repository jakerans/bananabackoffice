@inject('impersonation', \App\Support\Access\Impersonation::class)

<flux:dropdown position="bottom" align="end" class="shrink-0">
    <button type="button" class="flex size-9 shrink-0 cursor-pointer items-center justify-center rounded-full bg-banana text-sm font-bold text-ink hover:bg-cream focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-banana"
        aria-label="{{ __('Account menu for :name', ['name' => auth()->user()->name]) }}" data-test="user-menu-button">
        {{ auth()->user()->initials() }}
    </button>

    <flux:menu class="w-72 max-w-[calc(100vw-1rem)]">
        <div class="flex items-center gap-2 px-1 py-1.5 text-start text-sm">
            <flux:avatar
                :name="auth()->user()->name"
                :initials="auth()->user()->initials()"
            />
            <div class="grid min-w-0 flex-1 text-start text-sm leading-tight wrap-anywhere">
                <flux:heading>{{ auth()->user()->name }}</flux:heading>
                <flux:text>{{ auth()->user()->email }}</flux:text>
            </div>
        </div>
        <flux:menu.separator />
        <flux:menu.radio.group>
            {{-- A person's own account settings are closed while someone else is viewing Backoffice as them. --}}
            @unless ($impersonation->isActive())
                <flux:menu.item :href="route('profile.edit')" icon="user-circle" wire:navigate>
                    {{ __('My account') }}
                </flux:menu.item>
            @endunless
            {{-- A person's own pay plans and ledger, once they have any (slice 20). --}}
            @if (auth()->user()->hasPay())
                <flux:menu.item :href="route('pay')" icon="banknotes" wire:navigate data-test="my-pay">
                    {{ __('My pay') }}
                </flux:menu.item>
            @endif
            <form method="POST" action="{{ route('logout') }}" class="w-full">
                @csrf
                <flux:menu.item
                    as="button"
                    type="submit"
                    icon="arrow-right-start-on-rectangle"
                    class="w-full cursor-pointer"
                    data-test="logout-button"
                >
                    {{ __('Log out') }}
                </flux:menu.item>
            </form>
        </flux:menu.radio.group>
    </flux:menu>
</flux:dropdown>
