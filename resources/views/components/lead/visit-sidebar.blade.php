@props(['lead', 'visit', 'contact', 'phone', 'email', 'editorUrl', 'estimateUrl', 'estimates'])

<aside class="min-w-0 space-y-5" aria-label="{{ __('Visit details') }}">
    <section class="space-y-4 rounded-xl border border-zinc-200 bg-card p-4 shadow-sm sm:p-5">
        <h2 class="font-nav text-base font-semibold tracking-tight">{{ __('Contact & property') }}</h2>
        @if ($contact?->fullName())
            <p class="font-medium">{{ $contact->fullName() }}</p>
        @endif
        <dl class="space-y-3">
            @if ($phone)
                <div class="relative ps-7">
                    <dt class="text-xs text-zinc-600">
                        <flux:icon.phone class="absolute start-0 size-4 text-wall-teal" />
                        {{ __('Phone') }}
                    </dt>
                    <dd><a href="tel:{{ $contact?->phone_normalized ?? $contact?->phone ?? $lead->inquiry_phone_normalized ?? $lead->inquiry_phone }}" class="font-medium text-wall-teal hover:underline">{{ $phone }}</a></dd>
                </div>
            @endif
            @if ($email)
                <div class="relative ps-7">
                    <dt class="text-xs text-zinc-600">
                        <flux:icon.envelope class="absolute start-0 size-4 text-wall-teal" />
                        {{ __('Email') }}
                    </dt>
                    <dd><a href="mailto:{{ $email }}" class="font-medium text-wall-teal hover:underline">{{ $email }}</a></dd>
                </div>
            @endif
            <div class="relative ps-7">
                <dt class="text-xs text-zinc-600">
                    <flux:icon.map-pin class="absolute start-0 size-4 text-wall-teal" />
                    {{ $visit->property->label ?: __('Service address') }}
                </dt>
                <dd class="font-medium">{{ $visit->property->address }}</dd>
            </div>
        </dl>
        <div class="flex items-center gap-3 border-t border-zinc-200 pt-4">
            <span class="grid size-9 shrink-0 place-items-center rounded-full bg-violet-100 text-xs font-semibold text-violet-800">{{ Str::limit(Str::initials($visit->salesperson_name, true), 2, '') }}</span>
            <div>
                <p class="text-xs text-zinc-600">{{ __('Estimator') }}</p>
                <p class="font-semibold">{{ $visit->salesperson_name }} @if ($visit->salesperson_id === auth()->id()) · {{ __('You') }} @endif</p>
            </div>
        </div>
    </section>
    <section class="space-y-4 rounded-xl border border-zinc-200 bg-card p-4 shadow-sm sm:p-5">
        <header class="flex flex-wrap items-center justify-between gap-2">
            <h2 class="font-nav text-base font-semibold tracking-tight">{{ __('Estimate') }}</h2>
            <span class="rounded-full bg-ink/5 px-2 py-1 text-xs font-medium">{{ $estimates->isEmpty() ? __('No active estimate') : trans_choice('{1} 1 estimate|[2,*] :count estimates', $estimates->count()) }}</span>
        </header>
        @foreach ($estimates as $estimate)
            <a href="{{ route('leads.estimate', [$lead, $estimate, 'appointment' => $visit->id]) }}" wire:navigate wire:key="visit-estimate-{{ $estimate->id }}" class="flex items-center justify-between gap-2 font-medium text-wall-teal hover:underline">
                {{ __('Estimate #:number', ['number' => $estimate->id]) }}
                <flux:icon.arrow-right class="size-4" />
            </a>
        @endforeach
        <flux:button class="w-full" :href="$editorUrl ?? $estimateUrl" wire:navigate>
            {{ $editorUrl ? __('Open estimate') : ($visit->stands() && $estimates->isEmpty() && auth()->user()->can('create', [\App\Models\Estimate::class, $lead]) ? __('Build estimate') : __('View estimates')) }}
        </flux:button>
    </section>
</aside>
