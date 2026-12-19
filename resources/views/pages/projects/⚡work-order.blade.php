<?php

use App\Actions\Projects\SendWorkOrder;
use App\Actions\Projects\SetCrewArrival;
use App\Enums\ColorApprovalMethod;
use App\Models\Project;
use App\Models\WorkPackage;
use App\Support\Projects\ProjectQueueReturn;
use App\Support\Projects\RoughTimeframe;
use App\Support\Projects\WorkOrder;
use App\Support\Projects\WorkOrderCopy;
use App\Support\Projects\WorkOrderPhotos;
use App\Support\Projects\WorkOrderWalkthrough;
use Flux\Flux;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * A Work Package's work order (docs/slice-13-giving-work-plan.md, step 13c;
 * product-architecture.md, 6.6 and 7.2; decision 151, questions 7 to 9): what
 * the subcontractor is to do, when, where, in which colors, and what they are
 * paid. It prints.
 *
 * It shows the payout, so only those who may see payouts open it. The job's
 * address is on it because the work has been given out (7.5). The Production
 * Manager or a manager records that it was sent; Backoffice sends nothing.
 */
return new #[Title('Work order')] class extends Component {
    #[Locked]
    public int $projectId;

    #[Locked]
    public int $packageId;

    #[Locked]
    public string $returnUrl;

    #[Locked]
    public string $colorsUrl;

    public string $workOrderMethod = '';

    #[Locked]
    public ?int $sendingCopy = null;

    /** The day it was sent, as "2026-10-14". */
    public string $workOrderSentOn = '';

    public string $arrivalFrom = '';

    public string $arrivalUntil = '';

    public string $arrivalName = '';

    public string $arrivalPhone = '';

    public function mount(Project $project, WorkPackage $workPackage): void
    {
        $this->authorize('viewPayouts', $project);

        $this->projectId = $project->id;
        $this->packageId = $workPackage->id;
        $context = ProjectQueueReturn::parameters(request()->query(), Auth::user());
        $source = request()->query('via') === 'journey' && Auth::user()->can('viewOnJourney', [$project, $project->account_id])
            ? route('customers.journey', ['account' => $project->account_id, 'project' => $project->id, 'stage' => 'production', ...$context])
            : route('projects.show', ['project' => $project, ...$context]);
        $this->returnUrl = $source.'#work-package-'.$workPackage->id;
        $this->colorsUrl = url()->query($source, ['work_order' => $workPackage->id]).'#project-step-colors';
    }

    #[Computed]
    public function project(): Project
    {
        return Project::query()->with('location')->findOrFail($this->projectId);
    }

    #[Computed]
    public function document(): ?WorkOrderCopy
    {
        $this->authorize('viewPayouts', $this->project);

        return WorkOrderCopy::current($this->projectId, $this->packageId);
    }

    #[Computed]
    public function package(): WorkPackage
    {
        return $this->document?->order->package ?? $this->project->workPackages()->findOrFail($this->packageId);
    }

    #[Computed]
    public function order(): ?WorkOrder
    {
        return $this->document?->order;
    }

    #[Computed]
    public function walkthrough(): ?WorkOrderWalkthrough
    {
        return $this->document?->walkthrough;
    }

    #[Computed]
    public function mayRecord(): bool
    {
        return Auth::user()->can('managePayouts', $this->project);
    }

    /** @return list<array{id: int, name: string, kind: string, source: ?string}> */
    #[Computed]
    public function crewPhotos(): array
    {
        return WorkOrderPhotos::for($this->package);
    }

    #[On('project-photos-changed')]
    public function photosChanged(): void
    {
        unset($this->document, $this->package, $this->order, $this->crewPhotos);
    }

    public function openSent(?int $displayedCopy = null): void
    {
        $this->authorize('managePayouts', $this->project);

        $this->workOrderMethod = '';
        $this->sendingCopy = $displayedCopy ?? $this->document?->number;
        $this->workOrderSentOn = RoughTimeframe::today($this->project->location)->toDateString();
        $this->resetValidation();

        Flux::modal('work-order-sent')->show();
    }

    public function openArrival(): void
    {
        $this->authorize('managePayouts', $this->project);
        $this->arrivalFrom = $this->package->arrival_from ?? '';
        $this->arrivalUntil = $this->package->arrival_until ?? '';
        $this->arrivalName = $this->package->arrival_contact_name ?? '';
        $this->arrivalPhone = $this->package->arrival_contact_phone ?? '';
        $this->resetValidation();
        Flux::modal('crew-arrival')->show();
    }

    public function saveArrival(SetCrewArrival $setCrewArrival): void
    {
        $this->authorize('managePayouts', $this->project);
        $setCrewArrival->handle($this->project, $this->packageId, $this->arrivalFrom, $this->arrivalUntil, $this->arrivalName, $this->arrivalPhone, Auth::user());
        unset($this->package, $this->order, $this->document);
        Flux::modal('crew-arrival')->close();
        Flux::toast(variant: 'success', text: __('Crew arrival details saved.'));
    }

    public function saveSent(SendWorkOrder $sendWorkOrder): void
    {
        $this->authorize('managePayouts', $this->project);
        $this->resetValidation();

        $sendWorkOrder->handle($this->project, $this->packageId, $this->workOrderMethod, $this->workOrderSentOn, Auth::user(), $this->sendingCopy);

        unset($this->package, $this->order, $this->document);

        Flux::modal('work-order-sent')->close();
        Flux::toast(variant: 'success', text: __('Recorded as sent.'));
    }
}; ?>

<section class="mx-auto flex w-full max-w-3xl flex-col gap-4 print:block print:max-w-none" data-test="work-order-page">
    @php
        $project = $this->project;
        $package = $this->package;
        $order = $this->order;
        $copy = $this->document;
        $walkthrough = $order === null ? null : $this->walkthrough;
    @endphp

    <div class="flex flex-wrap items-center justify-between gap-3 print:hidden">
        <flux:link :href="$returnUrl" wire:navigate class="text-sm">&larr; {{ __('Back to :job', ['job' => $project->title]) }}</flux:link>

        @if ($order !== null)
            <div class="flex flex-wrap gap-2">
                <flux:button icon="printer" x-data="{ preparing: false }" x-bind:disabled="preparing"
                    x-on:click="preparing = true; try { await Promise.all(Array.from(document.querySelectorAll('.crew-document img'), image => image.decode().catch(() => {}))); window.print() } finally { preparing = false }"
                    data-test="print-work-order"><span x-show="!preparing">{{ __('Print') }}</span><span x-cloak x-show="preparing">{{ __('Preparing photos…') }}</span></flux:button>
                <flux:button icon="arrow-down-tray" :href="route('projects.work-order.pdf', [$project, $package])" data-test="download-work-order">{{ __('Download PDF') }}</flux:button>
                @if ($this->mayRecord)
                    <flux:button variant="primary" wire:click="openSent({{ $copy->number }})" :disabled="! $order->canBeSent()" data-test="record-work-order-sent">{{ __('Record that the work order was sent') }}</flux:button>
                @endif
            </div>
        @endif
    </div>

    @if ($order === null)
        <div class="rounded-xl border border-zinc-200 bg-card p-5" data-test="work-order-none">
            <flux:text>{{ __('This work is not given to a subcontractor, so it has no work order.') }}</flux:text>
        </div>
    @else
        {{-- Whether it can go out, and whether it has (on screen only). --}}
        <div class="print:hidden">
            @unless ($order->canBeSent())
                <flux:callout icon="exclamation-triangle" color="amber" data-test="work-order-missing">
                    <flux:callout.text>{{ __('It cannot be sent yet. It still needs :things.', ['things' => implode(', ', array_map(fn (string $thing): string => __($thing), $order->missing()))]) }}</flux:callout.text>
                    @if ($order->colors === null && $this->mayRecord)
                        <flux:link :href="$colorsUrl" wire:navigate>{{ __('Review colors') }}</flux:link>
                    @endif
                    @if (! $order->award->matches($package) && $this->mayRecord)
                        <flux:link :href="$returnUrl" wire:navigate>{{ __('Go to package to record acceptance') }}</flux:link>
                    @endif
                </flux:callout>
            @endunless

            @if ($order->colors !== null && $this->mayRecord)
                <flux:link :href="$colorsUrl" wire:navigate>{{ __('View approved colors') }}</flux:link>
            @endif

            @if ($order->lastSent !== null)
                <flux:text class="mt-2 text-sm" data-test="work-order-last-sent">
                    {{ __('Sent :how on :day by :name.', ['how' => mb_strtolower(__($order->lastSent->method->label())), 'day' => $order->lastSent->sent_on->format('M j, Y'), 'name' => $order->lastSent->sent_by_name ?? __('Unknown')]) }}
                    {{ $order->lastSent->crew_copy_number === null ? __('That delivery was an unnumbered copy.') : __('Delivered crew copy :number.', ['number' => $order->lastSent->crew_copy_number]) }}
                    @if ($order->lastSent->crew_copy_number !== $copy->number)
                        <span>{{ __('Current crew copy :number has no recorded delivery.', ['number' => $copy->number]) }}</span>
                    @endif
                    @if ($order->changedSinceSent())
                        <span class="font-medium text-amber-700" data-test="work-order-changed">{{ $order->canBeSent() ? __('The order has changed. Send the updated copy to the crew.') : __('The order has changed since that delivery.') }}</span>
                    @endif
                </flux:text>
            @else
                <flux:text class="mt-2 text-sm" data-test="work-order-not-sent">{{ __('Not sent yet.') }}</flux:text>
            @endif
            @if ($walkthrough === null)
                <flux:text class="mt-2 text-sm" data-test="work-order-walkthrough-missing">
                    {{ __('No walkthrough QR yet. Ask :salesperson to add a shareable video or project link to the Sales handoff.', ['salesperson' => $project->salesperson_name ?: __('Sales')]) }}
                    @can('completeHandoff', $project)
                        <flux:link :href="route('projects.handoff', $project)" wire:navigate>{{ __('Open Sales handoff') }}</flux:link>
                    @endcan
                </flux:text>
            @endif
        </div>

        @php
            $printReference = __('Job #:job · Package #:package', ['job' => $project->id, 'package' => $package->id]).' · '.$copy->label().' · '.($package->revisions_count > 0 ? __('Revision :number', ['number' => $package->revisions_count]) : __('Original'));
            if (! $order->canBeSent()) {
                $printReference .= ' · '.__('Draft');
            }
        @endphp
        <style>
            @page crew-order {
                @bottom-left { content: @json($printReference, JSON_HEX_TAG | JSON_UNESCAPED_UNICODE); font: 8pt Arial, sans-serif; }
                @bottom-right { content: counter(page) " / " counter(pages); font: 8pt Arial, sans-serif; }
            }
        </style>
        @can('managePhotos', $package)
            <details class="rounded-lg border border-zinc-200 bg-card p-3 print:hidden" data-test="manage-work-order-photos">
                <summary class="cursor-pointer text-sm font-medium">{{ __('Add or remove work order photos') }}</summary>
                <div class="mt-3 flex flex-col gap-3">
                    <flux:text size="sm">{{ __('Photos on this package appear in the crew’s printed and downloaded work order.') }}</flux:text>
                    <livewire:pages::projects.photos :attachable="$package" :key="'order-photos-'.$package->id" />
                </div>
            </details>
        @endcan
        @if ($this->mayRecord && ! $package->hasFinished())
            <div class="flex flex-wrap items-center gap-2 print:hidden">
                <flux:button wire:click="openArrival" size="sm">{{ $package->arrival_from === null && $package->arrival_contact_name === null ? __('Set arrival details') : __('Edit arrival details') }}</flux:button>
                @if ($package->arrival_from === null || $package->arrival_contact_name === null)
                    <flux:text size="sm">{{ __('Give the crew an arrival window and someone to call for access.') }}</flux:text>
                @endif
            </div>
        @endif
        @include('partials.work-order-document', ['order' => $order, 'showPay' => true, 'crewPhotos' => $this->crewPhotos])

        @if ($this->mayRecord)
            <flux:modal name="crew-arrival" class="w-full max-w-md">
                <form wire:submit="saveArrival" class="flex flex-col gap-4">
                    <div>
                        <flux:heading size="lg">{{ __('First-day arrival') }}</flux:heading>
                        <flux:subheading>{{ __('These details go on the crew copy for :package. Use local time at the job site and a number you can share with the subcontractor.', ['package' => $package->name]) }}</flux:subheading>
                    </div>
                    <flux:error name="arrival" />
                    <div class="grid gap-3 sm:grid-cols-2">
                        <flux:input type="time" wire:model="arrivalFrom" :label="__('Arrive from')" />
                        <flux:input type="time" wire:model="arrivalUntil" :label="__('Arrive by')" />
                    </div>
                    <flux:input wire:model="arrivalName" :label="__('Arrival and access contact')" :description="__('Who should the crew call when they arrive or need help getting in?')" maxlength="120" />
                    <flux:input type="tel" wire:model="arrivalPhone" :label="__('Contact phone')" maxlength="50" />
                    <div class="flex justify-end gap-2">
                        <flux:modal.close><flux:button type="button" variant="ghost">{{ __('Cancel') }}</flux:button></flux:modal.close>
                        <flux:button type="submit" variant="primary">{{ __('Save arrival details') }}</flux:button>
                    </div>
                </form>
            </flux:modal>
            <flux:modal name="work-order-sent" class="w-full max-w-md">
                <form wire:submit="saveSent" class="flex flex-col gap-5">
                    <flux:error name="workOrder" />

                    <div>
                        <flux:heading size="lg">{{ __('Work order sent') }}</flux:heading>
                        <flux:subheading>{{ __('Record how and when crew copy :number went to :name. Backoffice sends nothing.', ['number' => $sendingCopy, 'name' => $order->award->subcontractor->business_name]) }}</flux:subheading>
                    </div>

                    <div class="grid gap-4 sm:grid-cols-2">
                        <flux:select wire:model="workOrderMethod" :label="__('How')" data-test="work-order-method">
                            <flux:select.option value="">{{ __('Choose how it was sent') }}</flux:select.option>
                            @foreach (ColorApprovalMethod::cases() as $method)
                                <flux:select.option :value="$method->value" wire:key="work-order-method-{{ $method->value }}">{{ __($method->label()) }}</flux:select.option>
                            @endforeach
                        </flux:select>

                        <flux:input wire:model="workOrderSentOn" type="date" :label="__('Day sent')" data-test="work-order-sent-on" />
                    </div>

                    <div class="flex justify-end gap-2">
                        <flux:modal.close>
                            <flux:button type="button" variant="ghost">{{ __('Cancel') }}</flux:button>
                        </flux:modal.close>

                        <flux:button type="submit" variant="primary" data-test="save-work-order-sent">{{ __('Record') }}</flux:button>
                    </div>
                </form>
            </flux:modal>
        @endif
    @endif
</section>
