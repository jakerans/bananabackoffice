@props(['leadsUrl', 'customersUrl'])

@php
    $searchLeads = $leadsUrl && (! $customersUrl || ! request()->routeIs('customers', 'customers.*'));
    $label = $searchLeads ? __('Search leads') : __('Search customers');
@endphp

@if ($leadsUrl || $customersUrl)
    <form method="GET" role="search" action="{{ $searchLeads ? $leadsUrl : $customersUrl }}"
        {{ $attributes->class('items-center gap-2 rounded-lg border border-zinc-300 bg-white px-3 text-sm focus-within:ring-2 focus-within:ring-wall-teal dark:border-white/15 dark:bg-white/10 dark:focus-within:ring-banana') }}>
        @if ($searchLeads)
            <input type="hidden" name="view" value="all" />
        @endif
        <flux:icon.magnifying-glass class="size-4 shrink-0 opacity-80" />
        <input type="search" name="search" aria-label="{{ $label }}" placeholder="{{ $label }}"
            class="h-10 w-full min-w-0 bg-transparent outline-none placeholder:text-zinc-600 lg:h-9 dark:placeholder:text-white/85" />
    </form>
@endif
