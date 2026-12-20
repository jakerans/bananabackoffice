<?php

use App\Actions\Leads\CaptureLead;
use App\Support\Addresses\AddressCapturePage;
use App\Enums\Permission;
use App\Models\Account;
use App\Models\AccountContact;
use App\Models\Lead;
use App\Models\LeadChannel;
use App\Models\LeadSource;
use App\Models\Location;
use App\Models\MarketingSource;
use App\Models\ProjectSize;
use App\Models\Property;
use App\Models\Service;
use App\Support\Access\CurrentLocation;
use App\Support\Addresses\StructuredAddress;
use App\Support\Contact\PhoneNumber;
use App\Support\Leads\ServiceSelection;
use App\Support\ServiceAreas\PostalCode;
use App\Support\ServiceAreas\ServiceAreaResolver;
use Carbon\CarbonImmutable;
use Flux\Flux;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;

return new #[Title('New lead')] class extends AddressCapturePage {
    public string $name = '';

    public string $phone = '';

    public string $email = '';

    public string $businessName = '';

    public ?int $channelId = null;

    /** @var list<string> */
    public array $serviceIds = [];

    public ?string $primaryServiceId = null;

    public ?int $projectSizeId = null;

    public string $message = '';

    public ?int $marketingSourceId = null;

    public ?int $leadSourceId = null;

    /** An empty value means the Lead is left unrouted. */
    public string $locationId = '';

    /** Whether the person chose the location themselves. A suggestion never overrides that. */
    public bool $locationChosenByHand = false;

    /** Whether the location now selected was put there by a service-area suggestion. */
    public bool $locationWasSuggested = false;

    /** The location whose service area includes the address, when exactly one does. */
    #[Locked]
    public ?int $suggestedLocationId = null;

    /** In the company's timezone, as the browser's date and time field gives it. */
    public string $receivedAt = '';

    /** Identifies this one filling-in of the form, so pressing Save twice records one Lead. */
    #[Locked]
    public string $submissionKey = '';

    #[Locked]
    public int $saveAttempt = 0;

    /** The existing customer this Lead is being recorded for, when it was started from that customer's page. */
    #[Locked]
    public ?int $customerId = null;

    public ?int $customerContactId = null;

    public ?int $customerPropertyId = null;
    /**
     * Mount the component.
     */
    public function mount(): void
    {
        $this->authorize('create', Lead::class);

        $this->submissionKey = (string) Str::uuid();
        $this->leadSourceId = LeadSource::fallback()->id;
        $this->marketingSourceId = MarketingSource::fallback()->id;
        $this->receivedAt = now()->setTimezone(config('app.display_timezone'))->format('Y-m-d\TH:i');
        $this->locationId = $this->defaultLocationId();

        $this->startAddressCapture();

        $this->startFromCustomer(request()->query('customer'));
    }

    /**
     * The existing customer this Lead is for. It must be one the person can see.
     */
    #[Computed]
    public function customer(): ?Account
    {
        return $this->customerId === null
            ? null
            : Account::query()->visibleTo(Auth::user())->notArchived()->find($this->customerId);
    }

    /**
     * @return Collection<int, AccountContact>
     */
    #[Computed]
    public function customerContacts(): Collection
    {
        return $this->customer === null
            ? new Collection
            : $this->customer->contactLinks()
                ->notArchived()
                ->whereHas('contact', fn ($contact) => $contact->whereNull('archived_at'))
                ->with('contact')
                ->orderByDesc('is_primary')
                ->orderBy('id')
                ->get();
    }

    /**
     * @return Collection<int, Property>
     */
    #[Computed]
    public function customerProperties(): Collection
    {
        return $this->customer === null ? new Collection : $this->customer->properties()->notArchived()->orderBy('id')->get();
    }

    /**
     * Start the inquiry from the person chosen, so nothing already known is typed again. It can still be changed.
     */
    public function updatedCustomerContactId(): void
    {
        $contact = $this->customerContacts->firstWhere('contact_id', $this->customerContactId)?->contact;

        if ($contact === null) {
            $this->customerContactId = null;

            return;
        }

        $this->name = (string) $contact->fullName();
        $this->phone = (string) $contact->phone;
        $this->email = (string) $contact->email;
    }

    /**
     * Start the address from the property chosen, exactly as that property holds it.
     */
    public function updatedCustomerPropertyId(): void
    {
        $property = $this->customerProperties->firstWhere('id', $this->customerPropertyId);

        if ($property === null) {
            $this->customerPropertyId = null;
            $this->fillAddress(null);
            $this->propertyAddressChanged();

            return;
        }

        $this->fillAddress(StructuredAddress::ofProperty($property));
        $this->propertyAddressChanged();
    }

    /**
     * When the form was opened from a customer's page, start it from that customer.
     */
    private function startFromCustomer(mixed $requested): void
    {
        if (! is_numeric($requested)) {
            return;
        }

        $this->customerId = (int) $requested;

        // A customer the person cannot see is refused, exactly as its own page would be.
        abort_if($this->customer === null, 403);

        $this->businessName = (string) $this->customer->business_name;

        $primary = $this->customerContacts->first();

        if ($primary !== null) {
            $this->customerContactId = $primary->contact_id;
            $this->updatedCustomerContactId();
        }

        if ($this->customerProperties->count() === 1) {
            $this->customerPropertyId = $this->customerProperties[0]->id;
            $this->updatedCustomerPropertyId();
        }
    }
    /**
     * @return Collection<int, LeadChannel>
     */
    #[Computed]
    public function channels(): Collection
    {
        return LeadChannel::query()->active()->ordered()->get();
    }

    /**
     * @return Collection<int, Service>
     */
    #[Computed]
    public function services(): Collection
    {
        return Service::query()->active()->ordered()->get();
    }

    /**
     * @return Collection<int, ProjectSize>
     */
    #[Computed]
    public function projectSizes(): Collection
    {
        return ProjectSize::query()->ordered()->get();
    }

    /**
     * @return Collection<int, LeadSource>
     */
    #[Computed]
    public function leadSources(): Collection
    {
        return LeadSource::query()->active()->ordered()->get();
    }

    /**
     * @return Collection<int, MarketingSource>
     */
    #[Computed]
    public function marketingSources(): Collection
    {
        return MarketingSource::query()->active()->ordered()->get();
    }

    /**
     * The locations this person may capture a Lead for.
     *
     * @return Collection<int, Location>
     */
    #[Computed]
    public function locations(): Collection
    {
        return Auth::user()->locationsWhere(Permission::ManageLeads);
    }

    /**
     * Only company-wide staff may leave a Lead unrouted.
     */
    #[Computed]
    public function canLeaveUnrouted(): bool
    {
        return Gate::allows('createAt', [Lead::class, null]);
    }

    /**
     * The location whose service area includes the address, if exactly one does.
     */
    #[Computed]
    public function suggestedLocation(): ?Location
    {
        return $this->suggestedLocationId === null ? null : Location::query()->find($this->suggestedLocationId);
    }

    /**
     * The five-digit ZIP of the address on the form, when it has one.
     */
    #[Computed]
    public function addressZip(): ?string
    {
        return PostalCode::normalize($this->structuredAddress()?->postalCode);
    }

    /**
     * A typed phone number that cannot be recognized is still saved; staff are only told.
     */
    #[Computed]
    public function phoneIsUnrecognized(): bool
    {
        return trim($this->phone) !== '' && PhoneNumber::normalize($this->phone) === null;
    }

    /**
     * Earlier inquiries with the same phone or email, limited to Leads this person may already see.
     *
     * @return Collection<int, Lead>
     */
    #[Computed]
    public function earlierInquiries(): Collection
    {
        $phone = PhoneNumber::normalize($this->phone);
        $email = filter_var(trim($this->email), FILTER_VALIDATE_EMAIL) ? CaptureLead::normalizeEmail($this->email) : null;

        if ($phone === null && $email === null) {
            return new Collection;
        }

        return Lead::query()
            ->visibleTo(Auth::user())
            ->where(function ($query) use ($phone, $email): void {
                if ($phone !== null) {
                    $query->orWhere('inquiry_phone_normalized', $phone);
                }

                if ($email !== null) {
                    $query->orWhere('inquiry_email_normalized', $email);
                }
            })
            ->with('location')
            ->orderByDesc('received_at')
            ->limit(5)
            ->get();
    }

    /**
     * Choosing a location by hand is respected: no later suggestion replaces it.
     */
    public function updatedLocationId(): void
    {
        $this->locationChosenByHand = true;
        $this->locationWasSuggested = false;
    }

    /**
     * Record the Lead and open it, so the rest can be filled in as the conversation continues.
     */
    public function save(CaptureLead $captureLead): void
    {
        $lead = $this->capture($captureLead);

        if ($lead !== null) {
            if ($this->customer !== null && $lead->account_id === $this->customerId) {
                $this->redirectRoute('customers.journey', ['account' => $this->customerId, 'lead' => $lead->id, 'stage' => 'lead'], navigate: true);

                return;
            }

            $this->redirectRoute('leads.show', $lead, navigate: true);
        }
    }

    /**
     * Record the Lead and start a fresh form straight away.
     */
    public function saveAndAddAnother(CaptureLead $captureLead): void
    {
        $lead = $this->capture($captureLead);

        if ($lead !== null) {
            Flux::toast(variant: 'success', text: __('Lead saved: :name.', ['name' => $lead->displayName() ?? $lead->displayPhone() ?? $lead->inquiry_email]));

            $this->redirectRoute('leads.create', navigate: true);
        }
    }

    /**
     * When the address changes, suggest the location whose service area includes it.
     *
     * The suggestion comes only from the service areas the business has defined.
     * It selects a location only when the person has not chosen one themselves
     * and is allowed to capture a Lead there. With no single answer, nothing is
     * guessed: a location put there by an earlier suggestion is taken back off.
     */
    protected function propertyAddressChanged(): void
    {
        $address = $this->structuredAddress();
        $suggested = $address === null ? null : app(ServiceAreaResolver::class)->locationFor($address);

        $this->suggestedLocationId = $suggested?->id;

        unset($this->suggestedLocation, $this->addressZip);

        if ($this->locationChosenByHand) {
            return;
        }

        if ($suggested !== null && Gate::allows('createAt', [Lead::class, $suggested])) {
            $this->locationId = (string) $suggested->id;
            $this->locationWasSuggested = true;

            return;
        }

        if ($this->locationWasSuggested) {
            $this->locationId = $this->defaultLocationId();
            $this->locationWasSuggested = false;
        }
    }

    private function capture(CaptureLead $captureLead): ?Lead
    {
        $this->authorize('create', Lead::class);

        $this->saveAttempt++;

        $validated = $this->validate([
            'name' => ['required_without_all:phone,email', 'nullable', 'string', 'max:255'],
            'phone' => ['nullable', 'string', 'max:50'],
            'email' => ['nullable', 'string', 'email', 'max:255'],
            'businessName' => ['nullable', 'string', 'max:255'],
            'channelId' => ['required', 'integer', Rule::exists(LeadChannel::class, 'id')->where('is_active', true)],
            'serviceIds' => ['required', 'array', 'min:1'],
            'serviceIds.*' => ['integer', Rule::exists(Service::class, 'id')->where('is_active', true)],
            'projectSizeId' => ['required', 'integer', Rule::exists(ProjectSize::class, 'id')],
            'message' => ['nullable', 'string', 'max:5000'],
            'leadSourceId' => ['required', 'integer', Rule::exists(LeadSource::class, 'id')->where('is_active', true)],
            'marketingSourceId' => ['required', 'integer', Rule::exists(MarketingSource::class, 'id')->where('is_active', true)],
            'locationId' => ['nullable', 'integer'],
            'receivedAt' => ['required', 'date_format:Y-m-d\TH:i'],
            ...$this->addressRules(),
        ], [
            'name.required_without_all' => __('Enter at least a name, a phone number or an email address.'),
            'email.email' => __('Enter an email address in the format name@example.com.'),
            'channelId.exists' => __('Choose an available channel.'),
            'serviceIds.*.exists' => __('Choose an available service.'),
            'channelId.required' => __('Choose how the inquiry arrived.'),
            'serviceIds.required' => __('Choose at least one service.'),
            'serviceIds.min' => __('Choose at least one service.'),
            'projectSizeId.required' => __('Choose a project size. It is your best judgment, not an estimate.'),
        ], [
            'businessName' => 'business name',
            'channelId' => 'lead channel',
            'serviceIds' => 'services',
            'serviceIds.*' => 'service',
            'projectSizeId' => 'project size',
            'leadSourceId' => 'lead source',
            'marketingSourceId' => 'marketing source',
            'locationId' => 'location',
            'receivedAt' => 'received time',
            'addressLine1' => 'street address',
            'addressLine2' => 'unit',
            'addressCity' => 'city',
            'addressState' => 'state',
            'addressPostalCode' => 'ZIP code',
        ]);

        $location = $this->chosenLocation();

        $receivedAt = CarbonImmutable::createFromFormat('Y-m-d\TH:i', $validated['receivedAt'], config('app.display_timezone'));

        if ($receivedAt->isAfter(now()->addMinute())) {
            $this->addError('receivedAt', __('The received time cannot be in the future.'));

            return null;
        }

        // A second press of Save for the same filling-in of the form does nothing.
        if (! Cache::add('lead-capture:'.$this->submissionKey, true, now()->addMinutes(10))) {
            return null;
        }

        try {
            $account = $this->customerForCapture();
            $property = $this->customerProperties->firstWhere('id', $this->customerPropertyId);
            if ($this->customerPropertyId !== null && $property === null) {
                throw ValidationException::withMessages(['customerPropertyId' => __('That property is no longer available. Choose the address again.')]);
            }
            $address = $property === null ? $this->structuredAddress() : StructuredAddress::ofProperty($property);

            return $captureLead->handle(
                capturedBy: Auth::user(),
                channel: LeadChannel::query()->findOrFail($this->channelId),
                inquiry: [
                    'name' => $this->name,
                    'phone' => $this->phone,
                    'email' => $this->email,
                    'business_name' => $this->businessName,
                    'message' => $this->message,
                ],
                projectSize: ProjectSize::query()->findOrFail($this->projectSizeId),
                services: ServiceSelection::fromIds($this->serviceIds, $this->primaryServiceId),
                location: $location,
                leadSource: LeadSource::query()->findOrFail($this->leadSourceId),
                marketingSource: MarketingSource::query()->findOrFail($this->marketingSourceId),
                receivedAt: $receivedAt->utc(),
                address: $address,
                // Worked out again here, on the server, from the address being saved.
                suggestedLocation: $address === null ? null : app(ServiceAreaResolver::class)->locationFor($address),
                // Only ever a customer this person can see, with one of its own people and places.
                account: $account,
                contact: $this->customerContacts->firstWhere('contact_id', $this->customerContactId)?->contact,
                property: $property,
            );
        } catch (Throwable $exception) {
            // Nothing was recorded, so the form may be submitted again.
            Cache::forget('lead-capture:'.$this->submissionKey);

            throw $exception;
        }
    }

    /**
     * The location chosen on the form, checked against what this person may do.
     *
     * The value comes from the browser, so it is never trusted: an unrouted Lead
     * and each location are authorized here, on the server, every time. A
     * suggestion changes nothing about that.
     */
    /**
     * The customer the Lead is being recorded for, checked again as it is saved.
     */
    private function customerForCapture(): ?Account
    {
        if ($this->customerId === null) {
            return null;
        }

        unset($this->customer, $this->customerContacts, $this->customerProperties);

        abort_if($this->customer === null, 403);

        return $this->customer;
    }

    private function chosenLocation(): ?Location
    {
        if ($this->locationId === '') {
            abort_unless($this->canLeaveUnrouted, 403);

            return null;
        }

        $location = Location::query()->find((int) $this->locationId);

        abort_unless($location !== null && Gate::allows('createAt', [Lead::class, $location]), 403);

        return $location;
    }

    /**
     * Company-wide staff start on "not yet routed". Location staff start on the
     * location they are working in, or their first one.
     */
    private function defaultLocationId(): string
    {
        if ($this->canLeaveUnrouted) {
            return '';
        }

        $current = app(CurrentLocation::class)->context(Auth::user())?->location;

        $default = $current !== null && $this->locations->contains($current) ? $current : $this->locations->first();

        return (string) $default?->id;
    }
}; ?>

<section class="mx-auto flex w-full max-w-3xl flex-col gap-4 sm:gap-6">
    <div>
        <flux:link :href="route('leads')" wire:navigate class="text-sm">&larr; {{ __('Leads') }}</flux:link>
        <div class="mt-2 flex flex-wrap items-center justify-between gap-x-4 gap-y-1">
            <flux:heading size="xl" level="1">{{ __('New lead') }}</flux:heading>
            @if ($customerId === null)
                @can(Permission::ViewAccounts)
                    <flux:link :href="route('customers', ['intake' => 1])" wire:navigate class="py-2 text-sm">{{ __('Find a returning customer') }}</flux:link>
                @endcan
            @endif
        </div>
        <flux:subheading>{{ __('Enter a name, phone number or email address. Choose how the inquiry arrived, at least one service and a project size.') }}</flux:subheading>
    </div>

    <form
        wire:submit="save"
        novalidate
        class="flex min-w-0 flex-col gap-4 sm:gap-6 [&_input]:scroll-mb-28 [&_select]:scroll-mb-28 [&_textarea]:scroll-mb-28"
        x-data
        x-on:focusin="
            const field = $event.target
            if (!$refs.actions.contains(field) && field.getBoundingClientRect().bottom > $refs.actions.getBoundingClientRect().top) {
                field.scrollIntoView({ block: 'center' })
            }
        "
    >
        <x-form-errors prefix="lead" :attempt="$saveAttempt" :targets="['customer' => 'lead-customerContactId']" />

        @if ($this->customer !== null)
            <div class="flex flex-col gap-4 rounded-xl border border-zinc-200 bg-card p-4 sm:p-5" data-test="lead-for-customer">
                <div>
                    <flux:heading size="lg" level="2">{{ __('For :customer', ['customer' => $this->customer->display_name]) }}</flux:heading>
                    <flux:subheading>{{ __('This lead will be linked to this customer. The inquiry below starts from what is already known and can be changed.') }}</flux:subheading>
                </div>

                <div class="grid gap-4 sm:grid-cols-2">
                    <flux:select wire:model.live="customerContactId" id="lead-customerContactId" :label="__('Contact')" data-test="customer-contact">
                        <flux:select.option value="">{{ __('No contact chosen') }}</flux:select.option>
                        @foreach ($this->customerContacts as $link)
                            <flux:select.option :value="$link->contact_id" wire:key="customer-contact-{{ $link->contact_id }}">{{ $link->contact->fullName() ?? __('No name given') }}</flux:select.option>
                        @endforeach
                    </flux:select>

                    <flux:select wire:model.live="customerPropertyId" id="lead-customerPropertyId" :label="__('Which property is this inquiry for?')" :description="__('Confirm the address with the caller.')" data-test="customer-property">
                        <flux:select.option value="">{{ __('A different address or unknown') }}</flux:select.option>
                        @foreach ($this->customerProperties as $property)
                            <flux:select.option :value="$property->id" wire:key="customer-property-{{ $property->id }}">{{ $property->summary() }}</flux:select.option>
                        @endforeach
                    </flux:select>
                </div>

                <flux:error name="customer" />
            </div>
        @endif

        <div class="flex flex-col gap-5 rounded-xl border border-zinc-200 bg-card p-4 sm:p-5">
            <div>
                <flux:heading size="lg" level="2">{{ __('Quick capture') }}</flux:heading>
                <flux:subheading>{{ __('One contact detail is enough. Email alone works.') }}</flux:subheading>
            </div>
            <flux:input wire:model="name" id="lead-name" :label="__('Name')" type="text" autofocus autocomplete="off" data-test="lead-name" />

            <div class="grid gap-5 sm:grid-cols-2">
                <div class="flex flex-col gap-1">
                    <flux:input wire:model.live.blur="phone" id="lead-phone" :label="__('Phone')" type="tel" inputmode="tel" autocomplete="off" data-test="lead-phone" />

                    @if ($this->phoneIsUnrecognized)
                        <flux:text class="text-sm text-amber-700" data-test="phone-hint">
                            {{ __('This does not look like a complete phone number. It will be saved exactly as typed.') }}
                        </flux:text>
                    @endif
                </div>

                <flux:input wire:model.live.blur="email" id="lead-email" :label="__('Email')" type="email" inputmode="email" autocomplete="off" data-test="lead-email" />
            </div>

            @if ($this->earlierInquiries->isNotEmpty())
                <div class="rounded-lg border border-amber-300 bg-amber-50 p-4" data-test="earlier-inquiries">
                    <flux:heading size="sm" level="3">{{ __('Earlier inquiries with this phone or email') }}</flux:heading>
                    <flux:text class="text-sm">{{ __('Open a match in a new tab to check it. For the same inquiry, continue there. For new work, save this as a new lead.') }}</flux:text>

                    <ul class="mt-2 flex flex-col gap-1 text-sm">
                        @foreach ($this->earlierInquiries as $earlier)
                            <li wire:key="earlier-{{ $earlier->id }}">
                                <a href="{{ route('leads.show', $earlier) }}" target="_blank" rel="noopener" class="wrap-anywhere font-semibold text-ink underline">
                                    {{ $earlier->displayName() ?? __('No name given') }}
                                </a>
                                &middot; {{ $earlier->status->label() }}
                                &middot; {{ $earlier->location?->name ?? __('Unrouted') }}
                                &middot; <x-local-time :at="$earlier->received_at" relative />
                            </li>
                        @endforeach
                    </ul>
                </div>
            @endif

            <fieldset id="lead-channelId" tabindex="-1" class="flex flex-col gap-2">
                <legend class="text-sm font-medium text-ink">{{ __('How did it arrive?') }} <span class="font-normal text-zinc-600">&middot; {{ __('required') }}</span></legend>

                <div class="flex flex-wrap gap-2" data-test="lead-channels">
                    @foreach ($this->channels as $channel)
                        <label wire:key="channel-{{ $channel->id }}" class="cursor-pointer">
                            <input type="radio" wire:model="channelId" name="channelId" value="{{ $channel->id }}" class="peer sr-only" />
                            <span class="inline-flex min-h-11 items-center rounded-lg border border-zinc-300 bg-white px-4 font-nav text-sm font-semibold text-ink peer-checked:border-ink peer-checked:bg-banana peer-focus-visible:ring-2 peer-focus-visible:ring-wall-teal">
                                {{ $channel->name }}
                            </span>
                        </label>
                    @endforeach
                </div>

                <flux:error name="channelId" />
            </fieldset>

            <x-lead.service-picker id-prefix="lead" :services="$this->services" />

            <x-lead.size-picker id="lead-projectSizeId" tabindex="-1" :sizes="$this->projectSizes" />
        </div>

        <div class="flex flex-col gap-5 rounded-xl border border-zinc-200 bg-card p-4 sm:p-5">
            <flux:heading size="lg" level="2">{{ __('More details (optional)') }}</flux:heading>

            <flux:input wire:model="businessName" id="lead-businessName" :label="__('Business name')" :description="__('Only if the inquiry is from a business.')" type="text" autocomplete="off" />

            <flux:textarea
                wire:model="message" id="lead-message"
                :label="__('Tell us about what we\'re painting today')"
                :placeholder="__('For example: whole exterior, single-story, about 2,000 sq ft, peeling on the south side.')"
                rows="3"
            />

            @if ($customerPropertyId === null)
                <x-lead.address-picker
                    id-prefix="lead"
                    :mode="$addressMode"
                    :suggestions="$addressSuggestions"
                    :selected="$selectedAddress"
                    :available="$this->addressLookupIsAvailable()"
                    :failed="$addressLookupFailed"
                />
            @else
                <div>
                    <div class="text-sm font-medium">{{ __('Service address') }}</div>
                    <flux:text>{{ $this->customerProperties->find($customerPropertyId)?->address }}</flux:text>
                    <flux:button size="sm" wire:click="$set('customerPropertyId', null)">{{ __('Use a different address') }}</flux:button>
                </div>
            @endif
        </div>

        <div class="flex flex-col gap-5 rounded-xl border border-zinc-200 bg-card p-4 sm:p-5">
            <div>
                <flux:heading size="lg" level="2">{{ __('Attribution and routing') }}</flux:heading>
                <flux:subheading>{{ __('Keep the defaults if the sources are unknown. Check the location before saving.') }}</flux:subheading>
            </div>

            <div class="grid gap-5 sm:grid-cols-2">
                <flux:select wire:model="marketingSourceId" id="lead-marketingSourceId" :label="__('Marketing source')" :description="__('How did they first hear about us?')">
                    @foreach ($this->marketingSources as $source)
                        <flux:select.option :value="$source->id">{{ $source->name }}</flux:select.option>
                    @endforeach
                </flux:select>

                <flux:select wire:model="leadSourceId" id="lead-leadSourceId" :label="__('Lead source')" :description="__('Where did this inquiry come in from?')">
                    @foreach ($this->leadSources as $source)
                        <flux:select.option :value="$source->id">{{ $source->name }}</flux:select.option>
                    @endforeach
                </flux:select>
            </div>

            <div class="grid gap-5 sm:grid-cols-2">
                <div class="flex flex-col gap-1">
                    @if (! $this->canLeaveUnrouted && $this->locations->count() === 1)
                        <div>
                            <div class="text-sm font-medium text-ink">{{ __('Location') }}</div>
                            <div id="lead-locationId" tabindex="-1" class="mt-2 text-ink" data-test="lead-location-fixed">{{ $this->locations->first()->name }}</div>
                            <flux:error name="locationId" />
                        </div>
                    @else
                        <flux:select wire:model.live="locationId" id="lead-locationId" :label="__('Location')" data-test="lead-location">
                            @if ($this->canLeaveUnrouted)
                                <flux:select.option value="">{{ __('Not yet routed') }}</flux:select.option>
                            @endif
                            @foreach ($this->locations as $location)
                                <flux:select.option :value="$location->id">{{ $location->name }}</flux:select.option>
                            @endforeach
                        </flux:select>
                    @endif

                    {{-- Where the address's ZIP code points, from the service areas the business has defined. Never a guess. --}}
                    @if ($this->addressZip !== null)
                        <flux:text class="text-sm" data-test="location-suggestion">
                            @if ($this->suggestedLocation === null)
                                {{ __('No location\'s service area includes :zip, so none is suggested.', ['zip' => $this->addressZip]) }}
                            @elseif ((string) $this->suggestedLocation->id === $locationId)
                                {{ __(':location serves :zip. Change it if that is not right.', ['location' => $this->suggestedLocation->name, 'zip' => $this->addressZip]) }}
                            @else
                                {{ __(':zip is normally served by :location.', ['location' => $this->suggestedLocation->name, 'zip' => $this->addressZip]) }}
                            @endif
                        </flux:text>
                    @endif
                </div>

                <flux:input wire:model="receivedAt" id="lead-receivedAt" :label="__('Received')" :description="__('Change this only if it arrived earlier.')" type="datetime-local" />
            </div>
        </div>

        <div x-ref="actions" class="sticky bottom-0 z-10 -mx-4 flex flex-wrap justify-end gap-2 border-t border-zinc-200 bg-card px-3 py-3 sm:static sm:mx-0 sm:border-0 sm:bg-transparent sm:p-0">
            <flux:button variant="ghost" :href="route('leads')" wire:navigate class="max-sm:hidden!">{{ __('Cancel') }}</flux:button>

            <flux:button type="button" wire:click="saveAndAddAnother" wire:loading.attr="disabled" wire:target="save,saveAndAddAnother" class="max-sm:grow max-sm:px-2!" data-test="save-and-add-another">
                {{ __('Save and add another') }}
            </flux:button>

            <flux:button type="submit" variant="primary" wire:loading.attr="disabled" wire:target="save,saveAndAddAnother" class="max-sm:grow max-sm:px-2!" data-test="save-lead">
                {{ __('Save lead') }}
            </flux:button>
        </div>
    </form>
</section>
