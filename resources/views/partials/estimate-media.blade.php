@php
    $forRoom = $forRoom ?? false;
    $target = $forRoom && $roomId ? $this->option->areas->find($roomId) : null;
    $files = $forRoom && ! $target ? new \Illuminate\Database\Eloquent\Collection
        : \App\Support\Attachments\EstimateMedia::editor($this->option, $target)->get();
    $staged = $forRoom ? $roomMedia : null;
    $files = $files->except(array_keys($staged['removals'] ?? []));
@endphp
<div class="mt-5 space-y-3" data-test="{{ $forRoom ? 'room-media' : 'estimate-media' }}">
    @include('partials.estimate-media-gallery', ['files' => $files])
    @if ($staged)
        @foreach ($staged['uploads'] as $upload)
            <div class="flex items-center gap-2 text-sm wrap-anywhere"><flux:icon.paper-clip variant="mini" />{{ $upload->getClientOriginalName() }}</div>
        @endforeach
        <p class="text-center text-xs text-slate-500">{{ $roomId === null ? __('Choose Add Area to keep file changes. Cancel discards them.') : __('Choose Done to keep file changes. Cancel discards them.') }}</p>
    @endif
    @if ($this->editable)
        <div class="flex justify-center">
            <button type="button" wire:click="openEstimateMedia({{ $forRoom ? 'true' : 'false' }})"
                class="inline-flex min-h-[42px] min-w-[135px] items-center justify-center gap-2 rounded border border-slate-300 bg-white px-4 text-sm font-medium text-[#0969ed] hover:bg-blue-50"
                data-test="{{ $forRoom ? 'room-add-media' : 'add-media' }}">
                <flux:icon.plus variant="mini" /> {{ __('Add Media') }}
            </button>
        </div>
    @endif
</div>
