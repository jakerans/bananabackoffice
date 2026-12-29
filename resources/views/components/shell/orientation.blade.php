@props(['shell', 'destination' => null, 'pageTitle' => ''])

@if ($pageTitle !== '' && ! request()->routeIs('dashboard'))
    <nav aria-label="{{ __('Breadcrumb') }}" class="mx-auto mb-3 w-full max-w-7xl print:hidden" data-test="page-orientation">
        <ol class="flex flex-wrap items-center gap-x-2 gap-y-1 text-sm leading-5 text-zinc-600">
            @foreach ($shell->pageParents($destination) as $parent)
                <li class="flex min-w-0 items-center gap-2">
                    <a href="{{ $parent['url'] }}" wire:navigate class="break-words rounded-sm font-medium text-wall-teal underline-offset-4 hover:underline focus-visible:outline-2 focus-visible:outline-wall-teal">{{ $parent['label'] }}</a>
                    <flux:icon.chevron-right variant="micro" class="size-3.5 text-zinc-500" />
                </li>
            @endforeach
            <li aria-current="page" class="min-w-0 font-medium wrap-anywhere text-ink">{{ $pageTitle }}</li>
        </ol>
    </nav>
@endif
