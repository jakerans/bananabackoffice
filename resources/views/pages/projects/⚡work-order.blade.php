<?php

use App\Actions\Projects\SendWorkOrder;
use App\Actions\Projects\SetCrewArrival;
use App\Enums\ColorApprovalMethod;
use App\Livewire\Concerns\OpensCustomerJob;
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
    use OpensCustomerJob;

    private const string JOB_ABILITY = 'viewPayouts';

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

    public function mount(Project $project, WorkPackage $workPackage, ?int $journeyAccountId = null): void
    {
        $this->openCustomerJob($project, $journeyAccountId);
        abort_unless($workPackage->project_id === $project->id, 404);
        $this->packageId = $workPackage->id;
        $context = ProjectQueueReturn::parameters(request()->query(), Auth::user());
        $source = route('customers.journey', ['account' => $project->account_id, 'project' => $project->id, 'stage' => 'production', ...$context]);
        $this->returnUrl = $source.'#work-package-'.$workPackage->id;
        $this->colorsUrl = url()->query($source, ['work_order' => $workPackage->id]).'#project-step-colors';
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

<section class="mx-auto flex w-full max-w-7xl flex-col gap-4 print:block print:max-w-none" data-test="work-order-page" x-data="{ panel: 'staff' }">
    @php
        $project = $this->project;
        $package = $this->package;
        $order = $this->order;
        $copy = $this->document;
        $walkthrough = $order === null ? null : $this->walkthrough;
        $delivered = $order !== null && $order->lastSent?->crew_copy_number === $copy->number && ! $order->changedSinceSent();
    @endphp

    <header class="flex flex-wrap items-center justify-between gap-3 print:hidden">
        <div class="min-w-0 wrap-anywhere">
            <a class="inline-flex items-center gap-1 text-sm font-medium text-wall-teal hover:underline" href="{{ $returnUrl }}" wire:navigate>
                <flux:icon.arrow-left class="size-4" /> {{ __('Back to :job', ['job' => $project->title]) }}
            </a>
            <div class="mt-2 flex flex-wrap items-center gap-3">
                <h1 class="font-nav text-2xl font-bold tracking-tight text-ink sm:text-3xl">{{ __('Work order') }}</h1>
                @if ($order)
                    <flux:badge size="sm" :color="$order->canBeSent() ? 'emerald' : 'amber'">
                        {{ $delivered ? __('Delivered') : ($order->canBeSent() ? __('Ready to send') : __('Draft')) }}
                    </flux:badge>
                @endif
            </div>
            <p class="mt-1 text-sm text-zinc-600">{{ $project->customerAndJobNumber() }} · {{ $package->name }}</p>
        </div>
        @if ($order)
            <div class="flex flex-wrap gap-2">
                <flux:button x-show="panel === 'staff' || panel === 'history'" variant="primary" icon="document-text" x-on:click="panel = 'crew'" data-test="preview-crew-copy">{{ __('Preview crew copy') }}</flux:button>
                <div class="flex flex-wrap gap-2" x-cloak x-show="panel === 'crew' || panel === 'phone'">
                    <flux:button icon="printer" x-data="{ preparing: false }" x-bind:disabled="preparing"
                        x-on:click="preparing = true; try { await Promise.all(Array.from(document.querySelectorAll('.crew-document img'), image => image.decode().catch(() => {}))); window.print() } finally { preparing = false }"
                        data-test="print-work-order"><span x-show="!preparing">{{ __('Print') }}</span><span x-cloak x-show="preparing">{{ __('Preparing photos…') }}</span></flux:button>
                    <flux:button icon="arrow-down-tray" :href="route('projects.work-order.pdf', [$project, $package])" data-test="download-work-order">{{ __('Download PDF') }}</flux:button>
                </div>
            </div>
        @endif
    </header>

    @if ($order === null)
        <div class="production-card" data-test="work-order-none">
            <flux:text>{{ __('This work is not given to a subcontractor, so it has no work order.') }}</flux:text>
        </div>
    @else
        <nav class="production-tabs print:hidden" aria-label="{{ __('Work order views') }}">
            @foreach (['staff' => __('Staff workspace'), 'crew' => __('Crew copy'), 'phone' => __('Phone view'), 'history' => __('Delivery history')] as $key => $label)
                <button type="button" x-bind:aria-pressed="panel === '{{ $key }}'" x-on:click="panel = '{{ $key }}'" data-test="order-view-{{ $key }}">{{ $label }}</button>
            @endforeach
        </nav>
        @unless ($order->canBeSent())
            <div class="print:hidden">
                <flux:callout icon="exclamation-triangle" color="amber" data-test="work-order-missing">
                    <flux:callout.text>{{ __('It cannot be sent yet. It still needs :things.', ['things' => implode(', ', array_map(fn (string $thing): string => __($thing), $order->missing()))]) }}</flux:callout.text>
                    @if ($order->colors === null && $this->mayRecord)
                        <flux:link :href="$colorsUrl" wire:navigate>{{ __('Review colors') }}</flux:link>
                    @endif
                    @if (! $order->award->matches($package) && $this->mayRecord)
                        <flux:link :href="$returnUrl" wire:navigate>{{ __('Go to package to record acceptance') }}</flux:link>
                    @endif
                </flux:callout>
            </div>
        @endunless
        @include('partials.work-order-staff')

        <section x-show="panel === 'history'" x-cloak class="production-card print:hidden" data-test="work-order-history">
            <h2 class="production-title">{{ __('Delivery history') }}</h2>
            <ul class="mt-4 divide-y divide-zinc-200 border-t border-zinc-200">
                @forelse ($package->workOrdersSent()->get() as $delivery)
                    <li wire:key="delivery-{{ $delivery->id }}" class="flex flex-wrap items-center justify-between gap-3 py-3">
                        <div>
                            <p class="font-semibold">{{ $delivery->crew_copy_number === null ? __('Unnumbered copy') : __('Crew copy :number', ['number' => $delivery->crew_copy_number]) }}</p>
                            <p class="text-zinc-600">{{ $delivery->sent_on->format('M j, Y') }} · {{ __($delivery->method->label()) }} · {{ $delivery->sent_by_name ?? __('Unknown') }}</p>
                        </div>
                        <p>{{ \App\Models\WorkPackageWindow::describe($delivery->first_day, $delivery->last_day) }}</p>
                    </li>
                @empty
                    <li class="py-4 text-zinc-600">{{ __('No deliveries recorded for this package.') }}</li>
                @endforelse
            </ul>
        </section>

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
        <div class="crew-preview print:block!" x-cloak x-show="panel === 'crew' || panel === 'phone'" x-bind:class="{ 'is-phone': panel === 'phone' }">
            @include('partials.work-order-document', ['order' => $order, 'showPay' => true, 'crewPhotos' => $this->crewPhotos])
        </div>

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
