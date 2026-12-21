@use('App\Support\Money')
@use('App\Support\Projects\EstimateWorkOrder')

<flux:modal name="estimate-room" class="quote-dialog quote-wide" :closable="false" :dismissible="false" wire:cancel="cancelRoom">
    @if ($roomDetails)
        @php
            $figures = $this->roomPrice;
            $visibleRows = collect($figures->surfaces)->filter(fn ($row, $index) => ! in_array($roomRows[$index]['attributes']['scope_status'], ['archived', 'deleted'], true));
            $included = $visibleRows->filter(fn ($row) => $row->isCounted);
            $summary = $this->roomSummary;
        @endphp
        <div class="quote-content space-y-5" data-test="room-overview">
            <div class="flex flex-wrap justify-between gap-5">
                <div class="min-w-0 flex-1 basis-64 wrap-anywhere">
                    <div class="flex flex-wrap items-center gap-3">
                        <h2 class="text-base font-medium">{{ $roomDetails['name'] }}</h2>
                    </div>
                    @if (filled($roomDetails['description'] ?? null) || $summary)
                        <div class="estimate-prose mt-1 text-sm">{{ filled($roomDetails['description'] ?? null) ? \App\Support\Pricing\EstimateText::html($roomDetails['description']) : $summary }}</div>
                    @endif
                    <div class="mt-2 flex flex-wrap gap-x-4 gap-y-1 text-sm text-slate-500">
                        @foreach (['width' => __('Width'), 'length' => __('Length'), 'height' => __('Height')] as $dimension => $label)
                            <span>{{ $label }} <span class="text-[#2e3b51]">{{ $roomDetails[$dimension] }} {{ __('ft') }}</span></span>
                        @endforeach
                    </div>
                </div>
                <button type="button" wire:click="editRoomDetails" data-test="edit-room-details" class="inline-flex items-center self-start gap-1 py-1 text-sm font-medium text-[#0969ed] hover:underline">
                    <flux:icon.pencil-square variant="micro" /> {{ __('Edit') }}
                </button>
                <dl class="grid w-full content-center gap-2 text-base tabular-nums sm:w-56 sm:border-s sm:border-slate-200 sm:ps-5 [&>div]:flex [&>div]:items-center [&>div]:justify-between">
                    <div>
                        <dt class="text-sm text-slate-500">{{ __('Area Price') }}</dt>
                        <dd class="font-medium">{{ Money::format($figures->totalCents(), true) }}</dd>
                    </div>
                    <div>
                        <dt class="text-sm text-slate-500">{{ __('Area Hours') }}</dt>
                        <dd class="font-medium">{{ EstimateWorkOrder::quantity($figures->hours + $figures->prepHours) }}</dd>
                    </div>
                </dl>
            </div>

            @foreach ([false, true] as $optional)
                @php
                    $sectionRows = $optional ? $visibleRows->reject(fn ($row) => $row->isCounted) : $included;
                    $disabled = $optional && $roomStatus !== 'included';
                @endphp
                <section wire:key="room-table-{{ (int) $optional }}" class="min-w-0">
                    <h3 class="mb-2 text-base font-medium">{{ $optional ? __('Options') : __('Estimate') }}</h3>
                    <div class="relative overflow-x-auto rounded border border-[#dce2ea]">
                        <table class="room-table w-full text-right text-sm tabular-nums [&_td]:px-2 [&_td]:py-2 [&_th]:px-2 [&_th]:py-3 [&_th]:font-medium">
                            <thead @class(['border-b border-[#dce2ea] text-[13px]', 'bg-[#0969ed] text-white' => ! $optional, 'bg-[#f2f4f7]' => $optional])>
                                <tr>
                                    <th scope="col" class="w-1/4 ps-4! text-left">{{ __('Description') }}</th>
                                    @foreach (['Qty', 'Prep (hr)', 'Painting (hr)', 'Total (hr)', 'Materials ($)', 'Labor ($)', 'Total ($)'] as $column)
                                        <th scope="col" class="whitespace-nowrap">{{ __($column) }}</th>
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
                                    <tr wire:key="room-substrate-{{ $index }}-{{ $status }}" class="hover:bg-slate-50">
                                        <td class="ps-4! text-left">
                                            <button type="button" class="w-full py-1 text-left hover:text-[#0969ed]" wire:click="editRoomSurface({{ $index }})">
                                                <span class="font-medium">{{ $rate->name }}</span>
                                                @if ($status === 'added') <span class="ms-1 text-xs text-[#0969ed]">{{ __('Added Option') }}</span> @endif
                                                <span class="mt-1 block text-xs text-slate-500">
                                                    {{ $figure->input->paint?->name }}
                                                    @if ($rate->usesCoats)
                                                        {{ trans_choice(':count coat|:count coats', $figure->coats) }}
                                                    @endif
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
                                        <td>{{ EstimateWorkOrder::quantity($figure->amount) }}</td>
                                        <td>{{ EstimateWorkOrder::quantity($figure->prepHours) }}</td>
                                        <td>{{ EstimateWorkOrder::quantity($figure->hours) }}</td>
                                        <td>{{ EstimateWorkOrder::quantity($figure->hours + $figure->prepHours) }}</td>
                                        <td>{{ number_format($figure->materialsCents / 100, 2) }}</td>
                                        <td>{{ number_format($figure->workCents / 100, 2) }}</td>
                                        <td class="font-medium">{{ number_format($figure->totalCents() / 100, 2) }}</td>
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
                                <tr><td colspan="9">
                                    <button type="button" wire:click="addRoomSurface({{ $optional ? 'true' : 'false' }})" wire:loading.attr="disabled"
                                        data-test="{{ $optional ? 'room-add-option' : 'room-add-substrate' }}" @disabled($disabled)
                                        class="flex min-h-10 w-full items-center justify-center gap-1.5 rounded border border-dashed border-blue-300 text-sm font-medium text-[#0969ed] hover:bg-blue-50 disabled:cursor-not-allowed disabled:opacity-50">
                                        <flux:icon.plus variant="micro" /> {{ __('Add Substrate') }}
                                    </button>
                                    @if ($disabled)
                                        <p class="mt-2 text-center text-xs text-slate-500">{{ __('This entire area is an option. Move it to Estimate to offer individual substrates.') }}</p>
                                    @endif
                                </td></tr>
                                <tr class="border-t border-slate-200 font-medium">
                                    <td class="ps-4! text-left">{{ __('TOTAL') }}</td>
                                    <td></td>
                                    <td>{{ EstimateWorkOrder::quantity($sectionRows->sum(fn ($row) => $row->prepHours)) }}</td>
                                    <td>{{ EstimateWorkOrder::quantity($sectionRows->sum(fn ($row) => $row->hours)) }}</td>
                                    <td>{{ EstimateWorkOrder::quantity($sectionRows->sum(fn ($row) => $row->hours + $row->prepHours)) }}</td>
                                    <td>{{ number_format($sectionRows->sum(fn ($row) => $row->materialsCents) / 100, 2) }}</td>
                                    <td>{{ number_format($sectionRows->sum(fn ($row) => $row->workCents) / 100, 2) }}</td>
                                    <td>{{ Money::format((int) $sectionRows->sum(fn ($row) => $row->totalCents()), true) }}</td>
                                    <td></td>
                                </tr>
                            </tfoot>
                        </table>
                    </div>
                </section>
            @endforeach
            @include('partials.estimate-media', ['forRoom' => true])
            <flux:error name="room" />
        </div>
        <div class="quote-footer">
            <flux:button type="button" wire:click="cancelRoom" variant="ghost">{{ __('Cancel') }}</flux:button>
            <flux:button type="button" wire:click="commitRoom" variant="primary" data-test="save-area">{{ $roomId === null ? __('Add Area') : __('Done') }}</flux:button>
        </div>
    @endif
</flux:modal>

<x-confirmation-modal
    name="estimate-room-remove"
    :title="__('Delete substrate?')"
    :description="__('Saving this area will delete the selected substrate. Cancel the area to discard this change.')"
    action="deleteRoomSurface"
    :confirm-label="__('Delete')"
    confirm-test="confirm-room-remove"
/>
