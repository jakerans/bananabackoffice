@php
    $forRoom = $forRoom ?? false;
    $target = $forRoom && $roomId ? $this->option->areas->find($roomId) : null;
    $files = $forRoom && ! $target ? new \Illuminate\Database\Eloquent\Collection
        : \App\Support\Attachments\EstimateMedia::editor($this->option, $target)->get();
    $staged = $forRoom ? $roomMedia : null;
    $files = $files->except(array_keys($staged['removals'] ?? []));
@endphp
<div @unless ($forRoom) id="estimate-photos" @endunless class="mt-5 scroll-mt-28 space-y-3" data-test="{{ $forRoom ? 'room-media' : 'estimate-media' }}">
    @include('partials.estimate-media-gallery', ['files' => $files, 'draftLabels' => $staged['labels'] ?? []])
    @if ($staged)
        @foreach ($staged['uploads'] as $upload)
            @php($caption = $staged['labels'][\App\Support\Attachments\EstimateMedia::uploadKey($upload)] ?? [])
            <div class="flex items-center gap-2 text-sm wrap-anywhere">
                <flux:icon.paper-clip variant="mini" />
                <span>{{ filled($caption['title'] ?? null) ? $caption['title'] : $upload->getClientOriginalName() }}<span class="block whitespace-pre-line">{{ $caption['description'] ?? '' }}</span></span>
            </div>
        @endforeach
        <p class="text-center text-xs text-zinc-600">{{ $roomId === null ? __('Choose Add Area to keep file changes. Cancel discards them.') : __('Choose Done to keep file changes. Cancel discards them.') }}</p>
    @endif
    @if ($this->editable)
        <div @class(['flex flex-wrap justify-center', '-mx-4 -mb-4 gap-3 border-t border-zinc-200 py-1.5 text-base font-medium text-(--quote-muted)' => $forRoom])>
            <button type="button" wire:click="openEstimateMedia({{ $forRoom ? 'true' : 'false' }})"
                @class(['inline-flex min-h-[42px] items-center justify-center gap-2 rounded hover:bg-wall-teal/10',
                    'px-3' => $forRoom,
                    'min-w-[135px] border border-zinc-300 bg-white px-4 text-sm font-medium text-wall-teal' => ! $forRoom])
                data-test="{{ $forRoom ? 'room-add-media' : 'add-media' }}">
                <flux:icon :name="$forRoom ? 'photo' : 'plus'" :variant="$forRoom ? 'micro' : 'mini'" /> {{ __('Add Media') }}
            </button>
            @if ($forRoom)
                <button type="button" wire:click="editRoomNotes" data-test="room-add-notes"
                    class="inline-flex min-h-[42px] items-center justify-center gap-2 rounded px-3 hover:bg-wall-teal/10">
                    <flux:icon.document-text variant="micro" />
                    {{ array_filter($roomDetails['notes'] ?? [], filled(...)) ? __('Edit Notes') : __('Add Notes') }}
                </button>
            @endif
        </div>
    @endif
</div>
