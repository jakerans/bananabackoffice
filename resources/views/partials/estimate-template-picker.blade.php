<div x-show="showPicker" x-cloak class="space-y-4">
    <flux:heading size="lg">{{ $heading }}</flux:heading>
    <flux:input type="search" x-model="query" icon="magnifying-glass" :placeholder="__('Search')" :aria-label="__('Search')" />
    <div class="max-h-[50dvh] divide-y divide-slate-200 overflow-y-auto rounded-lg border border-slate-200 text-sm dark:divide-zinc-700 dark:border-zinc-700" data-test="{{ $test }}">
        <button type="button" wire:loading.attr="disabled" class="flex w-full items-center gap-2 p-3 text-left font-semibold hover:bg-slate-50 dark:hover:bg-zinc-700"
                x-on:click="
                    if ($wire.{{ $binding }}) await $wire.$set('{{ $binding }}', '')
                    if ($el.closest('dialog')?.open) { choosing = false; query = '' }
                ">
            <flux:icon.plus variant="mini" /> {{ $custom }}
        </button>
        @foreach ($templates as $template)
            <button type="button" wire:key="{{ $test }}-{{ $template->id }}" wire:loading.attr="disabled"
                    x-show="$el.textContent.toLowerCase().includes(query.trim().toLowerCase())"
                    x-on:click="
                        choosing = true
                        await $wire.$set('{{ $binding }}', '{{ $template->id }}')
                        if ($el.closest('dialog')?.open) { choosing = false; query = '' }
                    "
                    class="flex w-full items-center justify-between gap-2 p-3 text-left hover:bg-slate-50 disabled:opacity-50 dark:hover:bg-zinc-700">
                {{ $template->name }}
                <flux:icon.chevron-right class="text-slate-400" variant="micro" />
            </button>
        @endforeach
    </div>
    <flux:modal.close><flux:button type="button" variant="ghost">{{ __('Cancel') }}</flux:button></flux:modal.close>
</div>
