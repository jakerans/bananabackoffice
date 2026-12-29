@use('App\Enums\AreaShape')
@use('App\Models\EstimateArea')
@use('App\Support\Money')
@use('App\Support\Pricing\Decimal')
@use('App\Support\Projects\EstimateWorkOrder')

@php
    $includedRooms = collect($sections['included'])->collapse()
        ->filter(fn ($row) => $row['part'] instanceof EstimateArea && ! $row['excluded'])
        ->keyBy('part.id');
    $areaPositions = $this->option->areas->pluck('id')->flip();
@endphp

@if ($editable || $includedRooms->isNotEmpty())
    <section class="space-y-3 rounded-xl border border-zinc-200 bg-card p-4 shadow-sm sm:p-5" data-test="estimate-rooms"
        wire:key="estimate-rooms-{{ $this->option->id }}-{{ md5($includedRooms->keys()->join(',')) }}"
        x-data="{ currentArea: @js($includedRooms->keys()->first()) }">
        <header class="flex flex-wrap items-center justify-between gap-2">
            <h2 class="font-nav text-base font-semibold tracking-tight">{{ __('Rooms & areas') }}</h2>
            @if ($editable)
                <button type="button" class="inline-flex items-center gap-1.5 font-medium text-wall-teal hover:underline" wire:click="newArea" data-test="quick-add-area">
                    <flux:icon.plus variant="micro" /> {{ __('Add area') }}
                </button>
            @endif
        </header>

        @if ($includedRooms->isEmpty())
            <p class="rounded-lg bg-ink/4 p-3 text-zinc-600">{{ __('Add a room or surface to measure and price the work. For a flat fee, add a line item.') }}</p>
        @else
            <div class="flex flex-wrap gap-1.5" role="group" aria-label="{{ __('Included areas') }}">
                @foreach ($includedRooms as $areaId => $row)
                    <button type="button" class="quote-choice-tab" wire:key="room-jump-{{ $areaId }}"
                        x-on:click="currentArea = {{ $areaId }}" x-bind:aria-pressed="currentArea === {{ $areaId }}"
                        aria-controls="workspace-room-{{ $areaId }}" data-test="select-room-{{ $areaId }}">{{ $row['name'] }}</button>
                @endforeach
            </div>
            @foreach ($includedRooms as $areaId => $row)
                @php
                    $room = $row['area'];
                    $measurements = $priced->areas[$areaPositions[$areaId]]->measurements;
                    $fourWalls = $room->shape === AreaShape::Room;
                @endphp
                <div id="workspace-room-{{ $areaId }}" wire:key="workspace-room-{{ $areaId }}" x-cloak x-show="currentArea === {{ $areaId }}" class="space-y-4">
                    <div class="space-y-3 rounded-lg bg-ink/4 p-3.5">
                        <div class="flex flex-wrap items-center justify-between gap-2">
                            <h3 class="font-semibold">{{ $room->name }}</h3>
                            @if ($editable)
                                <button type="button" class="inline-flex items-center gap-1.5 font-medium text-wall-teal hover:underline" wire:click="editArea({{ $areaId }})">
                                    <flux:icon.pencil variant="micro" /> {{ __('Edit area') }}
                                </button>
                            @endif
                        </div>
                        <div class="flex flex-wrap items-center gap-3">
                            <svg aria-hidden="true" viewBox="0 0 136 84" class="mx-auto hidden w-32 shrink-0 text-wall-teal sm:block" stroke="currentColor" stroke-width="1.5" stroke-linejoin="round">
                                @if ($fourWalls)
                                    <path d="M7 31 60 9l69 26v35L60 44 7 66Z" fill="currentColor" fill-opacity=".18" />
                                    <path d="M7 66 60 44l69 26-53 13Z" fill="white" />
                                    <path d="M60 9v35" />
                                    <path d="m18 61 18-7V29l-18 7Z" class="fill-banana/60" />
                                    <path d="m89 29 25 9v15l-25-9Z" fill="white" />
                                @else
                                    <path d="M7 15h122v58H7Z" fill="currentColor" fill-opacity=".18" />
                                    <path d="M8 8h120M8 4v8m120-8v8" />
                                @endif
                            </svg>
                            <dl class="grid min-w-0 flex-1 basis-56 grid-cols-3 gap-2">
                                @foreach (['length' => __('Length'), 'width' => __('Width'), 'height' => __('Height')] as $dimension => $label)
                                    <div>
                                        <dt class="text-xs text-zinc-600">{{ $label }}</dt>
                                        <dd class="mt-1 rounded-md border border-zinc-200 bg-card p-2 font-medium tabular-nums">{{ Decimal::plain($room->{$dimension}) }} {{ __('ft') }}</dd>
                                    </div>
                                @endforeach
                            </dl>
                        </div>
                        <p class="text-xs text-zinc-600">
                            {{ __(':area sq ft walls', ['area' => EstimateWorkOrder::quantity($measurements->wallArea)]) }}
                            @if ($fourWalls)
                                · {{ __(':area sq ft ceiling', ['area' => EstimateWorkOrder::quantity($measurements->ceilingArea)]) }}
                                · {{ __(':length ft around', ['length' => EstimateWorkOrder::quantity($measurements->linearFeet)]) }}
                            @endif
                        </p>
                    </div>
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <h3 class="font-nav font-semibold">{{ __('Surfaces & prep') }}</h3>
                        <strong x-show="prices" class="tabular-nums">{{ Money::format($row['cents'], true) }}</strong>
                    </div>
                    <ul class="divide-y divide-zinc-200 border-y border-zinc-200">
                        @forelse ($row['surfaces'] as $entry)
                            @php
                                $surface = $entry['part'];
                                $figures = $entry['price'];
                                $rate = $surface->rateSnapshot();
                            @endphp
                            <li class="flex items-start justify-between gap-3 py-3" wire:key="room-surface-{{ $surface->id }}">
                                <div class="min-w-0 space-y-1">
                                    @if ($editable)
                                        <button type="button" wire:click="editArea({{ $areaId }}, {{ $surface->id }})" class="inline-flex items-center gap-1.5 text-start font-semibold text-wall-teal hover:underline">
                                            {{ $rate->customerName() }} <flux:icon.pencil variant="micro" />
                                        </button>
                                    @else
                                        <h4 class="font-semibold">{{ $rate->customerName() }}</h4>
                                    @endif
                                    <p class="text-xs text-zinc-600">
                                        @foreach ($surface->productRows() as $product) {{ $product['paint']['name'] }} · @endforeach
                                        @if ($rate->usesCoats) {{ trans_choice(':count coat|:count coats', $surface->coats) }} · @endif
                                        {{ __(':hours h painting', ['hours' => EstimateWorkOrder::quantity($figures->hours)]) }}
                                        · {{ __(':hours h prep', ['hours' => EstimateWorkOrder::quantity($figures->prepHours)]) }}
                                        @if ($figures->gallons > 0) · {{ __(':quantity gal', ['quantity' => EstimateWorkOrder::quantity($figures->gallons)]) }} @endif
                                    </p>
                                </div>
                                <span class="shrink-0 font-medium tabular-nums" x-show="prices">{{ Money::format($figures->totalCents(), true) }}</span>
                            </li>
                        @empty
                            <li class="py-3 text-zinc-600">{{ __('No included surfaces in this area.') }}</li>
                        @endforelse
                    </ul>
                    @if ($editable)
                        <div class="flex flex-wrap items-center justify-between gap-2 font-medium text-wall-teal">
                            <button type="button" wire:click="newSurface({{ $areaId }})" class="inline-flex items-center gap-1 hover:underline">
                                <flux:icon.plus variant="micro" /> {{ __('Add surface') }}
                            </button>
                            <button type="button" wire:click="duplicateWork('{{ $room->scopeKey() }}')" class="inline-flex items-center gap-1 hover:underline">
                                <flux:icon.document-duplicate variant="micro" /> {{ __('Duplicate area') }}
                            </button>
                        </div>
                    @endif
                </div>
            @endforeach
        @endif
        <div class="flex flex-wrap items-center justify-between gap-3 border-t border-zinc-200 pt-3 font-medium text-wall-teal">
            @if ($editable)
                <button type="button" wire:click="newLineItem" class="inline-flex items-center gap-1.5 hover:underline" data-test="quick-add-line">
                    <flux:icon.plus variant="micro" /> {{ __('Add line item') }}
                </button>
            @endif
            <a class="inline-flex items-center gap-1.5 hover:underline" href="#estimate-photos">
                <flux:icon.photo variant="micro" /> {{ __('Photos & files') }}
            </a>
        </div>
    </section>
@endif
