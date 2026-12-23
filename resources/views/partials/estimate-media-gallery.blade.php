@if ($files->isNotEmpty())
    <ul class="grid gap-3 sm:grid-cols-2" aria-label="{{ __('Attachments') }}" data-test="estimate-media-gallery">
        @foreach ($files as $file)
            @php
                $caption = $draftLabels['file-'.$file->id] ?? ['title' => $file->estimate_title, 'description' => $file->estimate_description];
                $fileUrl = isset($delivery)
                    ? \Illuminate\Support\Facades\URL::temporarySignedRoute('customer.estimate.file', $delivery->expiresAt(), ['delivery' => $delivery, 'file' => $file->id])
                    : route('attachments.open', $file);
            @endphp
            <li wire:key="gallery-{{ $file->id }}">
                <a href="{{ $fileUrl }}" target="_blank" rel="noopener noreferrer" class="flex items-center gap-3 rounded-lg border border-slate-200 p-2 text-sm hover:border-blue-500 in-[.quote-workspace]:hover:border-wall-teal in-[.quote-dialog]:hover:border-wall-teal">
                    @if ($file->isImage())
                        <img src="{{ $fileUrl }}" loading="lazy" referrerpolicy="no-referrer" alt="" class="size-16 shrink-0 rounded object-cover">
                    @else
                        <flux:icon.document variant="mini" class="ms-2 shrink-0" />
                    @endif
                    <span class="min-w-0 wrap-anywhere">
                        <span class="block font-medium">{{ filled($caption['title'] ?? null) ? $caption['title'] : $file->original_name }}</span>
                        @if (filled($caption['description'] ?? null))
                            <span class="mt-1 block whitespace-pre-line text-slate-600">{{ $caption['description'] }}</span>
                        @endif
                        <span class="block text-xs text-slate-500">
                            @if (filled($caption['title'] ?? null)){{ $file->original_name }} · @endif
                            {{ $file->size() }}
                        </span>
                    </span>
                </a>
            </li>
        @endforeach
    </ul>
@endif
