@use('App\Support\Attachments\EstimateMedia')

@php
    $mediaItems = [];
    if ($mediaContext) {
        foreach ($this->mediaFiles->except(array_keys($mediaRemovals)) as $file) {
            $mediaItems['file-'.$file->id] = [
                'name' => $file->original_name,
                'file' => $file,
                'url' => route('attachments.open', $file),
                'image' => in_array($file->mime_type, ['image/jpeg', 'image/png'], true),
                'type' => str($file->mime_type)->after('/')->upper(),
            ];
        }
        foreach ($mediaUploads as $index => $upload) {
            if ($upload instanceof \Illuminate\Http\UploadedFile) {
                $mediaItems[EstimateMedia::uploadKey($upload)] = [
                    'name' => $upload->getClientOriginalName(),
                    'file' => null,
                    'index' => $index,
                    'image' => false,
                    'type' => strtoupper($upload->getClientOriginalExtension()),
                ];
            }
        }
    }
@endphp

<flux:modal name="estimate-media" class="quote-dialog quote-media" :closable="false" wire:cancel="cancelEstimateMedia">
    @if ($mediaContext)
        <div x-data="{ uploading: false, progress: 0, dragging: false }"
            x-on:livewire-upload-start="uploading = true; progress = 0"
            x-on:livewire-upload-finish="uploading = false"
            x-on:livewire-upload-error="uploading = false"
            x-on:livewire-upload-cancel="uploading = false"
            x-on:livewire-upload-progress="progress = $event.detail.progress"
            @class(['flex h-[min(900px,calc(100dvh-64px))] flex-col' => $mediaItems])>
            <header class="relative shrink-0">
                <h2 class="quote-heading">{{ $mediaItems ? __('Edit Media') : __('Add File') }}</h2>
                @if ($mediaItems)
                    <button type="button" class="absolute end-3 top-2 grid size-8 place-items-center rounded hover:bg-slate-100"
                        aria-label="{{ __('Close') }}" wire:click="cancelEstimateMedia" x-bind:disabled="uploading">
                        <flux:icon.x-mark class="size-5" />
                    </button>
                @else
                    <div class="border-b border-slate-200 px-4">
                        <div class="inline-flex h-12 items-center gap-1.5 border-b-2 border-[#0969ed] text-sm text-[#0969ed]">
                            <span class="size-2 rounded-full bg-emerald-600"></span>{{ __('Upload') }}
                        </div>
                    </div>
                @endif
            </header>
            <div wire:key="media-list-{{ md5(implode(',', array_keys($mediaItems))) }}"
                @class(['min-h-0 flex-1 overflow-y-auto md:grid md:grid-cols-[288px_minmax(0,1fr)]' => $mediaItems])
                x-data="{
                    selected: @js(array_key_first($mediaItems)),
                    files: @js(array_keys($mediaItems)),
                    destinations: @js(array_map(__(...), EstimateMedia::AUDIENCES)),
                    selectAll: false,
                    get selection() {
                        return this.selectAll ? this.files : [this.selected]
                    },
                    shows(key, audience) {
                        return ['both', audience].includes($wire.mediaAudiences[key])
                    },
                    state(audience) {
                        const count = this.selection.filter(key => this.shows(key, audience)).length
                        return count === 0 ? 'false' : (count === this.selection.length ? 'true' : 'mixed')
                    },
                    toggle(audience) {
                        const other = audience === 'customer' ? 'crew' : 'customer'
                        const remove = this.state(audience) === 'true'
                        for (const key of this.selection) {
                            const keepOther = this.shows(key, other)
                            $wire.mediaAudiences[key] = remove
                                ? (keepOther ? other : 'private')
                                : (keepOther ? 'both' : audience)
                        }
                    },
                }">
                <div @class(['p-4', 'sm:p-6' => ! $mediaItems, 'border-b border-slate-200 pt-3 md:overflow-y-auto md:border-e-8 md:border-b-0 md:border-[#eff2f6]' => $mediaItems])>
                    @if ($mediaItems)
                        <div class="mb-2.5 flex h-8 items-center justify-between">
                            <h3 class="font-medium">{{ __('Files') }}</h3>
                            @if (count($mediaItems) > 1)
                                <flux:button type="button" size="sm" data-test="media-select-all"
                                    x-on:click="selectAll = !selectAll" x-bind:aria-pressed="selectAll">{{ __('Select all') }}</flux:button>
                            @endif
                        </div>
                    @endif
                    <div @class(['flex gap-2 overflow-x-auto p-0.5 md:-mx-0.5 md:grid md:grid-cols-2' => $mediaItems])>
                        @foreach ($mediaItems as $key => $item)
                            <button type="button" x-ref="file{{ $loop->index }}" wire:key="manage-{{ $key }}" data-test="media-file-{{ $loop->index }}"
                                x-on:click="selectAll = false; selected = '{{ $key }}'" x-bind:aria-pressed="selectAll || selected === '{{ $key }}'"
                                class="flex size-[120px] shrink-0 flex-col rounded-lg border border-slate-200 bg-[#eff2f6] px-2 pt-2 pb-1 text-start hover:border-blue-500 focus-visible:outline-offset-0 aria-pressed:border-[#0969ed] aria-pressed:ring-1 aria-pressed:ring-[#0969ed]"
                                title="{{ $item['name'] }}">
                                @if ($item['image'])
                                    <img src="{{ $item['url'] }}" alt="" loading="lazy" referrerpolicy="no-referrer" class="h-16 w-full object-contain">
                                @else
                                    <span class="mx-auto grid size-16 place-items-center bg-white"><flux:icon.document-text class="size-8 text-slate-400" /></span>
                                @endif
                                <span class="w-full truncate" x-text="$wire.mediaLabels['{{ $key }}']?.title?.trim() || $el.title" title="{{ $item['name'] }}">{{ $item['name'] }}</span>
                                <span class="mt-auto flex max-w-full items-center gap-1 text-xs text-slate-600">
                                    <flux:icon.document variant="micro" />
                                    <span class="truncate">{{ $item['type'] }}</span>
                                </span>
                            </button>
                        @endforeach
                        <label x-on:dragover.prevent="dragging = true" x-on:dragleave="dragging = false" x-on:drop="dragging = false"
                            x-bind:class="{ 'border-blue-600! bg-blue-50!': dragging }" @class([
                                'relative flex cursor-pointer flex-col items-center justify-center gap-2 rounded border border-dashed border-slate-300 text-center focus-within:outline-2 focus-within:outline-blue-500 hover:bg-blue-50',
                                'size-[120px] shrink-0 text-slate-600' => $mediaItems,
                                'min-h-[min(48dvh,480px)] bg-[#f7f8fa] px-3 text-base' => ! $mediaItems,
                            ])>
                            <input type="file" wire:model="mediaUploads" multiple accept=".jpg,.jpeg,.png,.pdf,.heic"
                                class="absolute inset-0 size-full cursor-pointer opacity-0" x-bind:disabled="uploading" data-test="estimate-upload">
                            <flux:icon.cloud-arrow-up class="{{ $mediaItems ? 'size-7' : 'size-10' }} text-slate-500" />
                            <span>{{ $mediaItems ? __('Upload a file') : __('Select or drag and drop') }}</span>
                            <progress class="max-w-full" x-show="uploading" x-cloak x-bind:value="progress" max="100" aria-label="{{ __('Upload progress') }}"></progress>
                        </label>
                    </div>
                    <p @class(['mt-2 text-slate-500', 'text-xs' => $mediaItems])>{{ __('Max file size 20MB') }} · PDF, JPEG, PNG, HEIC</p>
                </div>
                @if ($mediaItems)
                    <section class="min-w-0 px-4 pt-3 pb-5 md:overflow-y-auto" aria-label="{{ __('Preview') }}">
                        @foreach ($mediaItems as $key => $item)
                            <div wire:key="preview-{{ $key }}" x-show="!selectAll && selected === '{{ $key }}'" x-cloak>
                                <div class="mb-2 flex min-h-8 items-center justify-between gap-2">
                                    <h3 class="font-medium">{{ __('Preview') }}</h3>
                                    <div class="flex items-center gap-2">
                                        @if ($item['file'])
                                            <flux:button size="sm" :href="$item['url']" target="_blank" rel="noopener noreferrer" icon:trailing="arrow-top-right-on-square">{{ __('Open') }}</flux:button>
                                            <flux:button size="sm" class="text-red-600!" wire:click="confirmMediaRemoval({{ $item['file']->id }})" :aria-label="__('Remove :name', ['name' => $item['name']])">{{ __('Delete') }}</flux:button>
                                        @else
                                            <flux:button size="sm" class="text-red-600!" wire:click="discardMediaUpload({{ $item['index'] }})" :aria-label="__('Discard :name', ['name' => $item['name']])">{{ __('Discard') }}</flux:button>
                                        @endif
                                    </div>
                                </div>
                                <div class="grid h-[min(30dvh,260px)] place-items-center overflow-auto rounded border border-slate-200 md:h-[clamp(160px,calc(100dvh-496px),414px)]">
                                    @if ($item['image'])
                                        <img src="{{ $item['url'] }}" alt="{{ $item['name'] }}" loading="lazy" referrerpolicy="no-referrer" class="size-full min-h-0 object-contain">
                                    @else
                                        <div class="min-w-0 space-y-2 p-4 text-center">
                                            <flux:icon.document-text class="mx-auto size-12 text-slate-400" />
                                            <p class="text-base font-medium wrap-anywhere">{{ $item['name'] }}</p>
                                            <p class="text-sm text-slate-600">{{ $item['file']?->size() ?? __('Pending save') }}</p>
                                        </div>
                                    @endif
                                </div>
                                <div class="mt-4 space-y-3">
                                    <flux:input wire:model="mediaLabels.{{ $key }}.title" :label="__('Title')" :placeholder="$item['name']"
                                        :maxlength="EstimateMedia::TITLE_LENGTH" clearable data-test="media-title-{{ $loop->index }}" />
                                    <flux:textarea wire:model="mediaLabels.{{ $key }}.description" :label="__('Description')" rows="2"
                                        :maxlength="EstimateMedia::DESCRIPTION_LENGTH" data-test="media-description-{{ $loop->index }}" />
                                </div>
                            </div>
                        @endforeach
                        <h3 class="font-medium" x-show="selectAll" x-cloak aria-live="polite">
                            {{ __('All :count files selected', ['count' => count($mediaItems)]) }}
                        </h3>
                        <fieldset class="mt-4">
                            <legend class="mb-1">{{ __('Show on') }}</legend>
                            <div class="flex flex-wrap items-center gap-2">
                                @foreach (['customer', 'crew'] as $audience)
                                    <button type="button" wire:key="media-{{ $audience }}" data-test="media-{{ $audience }}"
                                        x-bind:aria-pressed="state('{{ $audience }}')" x-on:click="toggle('{{ $audience }}')"
                                        class="inline-flex min-h-9 items-center gap-1 rounded border border-slate-300 px-3 text-sm font-medium hover:bg-slate-100 aria-pressed:border-blue-600 aria-pressed:bg-blue-50 aria-pressed:text-blue-700">
                                        <flux:icon.eye variant="micro" x-show="state('{{ $audience }}') === 'true'" x-cloak />
                                        <span x-show="state('{{ $audience }}') === 'false'" class="size-4 rounded-full border border-slate-400"></span>
                                        <flux:icon.minus-circle variant="micro" x-show="state('{{ $audience }}') === 'mixed'" x-cloak />
                                        {{ __(EstimateMedia::AUDIENCES[$audience]) }}
                                        <span x-show="state('{{ $audience }}') === 'mixed'" x-cloak>{{ __('(some)') }}</span>
                                    </button>
                                @endforeach
                                <span aria-live="polite" class="text-sm text-slate-600" x-show="state('customer') === 'false' && state('crew') === 'false'" x-cloak>{{ __('Staff only') }}</span>
                            </div>
                            <p class="mt-2 text-sm text-slate-600" x-show="selectAll" x-cloak>
                                {{ __('Choosing a destination marked (some) shares all selected files there when you save. Select a file to edit it individually.') }}
                            </p>
                        </fieldset>
                        <ul class="mt-4 divide-y divide-slate-200 border-t border-slate-200" x-show="selectAll" x-cloak
                            data-test="media-summary" aria-label="{{ __('Selected files') }}">
                            @foreach ($mediaItems as $key => $item)
                                <li wire:key="summary-{{ $key }}">
                                    <button type="button" x-on:click="$refs.file{{ $loop->index }}.click(); $refs.file{{ $loop->index }}.focus()"
                                        class="flex w-full flex-wrap items-center justify-between gap-2 px-2 py-3 text-start hover:bg-slate-100">
                                        <span class="min-w-0 wrap-anywhere">
                                            <span x-text="$wire.mediaLabels['{{ $key }}']?.title" class="block font-medium"></span>
                                            {{ $item['name'] }}
                                        </span>
                                        <span class="text-sm text-slate-600" x-text="destinations[$wire.mediaAudiences['{{ $key }}']]"></span>
                                    </button>
                                </li>
                            @endforeach
                        </ul>
                    </section>
                @endif
            </div>
            <div class="shrink-0 px-4">
                <flux:error name="mediaUploads" />
                <flux:error name="mediaUploads.*" />
                <flux:error name="mediaLabels" />
                @if ($errors->has('mediaLabels.*'))
                    <p role="alert" class="text-sm text-red-700">{{ __('Check the title and description of each file before saving.') }}</p>
                @endif
                <flux:error name="attachment" />
                @if ($mediaRemovals)
                    <p class="pb-2 text-sm text-slate-600">{{ trans_choice(':count file will be removed on save.|:count files will be removed on save.', count($mediaRemovals)) }}</p>
                @endif
            </div>
            <div class="quote-footer shrink-0">
                <flux:button type="button" variant="ghost" wire:click="cancelEstimateMedia" x-bind:disabled="uploading">{{ __('Back') }}</flux:button>
                @if ($mediaItems || $mediaRemovals)
                    <flux:button variant="primary" type="button" wire:click="saveEstimateMedia" wire:loading.attr="disabled" x-bind:disabled="uploading" data-test="save-media">{{ __('Done') }}</flux:button>
                @endif
            </div>
        </div>
    @endif
</flux:modal>

<x-confirmation-modal name="remove-estimate-media" :title="__('Remove file?')"
    :description="__('Saving these changes removes “:name” from the estimate and work order.', ['name' => $removingMedia ? $this->mediaFiles->find($removingMedia)?->original_name : ''])"
    action="removeEstimateMedia" :confirm-label="__('Remove')" error="attachment" confirm-test="confirm-remove-media">
    <flux:textarea :label="__('Reason')" wire:model="mediaReason" rows="2" maxlength="1000" />
</x-confirmation-modal>
