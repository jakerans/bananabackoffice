@use('App\Support\Attachments\EstimateMedia')

<flux:modal name="estimate-media" class="quote-dialog max-w-[728px]!" :closable="false" wire:cancel="cancelEstimateMedia">
    @if ($mediaContext)
        @php($savedFiles = $this->mediaFiles->except(array_keys($mediaRemovals)))
        <div x-data="{ uploading: false, progress: 0, dragging: false }"
            x-on:livewire-upload-start="uploading = true; progress = 0"
            x-on:livewire-upload-finish="uploading = false"
            x-on:livewire-upload-error="uploading = false"
            x-on:livewire-upload-cancel="uploading = false"
            x-on:livewire-upload-progress="progress = $event.detail.progress">
            <h2 class="quote-heading">{{ __('Add File') }}</h2>
            <div class="border-b border-slate-200 px-4">
                <div class="inline-flex h-12 items-center gap-1.5 border-b-2 border-[#0969ed] text-sm text-[#0969ed]">
                    <span class="size-2 rounded-full bg-emerald-600"></span>{{ __('Upload') }}
                </div>
            </div>
            <div class="space-y-4 p-4 sm:p-6">
                <label x-on:dragover.prevent="dragging = true" x-on:dragleave="dragging = false" x-on:drop="dragging = false"
                    x-bind:class="{ 'border-blue-600! bg-blue-50!': dragging }" @class([
                    'relative flex cursor-pointer flex-col items-center justify-center gap-2 rounded border border-dashed border-slate-300 bg-[#f7f8fa] px-3 text-center focus-within:outline-2 focus-within:outline-blue-500 hover:bg-blue-50',
                    'min-h-36' => $mediaUploads || $savedFiles->isNotEmpty(),
                    'min-h-[min(48dvh,480px)]' => ! $mediaUploads && $savedFiles->isEmpty(),
                ])>
                    <input type="file" wire:model="mediaUploads" multiple accept=".jpg,.jpeg,.png,.pdf,.heic"
                        class="absolute inset-0 size-full cursor-pointer opacity-0" x-bind:disabled="uploading" data-test="estimate-upload">
                    <flux:icon.cloud-arrow-up class="size-10 text-slate-500" />
                    <span class="text-base">{{ __('Select or drag and drop') }}</span>
                    <progress x-show="uploading" x-cloak x-bind:value="progress" max="100" aria-label="{{ __('Upload progress') }}"></progress>
                </label>
                <p class="-mt-2 text-sm text-slate-500">{{ __('Max file size 20MB') }} · PDF, JPEG, PNG, HEIC</p>
                <flux:error name="mediaUploads" />
                <flux:error name="mediaUploads.*" />
                <flux:error name="attachment" />
                @if ($savedFiles->isNotEmpty() || $mediaUploads)
                    <p class="text-xs text-slate-600">{{ __('Staff only keeps a file private. Choose Estimate to share with the customer, Work Order to include it for the crew, or both.') }}</p>
                    <ul class="divide-y divide-slate-200">
                        @foreach ($savedFiles as $file)
                            @php($key = 'file-'.$file->id)
                            <li wire:key="manage-{{ $key }}" class="flex flex-wrap items-center gap-2 py-2">
                                <a href="{{ route('attachments.open', $file) }}" target="_blank" rel="noopener" class="min-w-0 flex-1 basis-48 text-sm wrap-anywhere text-[#0969ed] hover:underline">{{ $file->original_name }}</a>
                                <select wire:model="mediaAudiences.{{ $key }}" class="max-w-full rounded border border-slate-300 p-2 text-sm" aria-label="{{ __('Visibility of :name', ['name' => $file->original_name]) }}">
                                    @foreach (EstimateMedia::AUDIENCES as $value => $label)
                                        <option value="{{ $value }}">{{ __($label) }}</option>
                                    @endforeach
                                </select>
                                <flux:button variant="ghost" size="sm" icon="trash" wire:click="confirmMediaRemoval({{ $file->id }})" :aria-label="__('Remove :name', ['name' => $file->original_name])" />
                            </li>
                        @endforeach
                        @foreach ($mediaUploads as $index => $upload)
                            @continue(! ($upload instanceof \Illuminate\Http\UploadedFile))
                            @php($key = EstimateMedia::uploadKey($upload))
                            <li wire:key="manage-{{ $key }}" class="flex flex-wrap items-center gap-2 py-2">
                                <span class="min-w-0 flex-1 basis-48 text-sm wrap-anywhere">{{ $upload->getClientOriginalName() }}</span>
                                <select wire:model="mediaAudiences.{{ $key }}" class="max-w-full rounded border border-slate-300 p-2 text-sm" aria-label="{{ __('Visibility of :name', ['name' => $upload->getClientOriginalName()]) }}">
                                    @foreach (EstimateMedia::AUDIENCES as $value => $label)
                                        <option value="{{ $value }}">{{ __($label) }}</option>
                                    @endforeach
                                </select>
                                <flux:button variant="ghost" size="sm" icon="x-mark" wire:click="discardMediaUpload({{ $index }})" :aria-label="__('Discard :name', ['name' => $upload->getClientOriginalName()])" />
                            </li>
                        @endforeach
                    </ul>
                @endif
                @if ($mediaRemovals)
                    <p class="text-sm text-slate-600">{{ trans_choice(':count file will be removed on save.|:count files will be removed on save.', count($mediaRemovals)) }}</p>
                @endif
            </div>
            <div class="quote-footer">
                <flux:button type="button" variant="ghost" wire:click="cancelEstimateMedia" x-bind:disabled="uploading">{{ __('Back') }}</flux:button>
                @if ($savedFiles->isNotEmpty() || $mediaUploads || $mediaRemovals)
                    <flux:button variant="primary" type="button" wire:click="saveEstimateMedia" wire:loading.attr="disabled" x-bind:disabled="uploading" data-test="save-media">{{ $mediaContext['target'] === 'option' ? __('Save') : __('Done') }}</flux:button>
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
