<div x-bind:hidden="!showPicker" x-cloak
    x-data="{
        moveChoice(direction) {
            const choices = [...this.$root.querySelectorAll('input[type=search], button.quote-choice:enabled')]
                .filter(choice => choice.offsetHeight)
            const current = choices.indexOf(document.activeElement)
            if (current !== -1) choices[(current + direction + choices.length) % choices.length].focus()
        }
    }"
    x-on:keydown.right="if ($event.target.matches('button.quote-choice')) { $event.preventDefault(); moveChoice(1) }"
    x-on:keydown.left="if ($event.target.matches('button.quote-choice')) { $event.preventDefault(); moveChoice(-1) }"
    x-on:keydown.down.prevent="moveChoice(1)" x-on:keydown.up.prevent="moveChoice(-1)">
    <h2 class="quote-heading">{{ $heading }}</h2>
    <div class="quote-content space-y-4 pt-5! pb-8!" data-test="{{ $test }}">
        <div class="flex flex-wrap items-center gap-3">
            <div class="min-w-40 flex-1">
                <flux:input type="search" x-model="query" icon="magnifying-glass"
                    :placeholder="$test === 'area-template' ? __('Search existing areas') : __('Search existing line items')"
                    :aria-label="__('Search')" />
            </div>
            <button type="button" wire:loading.attr="disabled"
                class="inline-flex min-h-10 items-center gap-1 rounded border border-wall-teal px-4 text-sm font-medium text-wall-teal hover:bg-wall-teal/10 disabled:opacity-50"
                x-on:click="
                    if ($wire.{{ $binding }}) await $wire.$set('{{ $binding }}', '')
                    @if ($test === 'area-template')
                        const form = $wire.areaForm
                        if (form.shape === 'room' && !form.width && !form.length && !form.height) {
                            Object.assign(form, {width: '12', length: '15', height: '8'})
                        }
                    @endif
                    if ($el.closest('dialog')?.open) { choosing = false; query = '' }
                ">
                <flux:icon.plus variant="mini" />
                <span class="hidden xl:inline">{{ $custom }}</span><span class="xl:hidden">{{ __('Custom') }}</span>
            </button>
        </div>
        <div>
            <h3 class="mb-2 text-sm font-medium">{{ $test === 'area-template' ? __('Area') : __('Line Item') }}</h3>
            <div class="grid items-start gap-2 sm:grid-cols-2">
                @forelse ($templates as $template)
                    <button type="button" wire:key="{{ $test }}-{{ $template->id }}" wire:loading.attr="disabled"
                        x-show="$el.textContent.toLowerCase().includes(query.trim().toLowerCase())"
                        x-on:click="
                            choosing = true
                            await $wire.$set('{{ $binding }}', '{{ $template->id }}')
                            if ($el.closest('dialog')?.open) { choosing = false; query = '' }
                        " class="quote-choice">
                        {{ $template->name }}
                    </button>
                @empty
                    <p class="col-span-full py-3 text-sm text-zinc-600">{{ __('No templates available.') }}</p>
                @endforelse
                @if ($templates->isNotEmpty())
                    <p class="col-span-full py-3 text-sm text-zinc-600" x-show="query.trim() && !Array.from($el.parentElement.querySelectorAll('button')).some(row => row.textContent.toLowerCase().includes(query.trim().toLowerCase()))">{{ __('No matches found.') }}</p>
                @endif
            </div>
        </div>
    </div>
</div>
