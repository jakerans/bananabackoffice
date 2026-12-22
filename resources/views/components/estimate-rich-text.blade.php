@props(['label', 'compact' => false, 'links' => true, 'reset' => false, 'resetText' => '', 'hint' => null, 'initial' => null, 'hideLabel' => false])
@php($model = $attributes->wire('model')->value())

<div {{ $attributes->except('wire:model')->class(['min-w-0']) }}
    x-data="{
        linking: false, editingLink: false, url: '', invalid: false, active: {},
        insert(text) { this.$refs.editor.command('insertText', text) },
        refresh() {
            this.$refs.editor.remember()
            this.active = Object.fromEntries(['bold', 'italic', 'underline', 'insertUnorderedList', 'insertOrderedList'].map(key => [key, document.queryCommandState(key)]))
        },
        showLink() {
            this.url = this.$refs.editor.selectedLink()
            this.editingLink = Boolean(this.url)
            this.linking = true
            this.invalid = false
            this.$nextTick(() => requestAnimationFrame(() => {
                if (!this.linking) return
                this.$refs.linkInput.focus()
                this.$refs.linkInput.select()
            }))
        },
        link() {
            this.invalid = !this.$refs.editor.addLink(this.url.trim())
            if (!this.invalid) { this.linking = false; this.url = '' }
        }
    }">
    @unless ($compact || $hideLabel)
        <div class="mb-1.5 text-xs font-medium">{{ $label }}</div>
        @if ($hint)
            <p class="mb-3 text-sm text-slate-500">{{ $hint }}</p>
        @endif
    @endunless
    <estimate-editor x-ref="editor" wire:ignore.self @if ($links) links @endif @class(['estimate-editor', 'compact' => $compact])
        data-test="rich-{{ $model }}" @if ($initial !== null) data-content="{{ $initial }}" @endif x-bind:data-content="$wire.$get('{{ $model }}') ?? ''"
        x-on:estimate-edit="$wire.$set('{{ $model }}', $event.detail, false)">
        <div class="estimate-editor-bar" role="group" aria-label="{{ __('Format :label', ['label' => $label]) }}">
            @foreach (['bold' => 'Bold', 'italic' => 'Italic', 'underline' => 'Underline'] as $command => $title)
                <button type="button" class="estimate-editor-command font-bold" title="{{ __($title) }}" aria-label="{{ __($title) }}"
                    x-bind:aria-pressed="Boolean(active.{{ $command }})" x-on:mousedown.prevent x-on:click="$refs.editor.command('{{ $command }}'); refresh()">
                    <span @class(['italic' => $command === 'italic', 'underline' => $command === 'underline'])>{{ $title[0] }}</span>
                </button>
            @endforeach
            @unless ($compact)
                @foreach (['foreColor' => 'Text color', 'hiliteColor' => 'Highlight'] as $command => $title)
                    <label class="estimate-editor-command" title="{{ __($title) }}">
                        @if ($command === 'foreColor')
                            <span class="underline decoration-2 underline-offset-2">A</span>
                        @else
                            <flux:icon.pencil variant="micro" />
                        @endif
                        <input type="color" value="{{ $command === 'foreColor' ? '#546378' : '#ffe780' }}" aria-label="{{ __($title) }}"
                            x-on:input="$el.parentElement.style.setProperty('--selected-color', $el.value)"
                            x-on:change="$refs.editor.command('{{ $command }}', $event.target.value)">
                    </label>
                @endforeach
            @endunless
            @foreach (['insertUnorderedList' => ['Bulleted list', 'list-bullet'], 'insertOrderedList' => ['Numbered list', 'numbered-list']] as $command => [$title, $icon])
                <button type="button" class="estimate-editor-command" title="{{ __($title) }}" aria-label="{{ __($title) }}"
                    x-bind:aria-pressed="Boolean(active.{{ $command }})" x-on:mousedown.prevent x-on:click="$refs.editor.command('{{ $command }}'); refresh()">
                    <flux:icon :name="$icon" variant="micro" />
                </button>
            @endforeach
            @if ($links)
                <button type="button" class="estimate-editor-command" title="{{ __('Link') }}" aria-label="{{ __('Link') }}"
                    x-bind:aria-expanded="linking" x-on:mousedown.prevent aria-keyshortcuts="Control+k Meta+k"
                    x-on:click="if (linking) { linking = false; $refs.editor.restoreLinkSelection() } else showLink()">
                    <flux:icon.link variant="micro" />
                </button>
                <div x-show="linking" x-cloak class="estimate-editor-link"
                    x-on:keydown.escape.stop.prevent="linking = false; $refs.editor.restoreLinkSelection()">
                    <button type="button" class="estimate-editor-command" x-show="editingLink" title="{{ __('Remove link') }}" aria-label="{{ __('Remove link') }}"
                        x-on:click="$refs.editor.restoreLinkSelection(); $refs.editor.command('unlink'); linking = false">
                        <flux:icon.link-slash variant="micro" />
                    </button>
                    <input type="text" inputmode="url" class="min-w-0 flex-1 bg-white px-2 py-1 text-sm" aria-label="{{ __('Link address') }}"
                        x-ref="linkInput" x-model="url" placeholder="https://example.com" x-on:keydown.enter.prevent="link()"
                        x-on:focus="$refs.editor.highlightLink()" x-on:blur="$refs.editor.clearLinkHighlight()">
                    <button type="button" class="estimate-editor-command" title="{{ __('Apply link') }}" aria-label="{{ __('Apply link') }}" x-on:click="link()">
                        <flux:icon.check variant="micro" />
                    </button>
                </div>
            @endif
            @if ($reset)
                <button type="button" class="estimate-editor-command" data-reset-text="{{ $resetText }}" data-test="reset-description" x-on:click="$refs.editor.resetText($el.dataset.resetText); refresh()">{{ __('Reset') }}</button>
            @endif
            {{ $toolbar ?? '' }}
        </div>
        @if ($links)
            <div role="alert" x-cloak x-show="linking && invalid" class="px-2 py-1 text-sm text-red-700">{{ __('Enter an HTTPS address.') }}</div>
        @endif
        <div class="estimate-prose" wire:ignore contenteditable="true" tabindex="0" role="textbox" aria-multiline="true" aria-label="{{ $label }}"
            @if ($links)
                x-on:keydown="if (($event.ctrlKey || $event.metaKey) && $event.key.toLowerCase() === 'k') { $event.preventDefault(); $event.stopPropagation(); showLink() }"
            @endif
            x-on:input="$refs.editor.save(); refresh()" x-on:focus="refresh()" x-on:keyup="refresh()" x-on:mouseup="refresh()" x-on:blur="$refs.editor.remember()"
            x-on:paste.prevent="insert($event.clipboardData.getData('text/plain'))" x-on:drop.prevent></div>
    </estimate-editor>
    <flux:error :name="$model" />
</div>
