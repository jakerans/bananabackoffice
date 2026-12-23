@if ($editable)
    @php($keys = collect($sections[$section])->collapse()->map(fn ($row) => $row['part']->scopeKey())->values()->all())
    <input type="checkbox" class="size-4 shrink-0 rounded accent-wall-teal"
        aria-label="{{ $section === 'included' ? __('Select all included work') : __('Select all options') }}"
        data-test="select-{{ $section }}" wire:key="select-{{ $section }}-{{ md5(implode(',', $keys)) }}"
        x-data="{ keys: @js($keys) }"
        x-bind:disabled="!keys.length"
        x-bind:checked="keys.length > 0 && keys.every(key => $wire.selectedWork.includes(key))"
        x-bind:indeterminate="keys.some(key => $wire.selectedWork.includes(key)) && !keys.every(key => $wire.selectedWork.includes(key))"
        x-on:change="$wire.selectedWork = $event.target.checked ? [...new Set([...$wire.selectedWork, ...keys])] : $wire.selectedWork.filter(key => !keys.includes(key))">
@endif
