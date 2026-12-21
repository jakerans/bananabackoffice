@if ($files->isNotEmpty())
    <ul class="grid gap-3 sm:grid-cols-2" aria-label="{{ __('Attachments') }}" data-test="estimate-media-gallery">
        @foreach ($files as $file)
            @php
                $fileUrl = isset($delivery)
                    ? \Illuminate\Support\Facades\URL::temporarySignedRoute('customer.estimate.file', $delivery->expiresAt(), ['delivery' => $delivery, 'file' => $file->id])
                    : route('attachments.open', $file);
            @endphp
            <li wire:key="gallery-{{ $file->id }}">
                <a href="{{ $fileUrl }}" target="_blank" rel="noopener noreferrer" class="flex items-center gap-3 rounded-lg border border-slate-200 p-2 text-sm hover:border-blue-500">
                    @if ($file->isImage())
                        <img src="{{ $fileUrl }}" loading="lazy" referrerpolicy="no-referrer" alt="" class="size-16 shrink-0 rounded object-cover">
                    @else
                        <flux:icon.document variant="mini" class="ms-2 shrink-0" />
                    @endif
                    <span class="min-w-0 wrap-anywhere">{{ $file->original_name }}<span class="block text-xs text-slate-500">{{ $file->size() }}</span></span>
                </a>
            </li>
        @endforeach
    </ul>
@endif
