<div class="relative min-w-0" wire:key="estimate-filter-{{ $field }}"
    x-data="{
        open: false, term: '', choices: @js($choices), pinned: [],
        get current() {
            const raw = $wire.filters.{{ $field }};
            return !raw || raw === 'all' || raw === 'mine' ? [] : raw.split(',');
        },
        get visibleKeys() {
            return Object.keys(this.choices)
                .filter(k => this.choices[k].toLowerCase().includes(this.term.toLowerCase().trim()))
                .sort((a, b) => Number(this.pinned.includes(b)) - Number(this.pinned.includes(a)));
        },
        get all() {
            return this.visibleKeys.length > 0 && this.visibleKeys.every(k => this.current.includes(k));
        },
        set(keys) {
            $wire.filters.{{ $field }} = keys.join(',') || '{{ $field === 'status' ? 'all' : '' }}';
        },
        toggle(key) {
            if ('{{ $field }}' === 'archived') {
                this.set([key]);
                this.close();
                return;
            }
            this.set(this.current.includes(key) ? this.current.filter(k => k !== key) : [...this.current, key]);
        },
        toggleAll() {
            this.set(this.all ? this.current.filter(k => !this.visibleKeys.includes(k)) : [...new Set([...this.current, ...this.visibleKeys])]);
        },
        close() {
            this.open = false;
            this.term = '';
            this.$refs.picker.focus({ preventScroll: true });
        },
        show(keyboard = true) {
            if (this.open) return this.close();
            this.pinned = '{{ $field }}' === 'archived' ? [] : [...this.current];
            this.open = true;
            this.$nextTick(() => requestAnimationFrame(() => {
                if (!this.open) return;
                this.$refs.choices.scrollTop = 0;
                const target = this.$refs.query ?? (keyboard ? this.$refs.choices.querySelector('button:not(:disabled)') : null);
                target?.focus({ preventScroll: true });
            }));
        },
        move(event, direction) {
            const buttons = [...this.$refs.list.querySelectorAll('button')].filter(el => el.offsetHeight && !el.disabled);
            const index = event.target === this.$refs.query && direction < 0 ? 0 : buttons.indexOf(event.target);
            buttons[(index + direction + buttons.length) % buttons.length]?.focus();
        }
    }"
    x-on:click.outside="open = false; term = ''"
    x-on:focusout="if ($event.relatedTarget && !$el.contains($event.relatedTarget)) { open = false; term = '' }"
    x-on:keydown.escape="if (open) { $event.preventDefault(); $event.stopPropagation(); close() }"
    x-on:keydown.down.prevent="open ? move($event, 1) : show()"
    x-on:keydown.up.prevent="open ? move($event, -1) : show()">
    <label for="estimate-filter-{{ $field }}" class="mb-1 block">{{ $label }}</label>
    <button type="button" x-ref="picker" id="estimate-filter-{{ $field }}" data-test="filter-{{ $field }}"
        class="flex h-[38px] w-full items-center justify-between gap-2 rounded border border-(--quote-border) px-2 text-start text-base aria-expanded:border-(--quote-blue) aria-expanded:ring-1 aria-expanded:ring-(--quote-blue)"
        x-bind:aria-expanded="open" x-on:click="show($event.detail === 0)" aria-controls="filter-choices-{{ $field }}">
        <span class="truncate" x-bind:class="current.length ? '' : 'text-zinc-600'"
            x-text="current.map(k => choices[k]).join(', ') || @js($placeholder)"></span>
        <flux:icon.chevron-down variant="micro" class="shrink-0 text-zinc-400" x-bind:class="{ 'rotate-180': open }" />
    </button>
    <div x-cloak x-show="open" x-ref="list" id="filter-choices-{{ $field }}" role="group" aria-label="{{ $label }}"
        class="absolute start-0 top-full z-30 flex max-h-[min(434px,60dvh)] w-[97%] flex-col rounded border border-zinc-200 bg-white py-2 text-base shadow-md">
        @if (isset($query))
            <div class="mx-4 mt-3 mb-2 flex shrink-0 items-center gap-3 rounded border border-(--quote-border) px-2 focus-within:border-(--quote-blue) focus-within:ring-1 focus-within:ring-(--quote-blue)">
                <flux:icon.magnifying-glass variant="mini" class="shrink-0 text-zinc-400" />
                <input x-model="term" type="search" x-ref="query" aria-label="{{ $query }}" placeholder="{{ $query }}"
                       class="h-9 w-full min-w-0 outline-none placeholder:text-zinc-600" x-on:keydown.enter.prevent="if (visibleKeys.length) toggle(visibleKeys[0])">
            </div>
        @endif
        <div x-ref="choices" class="min-h-0 max-h-[302px] overflow-auto overscroll-contain [scrollbar-gutter:stable] [scrollbar-width:thin]">
            @if ($field !== 'archived')
                <button type="button" class="flex min-h-[43px] w-full items-center justify-between px-3 font-semibold hover:bg-zinc-100"
                    x-bind:disabled="!visibleKeys.length" x-on:click="toggleAll()" x-bind:aria-pressed="all" data-test="all-{{ $field }}">
                    {{ __('Select All') }}
                    <flux:icon.check-circle x-show="all" variant="mini" />
                    <span x-show="!all" class="me-0.5 size-4 rounded-full border-2 border-zinc-600"></span>
                </button>
            @endif
            <template x-for="key in visibleKeys" x-bind:key="key">
                <button type="button" class="flex min-h-[43px] w-full items-center justify-between gap-2 px-3 text-start hover:bg-zinc-100 aria-pressed:bg-zinc-100"
                    x-on:click="toggle(key)" x-bind:data-test="'filter-{{ $field }}-' + key" x-bind:aria-pressed="current.includes(key)">
                    <span class="truncate" x-text="choices[key]"></span>
                    @if ($field !== 'archived')
                        <flux:icon.check-circle x-show="current.includes(key)" class="shrink-0" variant="mini" />
                        <span x-show="!current.includes(key)" class="me-0.5 size-4 shrink-0 rounded-full border-2 border-zinc-600"></span>
                    @endif
                </button>
            </template>
            <p class="p-3 text-sm text-(--quote-muted)" x-show="!visibleKeys.length">{{ __('No matches') }}</p>
        </div>
        @if ($field !== 'archived')
            <div x-show="current.length" class="flex shrink-0 items-center justify-between border-t border-zinc-200 px-5 pt-3.5 pb-1.5 text-sm font-medium">
                <button type="button" class="px-3" x-on:click="set([]); term = ''; ($refs.query ?? $refs.picker).focus()">{{ __('Clear') }}</button>
                <button type="button" class="h-[38px] rounded bg-banana px-4 font-nav font-semibold text-ink" data-test="done-{{ $field }}" x-on:click="close()">{{ __('Done') }}</button>
            </div>
        @endif
    </div>
    <flux:error :name="'filters.'.$field" />
</div>
