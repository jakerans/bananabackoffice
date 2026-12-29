@props(['lead', 'visit', 'notes', 'media', 'reportUrl', 'editorUrl', 'estimateUrl'])

@php
    $discovery = $lead->discovery;
    $answers = count($discovery?->answered() ?? []);
@endphp

<div class="space-y-5" wire:key="visit-brief-{{ $visit->id }}">
    <section id="visit-brief" class="scroll-mt-6 space-y-4 rounded-xl border border-zinc-200 bg-card p-4 shadow-sm sm:p-5" data-test="visit-brief">
        <header class="flex flex-wrap items-center justify-between gap-2">
            <h2 class="font-nav text-base font-semibold tracking-tight">{{ __('Project brief') }}</h2>
            <a class="font-medium text-wall-teal hover:underline" href="{{ route('leads.show', $lead) }}" wire:navigate>{{ __('View lead') }} #{{ $lead->id }}</a>
        </header>
        <div class="space-y-1 rounded-lg bg-ink/4 p-3.5">
            <p class="text-xs text-zinc-600">{{ __('Original request') }} · {{ $lead->leadSource->name }}</p>
            <p class="whitespace-pre-line">{{ $lead->inquiry_message ?? __('No message provided.') }}</p>
        </div>
        <dl class="grid gap-4 sm:grid-cols-2">
            <div>
                <dt class="text-xs text-zinc-600">{{ __('Service') }}</dt>
                <dd class="mt-1 font-medium">{{ $lead->services->pluck('name')->join(', ') ?: __('Service inquiry') }}</dd>
            </div>
            <div>
                <dt class="text-xs text-zinc-600">{{ __('Requested timing') }}</dt>
                <dd class="mt-1 whitespace-pre-line font-medium">{{ $discovery?->timeline ?: __('Confirm during discovery') }}</dd>
            </div>
        </dl>
        <div class="flex flex-wrap items-center gap-x-3 gap-y-1 border-t border-zinc-200 pt-3 text-xs text-zinc-600">
            <span>{{ __('Booked by') }} · {{ $visit->booked_by_name ?? __('Unknown') }}</span>
            <span>{{ __('Inquiry received') }} · <x-local-time :at="$lead->received_at" /></span>
        </div>
    </section>

    <section class="rounded-xl border border-zinc-200 bg-card px-4 shadow-sm sm:px-5" data-test="visit-checklist">
        <h2 class="pt-5 font-nav text-base font-semibold tracking-tight">{{ __('Visit checklist') }}</h2>
        <ul class="divide-y divide-zinc-200">
            <li>
                <a href="#discovery" class="group flex items-center gap-3 py-3.5">
                    <span class="grid size-9 shrink-0 place-items-center rounded-lg bg-violet-100 text-violet-800"><flux:icon.chat-bubble-left-right class="size-5" /></span>
                    <div class="flex-1">
                        <p class="font-semibold group-hover:text-wall-teal">{{ __('Discuss the project') }}</p>
                        <p class="text-xs text-zinc-600">{{ __(':count of 5 discovery questions answered', ['count' => $answers]) }}</p>
                    </div>
                    <flux:icon.chevron-right class="size-4 text-zinc-500" />
                </a>
            </li>
            <li>
                <a href="#visit-notes" class="group flex items-center gap-3 py-3.5">
                    <span class="grid size-9 shrink-0 place-items-center rounded-lg bg-sky-100 text-sky-800"><flux:icon.camera class="size-5" /></span>
                    <div class="flex-1">
                        <p class="font-semibold group-hover:text-wall-teal">{{ __('Document the walkthrough') }}</p>
                        <p class="text-xs text-zinc-600">{{ __('Add staff notes and review estimate photos') }}</p>
                    </div>
                    <flux:icon.chevron-right class="size-4 text-zinc-500" />
                </a>
            </li>
            <li>
                <a href="{{ $editorUrl ?? $estimateUrl }}" wire:navigate class="group flex items-center gap-3 py-3.5">
                    <span class="grid size-9 shrink-0 place-items-center rounded-lg bg-amber-100 text-amber-800"><flux:icon.calculator class="size-5" /></span>
                    <div class="flex-1 font-semibold group-hover:text-wall-teal">{{ __('Review the estimate') }}</div>
                    <flux:icon.chevron-right class="size-4 text-zinc-500" />
                </a>
            </li>
            @if ($reportUrl)
                <li>
                    <a href="{{ $reportUrl }}" wire:navigate class="group flex items-center gap-3 py-3.5">
                        <span class="grid size-9 shrink-0 place-items-center rounded-lg bg-teal-100 text-teal-800"><flux:icon.clipboard-document-check class="size-5" /></span>
                        <div class="flex-1 font-semibold group-hover:text-wall-teal">{{ __('Complete visit report') }}</div>
                        <flux:icon.chevron-right class="size-4 text-zinc-500" />
                    </a>
                </li>
            @endif
        </ul>
    </section>

    <section id="visit-notes" class="scroll-mt-6 space-y-4 rounded-xl border border-zinc-200 bg-card p-4 shadow-sm sm:p-5" data-test="visit-notes">
        <header class="flex flex-wrap items-center justify-between gap-2">
            <h2 class="font-nav text-base font-semibold tracking-tight">{{ __('Notes & photos') }}</h2>
            <a class="font-medium text-wall-teal hover:underline" href="{{ route('leads.show', $lead) }}#lead-notes">{{ __('All lead notes') }}</a>
        </header>
        @can('create', [\App\Models\Note::class, $lead])
            <form wire:submit="addVisitNote({{ $visit->id }})" class="space-y-3">
                <flux:textarea wire:model="noteBody" rows="3" :label="__('Staff note')" :placeholder="__('Add a detail from the walkthrough…')" :maxlength="\App\Actions\Notes\AddNote::MAX_LENGTH" />
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <p class="text-xs text-zinc-600">{{ __('Staff only · Cannot be edited after saving') }}</p>
                    <flux:button type="submit" size="sm">{{ __('Save note') }}</flux:button>
                </div>
            </form>
        @endcan
        @foreach ($notes as $note)
            <div class="space-y-1 border-t border-zinc-200 pt-3" wire:key="visit-note-{{ $note->id }}">
                <p class="text-xs text-zinc-600">{{ $note->author?->name ?? __('Unknown') }} · <x-local-time :at="$note->created_at" /></p>
                <p class="whitespace-pre-line">{{ $note->body }}</p>
            </div>
        @endforeach
        <div class="space-y-3 border-t border-zinc-200 pt-4" data-test="visit-files">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <h3 class="inline-flex items-center gap-2 font-semibold">
                    <flux:icon.camera class="size-4 text-wall-teal" /> {{ __('Estimate photos & files') }}
                </h3>
                <a class="inline-flex min-h-9 items-center gap-1 font-medium text-wall-teal hover:underline" href="{{ $media['url'] ?? $estimateUrl }}">
                    {{ $media === null ? __('Open estimates') : ($media['editable'] ? __('Manage estimate photos') : __('View in estimate')) }}
                    <flux:icon.arrow-right class="size-4" />
                </a>
            </div>
            @if ($media)
                @if (count($media['choices']) > 1)
                    <flux:select wire:change="$set('visitOptionId', $event.target.value)" :aria-label="__('Estimate for photos and files')" data-test="visit-file-option">
                        @foreach ($media['choices'] as $id => $label)
                            <flux:select.option :value="$id" :selected="$id === $media['selected']">{{ $label }}</flux:select.option>
                        @endforeach
                    </flux:select>
                @else
                    <p class="text-xs font-medium text-zinc-600">{{ $media['choices'][$media['selected']] }}</p>
                @endif
                <div wire:key="visit-files-{{ $media['selected'] }}" wire:loading.class="opacity-50" wire:target="visitOptionId" class="space-y-2">
                    @include('partials.estimate-media-gallery', ['files' => $media['files'], 'showAudience' => true])
                    @if ($media['more'])
                        <a class="inline-flex py-1 font-medium text-wall-teal hover:underline" href="{{ $media['url'] }}">{{ __('See all files in estimate') }}</a>
                    @elseif ($media['files']->isEmpty())
                        <p class="text-sm text-zinc-600">{{ __('No files attached to this option yet.') }}</p>
                    @endif
                </div>
                <p class="text-xs text-zinc-600">{{ __('Open the editor for room and line item files.') }}</p>
            @else
                <p class="text-sm text-zinc-600">
                    @if ($visit->stands() && auth()->user()->can('create', [\App\Models\Estimate::class, $lead]))
                        {{ __('Start an estimate for this visit to attach photos and choose who can see them.') }}
                    @else
                        {{ __('No estimate files available for this visit.') }}
                    @endif
                </p>
            @endif
        </div>
    </section>
</div>
