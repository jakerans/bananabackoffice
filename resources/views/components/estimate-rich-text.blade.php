@props(['label', 'compact' => false, 'links' => true, 'reset' => false, 'resetText' => '', 'hint' => null, 'initial' => null, 'hideLabel' => false])
@php($model = $attributes->wire('model')->value())

<div {{ $attributes->except('wire:model')->class(['min-w-0']) }}
    x-data="{
        linking: false, url: '', invalid: false, active: {},
        insert(text) { this.$refs.editor.command('insertText', text) },
        refresh() {
            this.$refs.editor.remember()
            this.active = Object.fromEntries(['bold', 'italic', 'underline', 'insertUnorderedList', 'insertOrderedList'].map(key => [key, document.queryCommandState(key)]))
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
                    x-bind:aria-expanded="linking" x-on:mousedown.prevent
                    x-on:click="linking = !linking; invalid = false; if (linking) $nextTick(() => $refs.linkInput.focus())">
                    <flux:icon.link variant="micro" />
                </button>
            @endif
            @if ($reset)
                <button type="button" class="estimate-editor-command" data-reset-text="{{ $resetText }}" data-test="reset-description" x-on:click="$refs.editor.resetText($el.dataset.resetText); refresh()">{{ __('Reset') }}</button>
            @endif
            {{ $toolbar ?? '' }}
        </div>
        @if ($links)
            <div x-show="linking" x-cloak class="flex flex-wrap items-center gap-2 border-b border-slate-200 p-2 text-sm"
                x-on:keydown.escape.stop.prevent="linking = false; $refs.editor.restore()">
                <input type="text" inputmode="url" class="min-w-28 flex-1 rounded border border-slate-300 px-2 py-1" aria-label="{{ __('Link address') }}"
                    x-ref="linkInput" x-model="url" placeholder="https://" x-on:keydown.enter.prevent="link()">
                <button type="button" class="px-2 py-1 font-medium text-blue-700" x-on:click="link()">{{ __('Apply') }}</button>
                <button type="button" class="px-2 py-1" x-on:click="$refs.editor.command('unlink'); linking = false">{{ __('Remove') }}</button>
                <span role="alert" x-show="invalid" class="basis-full text-red-700">{{ __('Enter an HTTPS address.') }}</span>
            </div>
        @endif
        <div class="estimate-prose" wire:ignore contenteditable="true" tabindex="0" role="textbox" aria-multiline="true" aria-label="{{ $label }}"
            x-on:input="$refs.editor.save(); refresh()" x-on:focus="refresh()" x-on:keyup="refresh()" x-on:mouseup="refresh()" x-on:blur="$refs.editor.remember()"
            x-on:paste.prevent="insert($event.clipboardData.getData('text/plain'))" x-on:drop.prevent></div>
    </estimate-editor>
    <flux:error :name="$model" />
</div>
