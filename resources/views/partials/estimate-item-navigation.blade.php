@php($adjacent = $this->neighbours($line))
@if ($adjacent)
    <div class="flex items-center" role="group" aria-label="{{ __('Navigate estimate items') }}">
        @foreach ([-1 => 'previous', 1 => 'next'] as $direction => $name)
            <button type="button" wire:click="navigateWork({{ $line ? 'true' : 'false' }}, {{ $direction }})"
                wire:loading.attr="disabled" @disabled(!isset($adjacent[$direction]))
                class="grid h-10 w-9 place-items-center rounded text-zinc-600 enabled:hover:bg-slate-100 disabled:opacity-40"
                aria-label="{{ $direction === -1 ? __('Previous item') : __('Next item') }}"
                title="{{ $adjacent[$direction]->name ?? '' }}" data-test="{{ $line ? 'line' : 'room' }}-{{ $name }}">
                <flux:icon :name="$direction === -1 ? 'chevron-left' : 'chevron-right'" variant="mini" />
            </button>
        @endforeach
    </div>
@endif
