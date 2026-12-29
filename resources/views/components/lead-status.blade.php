@props([
    'status',
    'pill' => false,
])

@php
    use App\Enums\LeadStatus;

    $color = match ($status) {
        LeadStatus::New => $pill ? 'blue' : 'amber',
        LeadStatus::Working => 'sky',
        LeadStatus::Qualified => 'green',
        LeadStatus::AppointmentBooked => $pill ? 'teal' : 'indigo',
        LeadStatus::AppointmentCancelled => 'rose',
        LeadStatus::AppointmentRun => $pill ? 'violet' : 'teal',
        LeadStatus::Sold => 'emerald',
        LeadStatus::Lost => 'zinc',
        LeadStatus::Nurture => $pill ? 'amber' : 'purple',
        LeadStatus::Disqualified => 'zinc',
    };
@endphp

{{-- The word carries the meaning; the color only reinforces it. --}}
<flux:badge size="sm" :color="$color" :rounded="$pill" {{ $attributes->class(['gap-1.5 px-2.5! whitespace-normal! before:size-1.5 before:shrink-0 before:rounded-full before:bg-current' => $pill]) }}>{{ $status->label() }}</flux:badge>
