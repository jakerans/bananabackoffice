@use('App\Enums\RateMeasure')
@use('App\Support\Money')
@use('App\Support\Pricing\EstimateText')
@use('App\Support\Projects\EstimateWorkOrder')

<flux:modal name="estimate-room" class="quote-dialog quote-wide" :closable="false" :dismissible="false" wire:cancel="cancelRoom">
    @if ($roomDetails)
        @php
            $figures = $this->roomPrice;
            $visibleRows = collect($figures->surfaces)->filter(fn ($row, $index) => ! in_array($roomRows[$index]['attributes']['scope_status'], ['archived', 'deleted'], true));
            $included = $visibleRows->filter(fn ($row) => $row->isCounted);
            $focused = $roomFocus === null ? null : $visibleRows->first(fn ($row, $index) => $roomRows[$index]['origin'] === $roomFocus);
            $summary = $focused?->input->rate->customerName() ?? $this->roomSummary;
            $descriptions = $focused ? collect([$focused->input->areaDescription]) : $included->map(fn ($row) => $row->input->areaDescription)->push($roomDetails['description'] ?? null);
            $descriptions = $descriptions->filter()->unique();
        @endphp
        <div class="quote-content pt-0!" wire:key="overview-{{ $roomId ?? 'new' }}" data-test="room-overview">
            <div class="-mx-4 flex flex-wrap justify-between gap-3 border-b border-slate-200 px-4 py-2 text-base leading-[1.4] lg:gap-6 lg:py-1">
                <div @class(['min-w-0 flex-1 basis-48 wrap-anywhere', 'lg:max-w-fit' => $descriptions->isEmpty()])>
                    <h2 class="font-medium">{{ $roomDetails['name'] }}</h2>
                    @if ($summary)
                        <div data-test="room-summary">{{ $summary }}</div>
                    @endif
                    @if ($descriptions->isNotEmpty())
                        <div x-data="{
                            expanded: false, truncated: false, observer: null,
                            init() {
                                this.observer = new ResizeObserver(([{ target }]) => {
                                    if (!this.expanded && target.clientHeight) this.truncated = target.scrollHeight > target.clientHeight
                                })
                                this.observer.observe(this.$refs.description)
                            },
                            destroy() { this.observer.disconnect() }
                        }">
                            <div x-ref="description" x-bind:class="{ 'max-h-[2.8em] overflow-hidden': !expanded, 'mask-b-from-50% mask-b-to-100%': truncated && !expanded }">
                                @foreach ($descriptions as $description)
                                    <div class="estimate-prose">{{ EstimateText::html($description) }}</div>
                                @endforeach
                            </div>
                            <button x-show="truncated" x-cloak type="button" class="block text-sm text-(--quote-muted) hover:underline" x-on:click="expanded = !expanded" x-bind:aria-expanded="expanded">
                                <span x-show="!expanded">{{ __('(See More)') }}</span><span x-show="expanded">{{ __('(See Less)') }}</span>
                            </button>
                        </div>
                    @endif
                    <div class="flex flex-wrap gap-x-1 text-sm">
                        @foreach (['width' => __('Width'), 'length' => __('Length'), 'height' => __('Height')] as $dimension => $label)
                            <span><span class="font-medium">{{ $label }}:</span> {{ $roomDetails[$dimension] }}{{ __('ft') }}</span>
                        @endforeach
                    </div>
                </div>
                <button type="button" wire:click="editRoomDetails" data-test="edit-room-details" class="inline-flex items-center self-center gap-2 py-2 font-medium text-(--quote-muted) hover:underline lg:me-auto lg:w-24">
                    <flux:icon.pencil variant="micro" /> {{ __('Edit') }}
                </button>
                <dl class="grid w-full content-center gap-1 tabular-nums sm:w-[210px] sm:border-s sm:border-slate-200 sm:ps-6 [&>div]:flex [&>div]:items-center [&>div]:justify-between">
                    <div>
                        <dt class="font-medium">{{ __('Area Price') }}</dt>
                        <dd>{{ Money::format($figures->totalCents(), true) }}</dd>
                    </div>
                    <div>
                        <dt class="font-medium">{{ __('Area Hours') }}</dt>
                        <dd>{{ EstimateWorkOrder::quantity($figures->hours + $figures->prepHours) }}</dd>
                    </div>
                </dl>
            </div>

            @foreach ([false, true] as $optional)
                @php
                    $sectionRows = $optional ? $visibleRows->reject(fn ($row) => $row->isCounted) : $included;
                    $disabled = $optional && $roomStatus !== 'included';
                @endphp
                <section wire:key="room-table-{{ (int) $optional }}" @class(['-mx-2 min-w-0', 'mt-4' => ! $optional, 'mt-8 mb-16' => $optional])>
                    <h3 class="mb-3 flex items-center gap-3 text-base font-medium">
                        {{ $optional ? __('Options') : __('Estimate') }}
                        <flux:tooltip :content="$optional ? __('Customers can add this work to their estimate.') : __('This work is included in the area price.')">
                            <button type="button" class="text-(--quote-blue)" aria-label="{{ $optional ? __('About options') : __('About included work') }}">
                                <flux:icon.question-mark-circle variant="micro" />
                            </button>
                        </flux:tooltip>
                    </h3>
                    <div class="relative overflow-x-auto rounded-t">
                        <table class="room-table w-full text-right text-base tabular-nums [&_td]:px-2 [&_td]:py-1 [&_th]:px-2 [&_th]:py-2 [&_th]:font-medium">
                            <thead @class(['h-9 text-[13px]', 'bg-(--quote-blue) text-white' => ! $optional, 'bg-[#eef1f6]' => $optional])>
                                <tr>
                                    <th scope="col" class="ps-4! text-left min-[961px]:w-1/5">{{ __('Description') }}</th>
                                    @foreach (['Qty' => '8%', 'Prep (hr)' => '9%', 'Painting (hr)' => '12.5%', 'Total (hr)' => '9.5%', 'Materials ($)' => '12%', 'Labor ($)' => '12.5%', 'Total ($)' => '12%'] as $column => $width)
                                        <th scope="col" class="whitespace-nowrap min-[961px]:w-(--column-width)" style="--column-width: {{ $width }}">{{ __($column) }}</th>
                                    @endforeach
                                    <th scope="col" class="w-11"><span class="sr-only">{{ __('Actions') }}</span></th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-slate-200">
                                @foreach ($sectionRows as $index => $figure)
                                    @php
                                        $rate = $figure->input->rate;
                                        $status = $roomRows[$index]['attributes']['scope_status'];
                                    @endphp
                                    <tr wire:key="room-substrate-{{ $index }}-{{ $status }}" class="hover:bg-slate-50 [&>td:not(:last-child)]:cursor-pointer"
                                        x-on:click="if ($event.target.matches('td:not(:last-child)') && !window.getSelection()?.toString()) $el.querySelector('[data-edit-substrate]').click()">
                                        <td class="ps-4! text-left">
                                            <button type="button" class="w-full text-left hover:text-(--quote-blue)" data-edit-substrate wire:click="editRoomSurface({{ $index }})">
                                                <span>{{ $rate->customerName() }}</span>
                                                @if ($status === 'added') <span class="ms-1 text-xs text-(--quote-blue)">{{ __('Added Option') }}</span> @endif
                                                <span class="block text-sm text-(--quote-muted)">
                                                    {{ $rate->name }} - {{ EstimateWorkOrder::quantity($figure->amount) }}{{ $rate->measure === RateMeasure::Count ? '' : str_replace(' ', '', $rate->measure->unit()) }}
                                                </span>
                                            </button>
                                            <details class="room-breakdown mt-1 text-xs text-slate-600">
                                                <summary class="cursor-pointer text-[#0969ed]">{{ __('Details') }}</summary>
                                                <dl class="mt-1 space-y-1">
                                                    @foreach ([
                                                        'Qty' => EstimateWorkOrder::quantity($figure->amount),
                                                        'Prep (hr)' => EstimateWorkOrder::quantity($figure->prepHours),
                                                        'Painting (hr)' => EstimateWorkOrder::quantity($figure->hours),
                                                        'Materials' => Money::format($figure->materialsCents, true),
                                                        'Labor' => Money::format($figure->workCents, true),
                                                    ] as $label => $value)
                                                        <div class="flex flex-wrap justify-between gap-x-2"><dt>{{ __($label) }}</dt><dd>{{ $value }}</dd></div>
                                                    @endforeach
                                                </dl>
                                            </details>
                                        </td>
                                        <td>{{ $rate->measure === RateMeasure::Count ? EstimateWorkOrder::quantity($figure->amount) : '' }}</td>
                                        <td>{{ $figure->prepHours ? EstimateWorkOrder::quantity($figure->prepHours) : '' }}</td>
                                        <td>{{ EstimateWorkOrder::quantity($figure->hours) }}</td>
                                        <td>{{ EstimateWorkOrder::quantity($figure->hours + $figure->prepHours) }}</td>
                                        <td>{{ number_format($figure->materialsCents / 100, 2) }}</td>
                                        <td>{{ number_format($figure->workCents / 100, 2) }}</td>
                                        <td aria-label="{{ Money::format($figure->totalCents(), true) }}">{{ number_format($figure->totalCents() / 100, 2) }}</td>
                                        <td>
                                            <flux:dropdown position="bottom" align="end">
                                                <flux:button size="sm" variant="ghost" icon="ellipsis-horizontal" :aria-label="__('Actions for :name', ['name' => $rate->name])" />
                                                <flux:menu>
                                                    <flux:menu.item wire:click="editRoomSurface({{ $index }})">{{ __('Edit') }}</flux:menu.item>
                                                    @if ($roomStatus === 'included')
                                                        @if ($status !== 'included')
                                                            <flux:menu.item wire:click="moveRoomSurface({{ $index }}, 'included')">{{ __('Move to Estimate') }}</flux:menu.item>
                                                        @endif
                                                        @if ($status !== 'optional')
                                                            <flux:menu.item wire:click="moveRoomSurface({{ $index }}, 'optional')">{{ $status === 'added' ? __('Move to Options') : __('Make Option') }}</flux:menu.item>
                                                        @endif
                                                    @endif
                                                    <flux:menu.item wire:click="moveRoomSurface({{ $index }}, 'archived')">{{ __('Archive') }}</flux:menu.item>
                                                    <flux:menu.item wire:click="duplicateRoomSurface({{ $index }})">{{ __('Duplicate') }}</flux:menu.item>
                                                    <flux:menu.separator />
                                                    <flux:menu.item variant="danger" wire:click="confirmRoomRemoval({{ $index }})">{{ __('Delete') }}</flux:menu.item>
                                                </flux:menu>
                                            </flux:dropdown>
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                            <tfoot>
                                <tr><td colspan="9" class="p-0!">
                                    <button type="button" wire:click="addRoomSurface({{ $optional ? 'true' : 'false' }})" wire:loading.attr="disabled"
                                        data-test="{{ $optional ? 'room-add-option' : 'room-add-substrate' }}" @disabled($disabled)
                                        class="flex min-h-11 w-full items-center justify-center gap-2 rounded border-2 border-dashed border-(--quote-border) font-medium text-(--quote-blue) hover:bg-blue-50 disabled:cursor-not-allowed disabled:opacity-50">
                                        <flux:icon.plus variant="micro" /> {{ __('Add Substrate') }}
                                    </button>
                                    @if ($disabled)
                                        <p class="mt-2 text-center text-xs text-slate-500">{{ __('This entire area is an option. Move it to Estimate to offer individual substrates.') }}</p>
                                    @endif
                                </td></tr>
                                @unless ($optional)
                                    <tr class="h-14">
                                        <td class="ps-4! text-left text-sm">{{ __('TOTAL') }}</td>
                                        <td></td>
                                        <td>{{ $figures->prepHours ? EstimateWorkOrder::quantity($figures->prepHours) : '' }}</td>
                                        <td>{{ EstimateWorkOrder::quantity($figures->hours) }}</td>
                                        <td>{{ EstimateWorkOrder::quantity($figures->hours + $figures->prepHours) }}</td>
                                        <td>{{ number_format($figures->materialsCents / 100, 2) }}</td>
                                        <td>{{ number_format($figures->workCents / 100, 2) }}</td>
                                        <td>{{ number_format($figures->totalCents() / 100, 2) }}</td>
                                        <td></td>
                                    </tr>
                                @endunless
                            </tfoot>
                        </table>
                    </div>
                </section>
            @endforeach
            @foreach (['client_note' => __('Client Note'), 'crew_note' => __('Crew Note')] as $field => $label)
                @if (filled($roomDetails['notes'][$field] ?? null))
                    <section wire:key="room-{{ $field }}" class="text-sm">
                        <h3 class="font-medium">{{ $label }}</h3>
                        <div class="estimate-prose mt-1">{{ EstimateText::html($roomDetails['notes'][$field]) }}</div>
                    </section>
                @endif
            @endforeach
            @include('partials.estimate-media', ['forRoom' => true])
            <flux:error name="room" />
        </div>
        <div class="quote-footer">
            <div class="flex items-center gap-2">
                <flux:button type="button" wire:click="cancelRoom" variant="ghost" class="ps-1! text-base! text-(--quote-muted)!">{{ __('Cancel') }}</flux:button>
                @if ($roomId)
                    @include('partials.estimate-item-navigation', ['line' => false])
                @endif
            </div>
            <flux:button type="button" wire:click="commitRoom" variant="primary" class="h-[42px]! rounded! text-base!" data-test="save-area">{{ $roomId === null ? __('Add Area') : __('Done') }}</flux:button>
        </div>
    @endif
</flux:modal>

<flux:modal name="estimate-room-notes" class="quote-dialog max-w-[728px]!" :closable="false"
    x-on:close="$flux.modal('estimate-room').show()" aria-labelledby="room-notes-title">
    <form wire:submit="stageRoomNotes" data-test="room-notes">
        <h2 class="quote-heading min-h-[45px]! py-2!" id="room-notes-title">{{ __('Notes') }}</h2>
        <div class="quote-content space-y-4 pb-8! [&_.estimate-prose]:min-h-[87px]!">
            <x-estimate-rich-text wire:model="roomNotes.client_note" :label="__('Client Note')" />
            <flux:separator />
            <x-estimate-rich-text wire:model="roomNotes.crew_note" :label="__('Crew Note')" />
        </div>
        <div class="quote-footer">
            <flux:modal.close>
                <flux:button type="button" variant="ghost" icon="chevron-left" class="ps-0! text-base! text-(--quote-muted)!" data-test="room-notes-back">{{ __('Back') }}</flux:button>
            </flux:modal.close>
            <flux:button type="submit" variant="primary" class="h-[42px]! rounded! text-base!" data-test="room-notes-confirm">{{ __('Confirm') }}</flux:button>
        </div>
    </form>
</flux:modal>

<x-confirmation-modal
    name="estimate-room-remove"
    :title="__('Delete substrate?')"
    :description="__('Saving this area will delete the selected substrate. Cancel the area to discard this change.')"
    action="deleteRoomSurface"
    :confirm-label="__('Delete')"
    confirm-test="confirm-room-remove"
/>
