@props(['section', 'shell', 'nested' => true])

<ul aria-label="{{ $section->label }}" @class(['space-y-0.5', 'ms-3 my-1 border-s border-zinc-300 ps-2' => $nested])>
    @foreach ($section->children as $page)
        @continue(! $page->isReachable() || ! $shell->user()->canAny($page->permissions))

        <li>
            <a href="{{ route($page->route) }}" wire:navigate @if ($shell->isCurrent($page)) aria-current="page" @endif
                class="flex min-h-11 items-center rounded-md px-2.5 py-1.5 text-sm font-medium text-zinc-700 hover:bg-zinc-100 focus-visible:outline-2 focus-visible:outline-wall-teal aria-[current=page]:bg-wall-teal/10 aria-[current=page]:font-bold aria-[current=page]:text-ink lg:min-h-9">
                {{ $page->label }}
            </a>
        </li>
    @endforeach
</ul>
