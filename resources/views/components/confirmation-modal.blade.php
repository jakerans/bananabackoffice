@props([
    'name',
    'title',
    'description',
    'action',
    'confirmLabel',
    'error' => null,
    'confirmDisabled' => false,
    'confirmVariant' => 'danger',
    'confirmTest' => 'confirmation-submit',
    'estimateDialog' => false,
])

<flux:modal :name="$name" :class="$estimateDialog ? 'quote-dialog quote-confirmation' : 'w-full min-w-0 max-w-lg max-sm:w-[calc(100%-2rem)] max-sm:p-4'" {{ $attributes }}>
    <form wire:submit="{{ $action }}" class="flex flex-col gap-5 wrap-anywhere"
        x-data x-id="['confirmation-title', 'confirmation-description']"
        x-init="
            const dialog = $el.closest('dialog')
            dialog.setAttribute('aria-labelledby', $id('confirmation-title'))
            dialog.setAttribute('aria-describedby', $id('confirmation-description'))
        ">
        @foreach ((array) $error as $errorName)
            <flux:error :name="$errorName" />
        @endforeach

        <div class="pe-9">
            <flux:heading size="lg" x-bind:id="$id('confirmation-title')">{{ $title }}</flux:heading>
            <flux:subheading x-bind:id="$id('confirmation-description')">{{ $description }}</flux:subheading>
        </div>

        {{ $slot }}

        <div class="flex flex-wrap justify-end gap-2">
            <flux:modal.close>
                <flux:button type="button" variant="ghost" autofocus>{{ __('Cancel') }}</flux:button>
            </flux:modal.close>

            <flux:button type="submit" :disabled="$confirmDisabled" :variant="$confirmVariant" class="h-auto! min-h-10 whitespace-normal! py-2" data-test="{{ $confirmTest }}">{{ $confirmLabel }}</flux:button>
        </div>
    </form>
</flux:modal>
