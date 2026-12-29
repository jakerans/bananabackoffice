<?php

use App\Actions\Customers\AddContactToAccount;
use App\Actions\Customers\ArchiveAccount;
use App\Actions\Customers\ArchiveProperty;
use App\Actions\Customers\LinkContactToAccount;
use App\Actions\Customers\MakePrimaryContact;
use App\Actions\Customers\RemoveContactFromAccount;
use App\Actions\Customers\RestoreContactToAccount;
use App\Actions\Customers\SaveProperty;
use App\Actions\Customers\UpdateAccount;
use App\Actions\Customers\UpdateAccountContact;
use App\Enums\AccountType;
use App\Enums\ContactRole;
use App\Enums\Permission;
use App\Enums\PropertyType;
use App\Models\Account;
use App\Models\Appointment;
use App\Models\AccountContact;
use App\Models\Contact;
use App\Models\Estimate;
use App\Models\Lead;
use App\Models\Project;
use App\Models\Property;
use App\Support\Addresses\AddressCapturePage;
use App\Support\Addresses\StructuredAddress;
use App\Support\Customers\ContactDetails;
use App\Support\Money;
use App\Support\Projects\JobJourneyStep;
use App\Support\Projects\Payments;
use App\Support\Projects\ProjectQueueReturn;
use Flux\Flux;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Collection as SupportCollection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;

return new #[Title('Customer details')] class extends AddressCapturePage {
    /** Labels offered with one tap. Any other label can be typed. */
    public const array PROPERTY_LABELS = ['Home', 'Rental', 'Office', 'Shop', 'Other'];

    public Account $account;

    /** @var array<string, int|string> */
    #[Locked]
    public array $workContext = [];

    /** The connection being edited, or null while adding a new person. */
    #[Locked]
    public ?int $editingLinkId = null;

    public string $contactFirstName = '';

    public string $contactLastName = '';

    public string $contactPhone = '';

    public string $contactAlternatePhone = '';

    public string $contactEmail = '';

    /** @var list<string> */
    public array $contactRoles = [];

    public bool $contactPrimary = false;

    public string $contactSearch = '';

    /** The existing person chosen to be connected to this customer. */
    #[Locked]
    public ?int $linkingContactId = null;

    /** The property being edited, or null while adding one. */
    #[Locked]
    public ?int $editingPropertyId = null;

    public string $propertyLabel = '';

    public string $propertyType = '';

    /** Set by the server once the person has been asked about a second property at the same address. */
    #[Locked]
    public bool $sameAddressQuestioned = false;

    public bool $showRemoved = false;

    #[Locked]
    public ?int $pendingContactLinkId = null;

    #[Locked]
    public string $pendingContactName = '';

    #[Locked]
    public ?int $pendingPropertyId = null;

    public string $accountType = '';

    public string $accountBusinessName = '';

    /**
     * Mount the component.
     */
    public function mount(Account $account): void
    {
        $this->authorize('view', $account);

        $this->account = $account;
        $this->workContext = array_filter([
            'lead' => request()->integer('lead'),
            'project' => request()->integer('project'),
            'appointment' => request()->integer('appointment'),
            'stage' => is_string(request()->query('stage')) ? request()->query('stage') : null,
            ...ProjectQueueReturn::parameters(request()->query(), Auth::user()),
        ]);

        $this->startAddressCapture();
    }

    public function hydrate(): void
    {
        $this->authorize('view', $this->account);
    }

    /*
    |--------------------------------------------------------------------------
    | The customer itself
    |--------------------------------------------------------------------------
    */

    /**
     * Open the form for correcting what kind of customer this is, or a business's name.
     */
    public function editAccount(): void
    {
        $this->authorize('update', $this->account);

        $this->accountType = $this->account->type->value;
        $this->accountBusinessName = (string) $this->account->business_name;

        $this->resetValidation();

        Flux::modal('account-form')->show();
    }

    /**
     * Save the correction. Contacts, properties, leads and history are untouched.
     */
    public function saveAccount(UpdateAccount $updateAccount): void
    {
        $this->authorize('update', $this->account);

        $this->validate([
            'accountType' => ['required', Rule::enum(AccountType::class)],
            'accountBusinessName' => ['nullable', 'string', 'max:255'],
        ], attributes: [
            'accountType' => 'kind of customer',
            'accountBusinessName' => 'business name',
        ]);

        $updateAccount->handle($this->account, AccountType::from($this->accountType), $this->accountBusinessName);

        $this->account->refresh();

        Flux::modal('account-form')->close();
        Flux::toast(variant: 'success', text: __('Saved.'));
    }

    /**
     * Archive the customer. A company-wide management action.
     */
    public function openArchiveAccount(): void
    {
        $this->authorize('archive', $this->account);
        $this->resetValidation('account');

        Flux::modal('archive-customer-confirmation')->show();
    }

    public function confirmArchiveAccount(ArchiveAccount $archiveAccount): void
    {
        $this->archiveAccount($archiveAccount);

        Flux::modal('archive-customer-confirmation')->close();
    }

    public function archiveAccount(ArchiveAccount $archiveAccount): void
    {
        $this->authorize('archive', $this->account);

        $archiveAccount->archive($this->account, Auth::user());

        Flux::toast(variant: 'success', text: __('Customer archived.'));
    }

    /**
     * Restore the archived customer. A company-wide management action.
     */
    public function restoreAccount(ArchiveAccount $archiveAccount): void
    {
        $this->authorize('restore', $this->account);

        $archiveAccount->restore($this->account);

        Flux::toast(variant: 'success', text: __('Customer restored.'));
    }

    /*
    |--------------------------------------------------------------------------
    | Contacts
    |--------------------------------------------------------------------------
    */

    /**
     * Open the form for adding a new person to this customer.
     */
    public function addContact(): void
    {
        $this->authorize('update', $this->account);

        $this->resetContactForm();

        // The first person is usually the obvious one. After that, nothing is assumed.
        if ($this->contactLinks->isEmpty()) {
            $this->contactRoles = [($this->account->isCommercial() ? ContactRole::BusinessContact : ContactRole::Owner)->value];
        }

        Flux::modal('contact-form')->show();
    }

    /**
     * Open the form for correcting a person's details and what they are to this customer.
     */
    public function editContact(int $linkId): void
    {
        $this->authorize('update', $this->account);

        $link = $this->currentLink($linkId);

        $this->resetContactForm();

        $this->editingLinkId = $link->id;
        $this->contactFirstName = (string) $link->contact->first_name;
        $this->contactLastName = (string) $link->contact->last_name;
        $this->contactPhone = (string) $link->contact->phone;
        $this->contactAlternatePhone = (string) $link->contact->alternate_phone;
        $this->contactEmail = (string) $link->contact->email;
        $this->contactRoles = array_values($link->roles->map(fn ($held): string => $held->role->value)->all());

        Flux::modal('contact-form')->show();
    }

    /**
     * Save the person being added or corrected.
     */
    public function saveContact(AddContactToAccount $addContactToAccount, UpdateAccountContact $updateAccountContact): void
    {
        $this->authorize('update', $this->account);

        $validated = $this->validate([
            'contactFirstName' => ['nullable', 'string', 'max:255'],
            'contactLastName' => ['nullable', 'string', 'max:255'],
            'contactPhone' => ['nullable', 'string', 'max:50'],
            'contactAlternatePhone' => ['nullable', 'string', 'max:50'],
            'contactEmail' => ['nullable', 'string', 'email', 'max:255'],
            'contactRoles' => ['array'],
            'contactRoles.*' => [Rule::enum(ContactRole::class)],
        ], attributes: [
            'contactFirstName' => 'first name',
            'contactLastName' => 'last name',
            'contactPhone' => 'phone',
            'contactAlternatePhone' => 'alternate phone',
            'contactEmail' => 'email',
        ]);

        $details = ContactDetails::fromInput([
            'first_name' => $this->contactFirstName,
            'last_name' => $this->contactLastName,
            'phone' => $this->contactPhone,
            'alternate_phone' => $this->contactAlternatePhone,
            'email' => $this->contactEmail,
        ]);

        $roles = $this->chosenRoles($validated['contactRoles']);
        if ($this->editingLinkId === null) {
            $addContactToAccount->handle($this->account, $details, $roles, $this->contactPrimary);
        } else {
            $updateAccountContact->handle($this->currentLink($this->editingLinkId), $details, $roles);
        }

        $this->afterContactsChanged();

        Flux::modal('contact-form')->close();
        Flux::toast(variant: 'success', text: __('Saved.'));
    }

    /**
     * Open the dialog for connecting someone who is already a contact of another customer.
     */
    public function openLinkContact(): void
    {
        $this->authorize('update', $this->account);

        $this->resetContactForm();

        Flux::modal('link-contact')->show();
    }

    /**
     * Choose one of the people found. Only someone this viewer already knows of can be chosen.
     */
    public function chooseContact(int $contactId): void
    {
        $this->authorize('update', $this->account);

        $this->linkingContactId = $this->linkableContacts()->findOrFail($contactId)->id;

        $this->resetValidation();
    }

    public function chooseAnotherContact(): void
    {
        $this->linkingContactId = null;
    }

    /**
     * Connect the chosen person to this customer. They remain one person, with
     * the same details, wherever they are a contact.
     */
    public function linkContact(LinkContactToAccount $linkContactToAccount): void
    {
        $this->authorize('update', $this->account);

        $validated = $this->validate(['contactRoles' => ['array'], 'contactRoles.*' => [Rule::enum(ContactRole::class)]]);

        // Checked again here: the browser only ever names someone this viewer may know of.
        $contact = $this->linkableContacts()->findOrFail((int) $this->linkingContactId);

        $linkContactToAccount->handle($this->account, $contact, $this->chosenRoles($validated['contactRoles']), $this->contactPrimary);

        $this->afterContactsChanged();

        Flux::modal('link-contact')->close();
        Flux::toast(variant: 'success', text: __(':name is now a contact of this customer.', ['name' => $contact->fullName() ?? __('This person')]));
    }

    /**
     * Make one of the customer's people its primary contact.
     */
    public function makePrimary(int $linkId, MakePrimaryContact $makePrimaryContact): void
    {
        $this->authorize('update', $this->account);

        $makePrimaryContact->handle($this->currentLink($linkId));

        $this->afterContactsChanged();

        Flux::toast(variant: 'success', text: __('Primary contact changed.'));
    }

    /**
     * Remove a person from this customer. A company-wide management action.
     */
    public function openRemoveContact(int $linkId): void
    {
        $this->authorize('archive', $this->account);

        $link = $this->currentLink($linkId)->loadMissing('contact');

        $this->pendingContactLinkId = $link->id;
        $this->pendingContactName = $link->contact->fullName() ?? __('this person');
        $this->resetValidation(['contact', 'account']);

        Flux::modal('remove-contact-confirmation')->show();
    }

    public function confirmRemoveContact(RemoveContactFromAccount $removeContactFromAccount): void
    {
        $this->refreshAccountForArchiveConfirmation();
        $this->removeContact($this->pendingContactLinkId ?? abort(404), $removeContactFromAccount);

        $this->reset('pendingContactLinkId', 'pendingContactName');
        Flux::modal('remove-contact-confirmation')->close();
    }

    public function removeContact(int $linkId, RemoveContactFromAccount $removeContactFromAccount): void
    {
        $this->authorize('archive', $this->account);

        $link = $this->currentLink($linkId)->setRelation('account', $this->account->fresh());

        $removeContactFromAccount->handle($link, Auth::user());

        $this->afterContactsChanged();

        Flux::toast(variant: 'success', text: __('Removed from this customer.'));
    }

    /**
     * Bring back a person who was removed from this customer. A company-wide management action.
     */
    public function restoreContact(int $linkId, RestoreContactToAccount $restoreContactToAccount): void
    {
        $this->authorize('archive', $this->account);

        $link = $this->account->contactLinks()->whereNotNull('archived_at')->with(['contact', 'roles'])->findOrFail($linkId);

        $restoreContactToAccount->handle($link->setRelation('account', $this->account));

        $this->afterContactsChanged();

        Flux::toast(variant: 'success', text: __('Restored to this customer.'));
    }

    /*
    |--------------------------------------------------------------------------
    | Properties
    |--------------------------------------------------------------------------
    */

    /**
     * Open the form for adding a property to this customer.
     */
    public function addProperty(): void
    {
        $this->authorize('update', $this->account);

        $this->resetPropertyForm();

        $this->propertyType = ($this->account->isCommercial() ? PropertyType::Commercial : PropertyType::Residential)->value;
        $this->fillAddress(null);

        Flux::modal('property-form')->show();
    }

    /**
     * Open the form for correcting a property.
     */
    public function editProperty(int $propertyId): void
    {
        $this->authorize('update', $this->account);

        $property = $this->currentProperty($propertyId);

        $this->resetPropertyForm();

        $this->editingPropertyId = $property->id;
        $this->propertyLabel = (string) $property->label;
        $this->propertyType = $property->type->value;
        $this->fillAddress(StructuredAddress::ofProperty($property));

        Flux::modal('property-form')->show();
    }

    public function saveProperty(SaveProperty $saveProperty): void
    {
        $this->storeProperty($saveProperty, acceptSameAddress: false);
    }

    /**
     * Save a property after being told the customer already has one at that
     * address. Only counts once the server has actually asked.
     */
    public function savePropertyAnyway(SaveProperty $saveProperty): void
    {
        $this->storeProperty($saveProperty, acceptSameAddress: $this->sameAddressQuestioned);
    }

    /**
     * Archive a property. A company-wide management action.
     */
    public function openArchiveProperty(int $propertyId): void
    {
        $this->authorize('archive', $this->account);

        $this->pendingPropertyId = $this->currentProperty($propertyId)->id;
        $this->resetValidation(['property', 'account']);

        Flux::modal('archive-property-confirmation')->show();
    }

    public function confirmArchiveProperty(ArchiveProperty $archiveProperty): void
    {
        $this->refreshAccountForArchiveConfirmation();
        $this->archiveProperty($this->pendingPropertyId ?? abort(404), $archiveProperty);

        $this->reset('pendingPropertyId');
        Flux::modal('archive-property-confirmation')->close();
    }

    public function archiveProperty(int $propertyId, ArchiveProperty $archiveProperty): void
    {
        $this->authorize('archive', $this->account);

        $property = $this->currentProperty($propertyId)->setRelation('account', $this->account->fresh());

        $archiveProperty->archive($property, Auth::user());

        unset($this->properties, $this->archivedProperties);

        Flux::toast(variant: 'success', text: __('Property archived.'));
    }

    /**
     * Restore an archived property. A company-wide management action.
     */
    public function restoreProperty(int $propertyId, ArchiveProperty $archiveProperty): void
    {
        $this->authorize('archive', $this->account);

        $property = $this->account->properties()->whereNotNull('archived_at')->findOrFail($propertyId);

        $archiveProperty->restore($property->setRelation('account', $this->account));

        unset($this->properties, $this->archivedProperties);

        Flux::toast(variant: 'success', text: __('Property restored.'));
    }

    /*
    |--------------------------------------------------------------------------
    | What the page shows
    |--------------------------------------------------------------------------
    */

    /**
     * The customer's people, the primary Contact first.
     *
     * @return Collection<int, AccountContact>
     */
    #[Computed]
    public function contactLinks(): Collection
    {
        return $this->account->contactLinks()
            ->notArchived()
            ->whereHas('contact', fn ($contact) => $contact->whereNull('archived_at'))
            ->with(['contact', 'roles'])
            ->get()
            ->sortBy(fn (AccountContact $link): array => [$link->is_primary ? 0 : 1, mb_strtolower((string) $link->contact->fullName()), $link->id])
            ->values();
    }

    /**
     * People who were removed from this customer, for whoever may restore them.
     *
     * @return Collection<int, AccountContact>
     */
    #[Computed]
    public function removedLinks(): Collection
    {
        if (! $this->showsRemoved) {
            return new Collection;
        }

        return $this->account->contactLinks()->whereNotNull('archived_at')->with(['contact', 'roles'])->orderBy('id')->get();
    }

    /**
     * For each person here, the other customers they are a contact of, limited
     * to the customers this viewer may see. Whether they have any others is
     * never shown or hinted at.
     *
     * @return SupportCollection<int, Collection<int, AccountContact>>
     */
    #[Computed]
    public function otherCustomers(): SupportCollection
    {
        return AccountContact::query()
            ->notArchived()
            ->whereIn('contact_id', $this->contactLinks->pluck('contact_id'))
            ->where('account_id', '!=', $this->account->id)
            ->whereIn('account_id', Account::query()->visibleTo(Auth::user())->notArchived()->select('id'))
            ->with(['account', 'roles'])
            ->get()
            ->sortBy(fn (AccountContact $link): string => mb_strtolower($link->account->display_name))
            ->groupBy('contact_id');
    }

    /**
     * People this viewer already knows of, who match what was typed and are not
     * yet a contact of this customer.
     *
     * Only contacts of customers the viewer can see are searched, so this can
     * never be used to find out who else exists.
     *
     * @return Collection<int, Contact>
     */
    #[Computed]
    public function contactMatches(): Collection
    {
        $term = trim($this->contactSearch);

        if (mb_strlen($term) < 2) {
            return new Collection;
        }

        $like = fn (string $value): string => '%'.addcslashes(mb_strtolower($value), '%_\\').'%';
        $words = array_slice(preg_split('/\s+/', $term, flags: PREG_SPLIT_NO_EMPTY) ?: [], 0, 4);
        $digits = (string) preg_replace('/\D+/', '', $term);

        return $this->linkableContacts()
            ->where(function (Builder $contact) use ($like, $term, $words, $digits): void {
                $contact->where(function (Builder $name) use ($like, $words): void {
                    foreach ($words as $word) {
                        $name->where(fn (Builder $part) => $part
                            ->whereRaw('lower(first_name) like ?', [$like($word)])
                            ->orWhereRaw('lower(last_name) like ?', [$like($word)]));
                    }
                })->orWhere('email_normalized', 'like', $like($term));

                if (strlen($digits) >= 3) {
                    $contact
                        ->orWhere('phone_normalized', 'like', '%'.$digits.'%')
                        ->orWhere('alternate_phone_normalized', 'like', '%'.$digits.'%');
                }
            })
            ->with(['accountLinks' => fn ($links) => $links
                ->whereNull('archived_at')
                ->whereIn('account_id', $this->visibleAccountIds())
                ->with('account')])
            ->orderBy('last_name')
            ->orderBy('first_name')
            ->limit(8)
            ->get();
    }

    #[Computed]
    public function linkingContact(): ?Contact
    {
        return $this->linkingContactId === null ? null : $this->linkableContacts()->find($this->linkingContactId);
    }

    /**
     * @return Collection<int, Property>
     */
    #[Computed]
    public function properties(): Collection
    {
        return $this->account->properties()->notArchived()->orderBy('id')->get();
    }

    /**
     * @return Collection<int, Property>
     */
    #[Computed]
    public function archivedProperties(): Collection
    {
        if (! $this->showsRemoved) {
            return new Collection;
        }

        return $this->account->properties()->whereNotNull('archived_at')->orderBy('id')->get();
    }

    /**
     * Whether removed people and archived properties are being shown. Only
     * someone who may restore them can ask for this.
     */
    #[Computed]
    public function showsRemoved(): bool
    {
        return $this->showRemoved && Auth::user()->can('archive', $this->account);
    }

    /**
     * Whether this person can see Leads anywhere. Someone who cannot is not shown the Leads panel at all.
     */
    #[Computed]
    public function showsLeads(): bool
    {
        return Auth::user()->locationsWhere(Permission::ViewLeads)->isNotEmpty();
    }

    /**
     * The customer's Leads that this viewer may see, newest first.
     *
     * A customer can be shared between locations. Leads at a location the viewer
     * cannot work in are not listed, not counted and not hinted at.
     *
     * @return Collection<int, Lead>
     */
    #[Computed]
    public function leads(): Collection
    {
        return $this->account->leads()
            ->visibleTo(Auth::user())
            ->with(['location', 'assignee', 'services', 'projectSize'])
            ->orderByDesc('received_at')
            ->orderByDesc('id')
            ->get();
    }

    /**
     * The customer's appointments that this viewer may see, latest first
     * (product-architecture.md, 11).
     *
     * An appointment is listed only when the viewer may see its Lead, the same
     * rule as the Leads above: one for a Lead at a location they cannot work in
     * is not listed and not hinted at.
     *
     * @return Collection<int, Appointment>
     */
    #[Computed]
    public function appointments(): Collection
    {
        return $this->account->appointments()
            ->whereIn('lead_id', $this->account->leads()->visibleTo(Auth::user())->select('leads.id'))
            ->with(['location', 'property'])
            ->orderByDesc('starts_at')
            ->orderByDesc('id')
            ->get();
    }

    /** @return Collection<int, Estimate> */
    #[Computed]
    public function estimates(): Collection
    {
        return Estimate::query()->whereNull('archived_at')
            ->whereIn('lead_id', $this->leads->modelKeys())
            ->whereIn('location_id', Auth::user()->locationsWhere(Permission::ViewLeads)->modelKeys())
            ->with(['proposal.agreement', 'lead.location'])
            ->orderByDesc('created_at')->orderByDesc('id')->get()
            ->filter(fn (Estimate $estimate): bool => Auth::user()->can('view', $estimate));
    }

    /**
     * The customer's Projects, newest sale first (slice 8 step 8a).
     *
     * A Project is listed when the viewer may see Projects at its location,
     * or may see the Lead it came from: the Contact Center sees a sale and its
     * amount this way (product-architecture.md, 11.4). One at a location they
     * can do neither in is not listed and not hinted at.
     *
     * @return Collection<int, Project>
     */
    #[Computed]
    public function projects(): Collection
    {
        $user = Auth::user();

        return $this->account->projects()
            ->where(function (Builder $visible) use ($user): void {
                $visible
                    ->whereIn('location_id', $user->locationsWhere(Permission::ViewProjects)->modelKeys())
                    ->orWhereIn('lead_id', $this->account->leads()->visibleTo($user)->select('leads.id'));
            })
            ->with(['location', 'property', 'proposal'])
            ->orderByDesc('sold_at')
            ->orderByDesc('id')
            ->get();
    }

    /** @return SupportCollection<int, int> Job IDs that can open on the customer timeline. */
    #[Computed]
    public function journeyProjectIds(): SupportCollection
    {
        return $this->account->projects()->visibleOnJourneyTo(Auth::user())->pluck('projects.id')->flip();
    }

    /** @return SupportCollection<int, Payments> Job ledgers available on this customer's timeline, keyed by job. */
    #[Computed]
    public function ledgers(): SupportCollection
    {
        $jobs = $this->projects->filter(fn (Project $job): bool => $this->journeyProjectIds->has($job->id) && ! $job->isCancelled());

        $jobs->filter(fn (Project $job): bool => Auth::user()->can('viewPayouts', $job))
            ->load(['workPackages' => fn ($packages) => $packages->whereHas('currentAward')->select(['id', 'project_id', 'name'])]);

        return Payments::forJobs($jobs)->keyBy(fn (Payments $ledger): int => $ledger->project->id);
    }

    /**
     * Asking about the same address applies to the address it was asked about.
     */
    protected function propertyAddressChanged(): void
    {
        $this->sameAddressQuestioned = false;

        $this->resetValidation('sameAddress');
    }

    private function storeProperty(SaveProperty $saveProperty, bool $acceptSameAddress): void
    {
        $this->authorize('update', $this->account);

        $this->validate([
            'propertyLabel' => ['nullable', 'string', 'max:100'],
            'propertyType' => ['required', Rule::enum(PropertyType::class)],
            ...$this->addressRules(),
        ], attributes: [
            'propertyLabel' => 'label',
            'propertyType' => 'type',
            'addressLine1' => 'street address',
            'addressLine2' => 'unit',
            'addressCity' => 'city',
            'addressState' => 'state',
            'addressPostalCode' => 'ZIP code',
        ]);

        $type = PropertyType::from($this->propertyType);

        try {
            if ($this->editingPropertyId === null) {
                $saveProperty->add($this->account, $this->propertyLabel, $type, $this->structuredAddress(), $acceptSameAddress);
            } else {
                $saveProperty->update($this->currentProperty($this->editingPropertyId), $this->propertyLabel, $type, $this->structuredAddress(), $acceptSameAddress);
            }
        } catch (ValidationException $exception) {
            // Remember that the question was put, so answering "save anyway" is believed.
            $this->sameAddressQuestioned = array_key_exists('sameAddress', $exception->errors());

            throw $exception;
        }

        $this->sameAddressQuestioned = false;

        unset($this->properties, $this->archivedProperties);

        Flux::modal('property-form')->close();
        Flux::toast(variant: 'success', text: __('Saved.'));
    }

    /**
     * A current connection of this customer, and no other customer's.
     */
    private function currentLink(int $linkId): AccountContact
    {
        return $this->account->contactLinks()
            ->notArchived()
            ->with(['contact', 'roles'])
            ->findOrFail($linkId)
            ->setRelation('account', $this->account);
    }

    /**
     * Reauthorize a destructive customer-record confirmation against the current
     * customer state while keeping an archived-concurrently refusal in the dialog.
     */
    private function refreshAccountForArchiveConfirmation(): void
    {
        $account = Account::query()->findOrFail($this->account->id);

        if ($account->isArchived()) {
            $this->authorize('restore', $account);
            LinkContactToAccount::ensureChangeable($account);
        }

        $this->authorize('archive', $account);
        $this->account = $account;
    }

    /**
     * A current property of this customer, and no other customer's.
     */
    private function currentProperty(int $propertyId): Property
    {
        return $this->account->properties()->notArchived()->findOrFail($propertyId)->setRelation('account', $this->account);
    }

    /**
     * The contacts of customers this viewer can see, who are not already a contact here.
     *
     * @return Builder<Contact>
     */
    private function linkableContacts(): Builder
    {
        return Contact::query()
            ->whereNull('archived_at')
            ->whereHas('accountLinks', fn (Builder $links) => $links->whereNull('archived_at')->whereIn('account_id', $this->visibleAccountIds()))
            ->whereDoesntHave('accountLinks', fn (Builder $links) => $links->whereNull('archived_at')->where('account_id', $this->account->id));
    }

    /**
     * @return Builder<Account>
     */
    private function visibleAccountIds(): Builder
    {
        return Account::query()->visibleTo(Auth::user())->notArchived()->select('id');
    }

    /**
     * @param  array<array-key, mixed>  $selected
     * @return list<ContactRole>
     */
    private function chosenRoles(array $selected): array
    {
        $roles = [];

        foreach ($selected as $value) {
            $role = is_string($value) ? ContactRole::tryFrom($value) : null;

            if ($role !== null) {
                $roles[] = $role;
            }
        }

        return $roles;
    }

    private function resetContactForm(): void
    {
        $this->reset('editingLinkId', 'contactFirstName', 'contactLastName', 'contactPhone', 'contactAlternatePhone', 'contactEmail', 'contactRoles', 'contactPrimary', 'contactSearch', 'linkingContactId');

        $this->resetValidation();
    }

    private function resetPropertyForm(): void
    {
        $this->reset('editingPropertyId', 'propertyLabel', 'propertyType', 'sameAddressQuestioned');

        $this->resetValidation();
    }

    private function afterContactsChanged(): void
    {
        $this->account->refresh();

        unset($this->contactLinks, $this->removedLinks, $this->otherCustomers, $this->contactMatches, $this->linkingContact);

        $this->resetValidation();
    }
}; ?>

<section class="mx-auto flex w-full max-w-7xl flex-col gap-5 wrap-anywhere">
    @php
        $queue = ProjectQueueReturn::parameters($workContext, Auth::user());
        $historyUrl = route('customers.workspace', ['account' => $account, ...$workContext, 'from' => $workContext === [] ? 'customer' : 'journey']);
    @endphp
    <div>
        <flux:link :href="route('customers.journey', ['account' => $account, ...$workContext])" wire:navigate class="text-sm">&larr; {{ __('Back to customer') }}</flux:link>
    </div>

    <div class="flex flex-wrap items-start justify-between gap-4">
        <div class="flex flex-col gap-2">
            <div class="flex flex-wrap items-center gap-3">
                <h1 class="font-nav text-2xl font-bold tracking-tight sm:text-3xl">{{ $account->display_name }}</h1>
                <x-account-type :type="$account->type" data-test="customer-type" />
            </div>

            <flux:subheading>
                @if ($account->isCommercial())
                    {{ __('A business. Its people and properties are below.') }}
                @else
                    {{ __('A household, named after its primary contact.') }}
                @endif
            </flux:subheading>
        </div>

        <div class="flex flex-col items-end gap-3">
            <div class="flex flex-wrap justify-end gap-2">
                <flux:button
                    size="sm"
                    icon="clock"
                    :href="$historyUrl"
                    wire:navigate
                    data-test="customer-workspace"
                >
                    {{ __('Activity & notes') }}
                </flux:button>

                @can('update', $account)
                    <flux:button size="sm" icon="pencil-square" wire:click="editAccount" data-test="edit-customer">{{ __('Edit customer') }}</flux:button>
                @endcan

                @if (! $account->isArchived())
                    @can('create', Lead::class)
                        <flux:button size="sm" variant="primary" icon="plus" :href="route('leads.create', ['customer' => $account->id])" wire:navigate data-test="new-lead-for-customer">
                            {{ __('New lead') }}
                        </flux:button>
                    @endcan
                @endif

                @can('archive', $account)
                    <flux:button
                        size="sm"
                        variant="ghost"
                        wire:click="openArchiveAccount"
                        data-test="archive-customer"
                    >
                        {{ __('Archive customer') }}
                    </flux:button>
                @endcan

                @can('restore', $account)
                    <flux:button size="sm" variant="primary" wire:click="restoreAccount" data-test="restore-customer">{{ __('Restore customer') }}</flux:button>
                @endcan
            </div>

            @can('archive', $account)
                <flux:checkbox wire:model.live="showRemoved" :label="__('Show removed contacts and archived properties')" data-test="show-removed" />
            @endcan
        </div>
    </div>

    @error('account')
        <div role="alert" class="rounded-lg border border-amber-300 bg-amber-50 p-4 text-sm text-ink" data-test="customer-refused">{{ $message }}</div>
    @enderror

    @if ($account->isArchived())
        <div role="status" class="rounded-lg border border-amber-300 bg-amber-50 p-4 text-sm text-ink" data-test="customer-archived">
            <div class="font-semibold">{{ __('This customer is archived') }}</div>
            <div>
                {{ __('Archived') }} <x-local-time :at="$account->archived_at" />.
                {{ __('It is hidden from lists and choices unless archived customers are shown.') }}
            </div>
        </div>
    @endif

    <nav aria-label="{{ __('Customer records') }}" class="flex flex-wrap gap-x-5 gap-y-1 rounded-xl border border-zinc-200 bg-card px-4 py-1 text-sm font-medium text-wall-teal shadow-sm [&_a]:inline-flex [&_a]:min-h-10 [&_a]:items-center [&_a]:gap-2 [&_a:hover]:underline">
        <a href="#customer-contacts">{{ __('Contacts') }} <span class="tabular-nums text-zinc-500">{{ $this->contactLinks->count() }}</span></a>
        <a href="#customer-properties">{{ __('Properties') }} <span class="tabular-nums text-zinc-500">{{ $this->properties->count() }}</span></a>
        @if ($this->showsLeads)
            <a href="#customer-leads">{{ __('Leads') }} <span class="tabular-nums text-zinc-500">{{ $this->leads->count() }}</span></a>
            <a href="#customer-appointments">{{ __('Appointments') }} <span class="tabular-nums text-zinc-500">{{ $this->appointments->count() }}</span></a>
            <a href="#customer-estimates">{{ __('Estimates') }} <span class="tabular-nums text-zinc-500">{{ $this->estimates->count() }}</span></a>
        @endif
        @if ($this->showsLeads || $this->projects->isNotEmpty())
            <a href="#customer-jobs">{{ __('Jobs') }} <span class="tabular-nums text-zinc-500">{{ $this->projects->count() }}</span></a>
        @endif
        @if ($this->showsLeads && $this->leads->isNotEmpty())
            <a href="{{ url()->query($historyUrl, ['section' => 'communications']) }}" wire:navigate>{{ __('Communications') }}</a>
        @endif
        <a href="{{ url()->query($historyUrl, ['section' => 'files']) }}" wire:navigate>{{ __('Photos & files') }}</a>
    </nav>

    <div class="grid items-start gap-5 lg:grid-cols-2">
        <div id="customer-contacts" class="flex scroll-mt-20 flex-col gap-4 rounded-xl border border-zinc-200 bg-card p-4 shadow-sm sm:p-5" data-test="customer-contacts">
            <div class="flex flex-wrap items-start justify-between gap-3">
                <div>
                    <flux:heading size="lg" level="2">{{ __('Contacts') }}</flux:heading>
                </div>

                @can('update', $account)
                    <div class="flex flex-wrap gap-2">
                        <flux:button size="sm" icon="plus" wire:click="addContact" data-test="add-contact">{{ __('Add contact') }}</flux:button>
                        <flux:button size="sm" wire:click="openLinkContact" data-test="link-contact">{{ __('Link existing') }}</flux:button>
                    </div>
                @endcan
            </div>

            @error('contact')
                <div role="alert" class="rounded-lg border border-amber-300 bg-amber-50 p-3 text-sm text-ink" data-test="contact-refused">{{ $message }}</div>
            @enderror

            @if ($this->contactLinks->isEmpty())
                <flux:text data-test="no-contacts">{{ __('No contacts yet.') }}</flux:text>
            @else
                <ul class="flex flex-col divide-y divide-zinc-200">
                    @foreach ($this->contactLinks as $link)
                        @php
                            $contact = $link->contact;
                        @endphp

                        <li wire:key="contact-{{ $link->id }}" class="flex flex-col gap-1 py-4 first:pt-0 last:pb-0" data-test="customer-contact">
                            <div class="flex flex-wrap items-center gap-2">
                                <span class="font-semibold text-ink">{{ $contact->fullName() ?? __('No name given') }}</span>
                                @if ($link->is_primary)
                                    <flux:badge size="sm" color="amber">{{ __('Primary') }}</flux:badge>
                                @endif
                            </div>

                            @if ($link->roleLabels() !== [])
                                <div class="text-sm text-zinc-600">{{ implode(', ', $link->roleLabels()) }}</div>
                            @endif

                            <div class="text-sm tabular-nums">
                                @if ($contact->phone !== null)
                                    <div><a href="tel:{{ $contact->phone_normalized ?? $contact->phone }}" class="text-wall-teal underline">{{ $contact->displayPhone() }}</a></div>
                                @endif
                                @if ($contact->alternate_phone !== null)
                                    <div>
                                        <a href="tel:{{ $contact->alternate_phone_normalized ?? $contact->alternate_phone }}" class="text-wall-teal underline">{{ $contact->displayAlternatePhone() }}</a>
                                        <span class="text-zinc-500">({{ __('alternate') }})</span>
                                    </div>
                                @endif
                                @if ($contact->email !== null)
                                    <div class="break-all"><a href="mailto:{{ $contact->email }}" class="text-wall-teal underline">{{ $contact->email }}</a></div>
                                @endif
                            </div>

                            @if ($this->otherCustomers->has($contact->id))
                                <div class="text-sm text-zinc-600" data-test="contact-other-customers">
                                    {{ __('Also a contact of:') }}
                                    @foreach ($this->otherCustomers->get($contact->id) as $other)
                                        <a href="{{ route('customers.journey', $other->account) }}" wire:navigate class="underline decoration-zinc-300 underline-offset-2 hover:decoration-ink">{{ $other->account->display_name }}</a>@if ($other->roleLabels() !== []) ({{ implode(', ', $other->roleLabels()) }})@endif{{ $loop->last ? '' : ', ' }}
                                    @endforeach
                                </div>
                            @endif

                            @can('update', $account)
                                <div class="mt-1 flex flex-wrap gap-2">
                                    @if (request()->integer('edit_contact') === $contact->id)
                                        <span wire:init="editContact({{ $link->id }})"></span>
                                    @endif
                                    <flux:button size="xs" wire:click="editContact({{ $link->id }})" data-test="edit-contact">{{ __('Edit') }}</flux:button>

                                    @unless ($link->is_primary)
                                        <flux:button size="xs" variant="ghost" wire:click="makePrimary({{ $link->id }})" data-test="make-primary">{{ __('Make primary') }}</flux:button>
                                    @endunless

                                    @can('archive', $account)
                                        <flux:button
                                            size="xs"
                                            variant="ghost"
                                            wire:click="openRemoveContact({{ $link->id }})"
                                            data-test="remove-contact"
                                        >
                                            {{ __('Remove') }}
                                        </flux:button>
                                    @endcan
                                </div>
                            @endcan
                        </li>
                    @endforeach
                </ul>
            @endif

            @if ($this->removedLinks->isNotEmpty())
                <div class="rounded-lg border border-dashed border-zinc-300 p-3" data-test="removed-contacts">
                    <div class="text-sm font-semibold text-ink">{{ __('Removed from this customer') }}</div>

                    <ul class="mt-2 flex flex-col gap-2">
                        @foreach ($this->removedLinks as $link)
                            <li wire:key="removed-{{ $link->id }}" class="flex flex-wrap items-center justify-between gap-2 text-sm">
                                <span>
                                    {{ $link->contact->fullName() ?? __('No name given') }}
                                    @if ($link->roleLabels() !== [])
                                        <span class="text-zinc-500">({{ implode(', ', $link->roleLabels()) }})</span>
                                    @endif
                                </span>
                                <flux:button size="xs" wire:click="restoreContact({{ $link->id }})" data-test="restore-contact">{{ __('Restore') }}</flux:button>
                            </li>
                        @endforeach
                    </ul>
                </div>
            @endif
        </div>

        <div id="customer-properties" class="flex scroll-mt-20 flex-col gap-4 rounded-xl border border-zinc-200 bg-card p-4 shadow-sm sm:p-5" data-test="customer-properties">
            <div class="flex flex-wrap items-start justify-between gap-3">
                <div>
                    <flux:heading size="lg" level="2">{{ __('Properties') }}</flux:heading>
                </div>

                @can('update', $account)
                    <flux:button size="sm" icon="plus" wire:click="addProperty" data-test="add-property">{{ __('Add property') }}</flux:button>
                @endcan
            </div>

            @error('property')
                <div role="alert" class="rounded-lg border border-amber-300 bg-amber-50 p-3 text-sm text-ink" data-test="property-refused">{{ $message }}</div>
            @enderror

            @if ($this->properties->isEmpty())
                <flux:text data-test="no-properties">{{ __('No properties yet.') }}</flux:text>
            @else
                <ul class="flex flex-col divide-y divide-zinc-200">
                    @foreach ($this->properties as $property)
                        <li wire:key="property-{{ $property->id }}" class="flex flex-col gap-1 py-4 first:pt-0 last:pb-0" data-test="customer-property">
                            <div class="flex flex-wrap items-center gap-2">
                                <span class="font-semibold text-ink">{{ $property->label ?? __('Property') }}</span>
                                <flux:badge size="sm" color="zinc">{{ $property->type->label() }}</flux:badge>
                            </div>

                            <div class="text-ink">{{ $property->address }}</div>

                            <div class="text-sm text-zinc-500">
                                @if ($property->wasLookedUp())
                                    {{ __('Found by address lookup') }}
                                @else
                                    {{ __('Typed by hand, so it has no map position') }}
                                @endif
                            </div>

                            @can('update', $account)
                                <div class="mt-1 flex flex-wrap gap-2">
                                    <flux:button size="xs" wire:click="editProperty({{ $property->id }})" data-test="edit-property">{{ __('Edit') }}</flux:button>

                                    @can('archive', $account)
                                        <flux:button
                                            size="xs"
                                            variant="ghost"
                                            wire:click="openArchiveProperty({{ $property->id }})"
                                            data-test="archive-property"
                                        >
                                            {{ __('Archive') }}
                                        </flux:button>
                                    @endcan
                                </div>
                            @endcan
                        </li>
                    @endforeach
                </ul>
            @endif

            @if ($this->archivedProperties->isNotEmpty())
                <div class="rounded-lg border border-dashed border-zinc-300 p-3" data-test="archived-properties">
                    <div class="text-sm font-semibold text-ink">{{ __('Archived properties') }}</div>

                    <ul class="mt-2 flex flex-col gap-2">
                        @foreach ($this->archivedProperties as $property)
                            <li wire:key="archived-property-{{ $property->id }}" class="flex flex-wrap items-center justify-between gap-2 text-sm">
                                <span>{{ $property->summary() }}</span>
                                <flux:button size="xs" wire:click="restoreProperty({{ $property->id }})" data-test="restore-property">{{ __('Restore') }}</flux:button>
                            </li>
                        @endforeach
                    </ul>
                </div>
            @endif
        </div>
    </div>

    @if ($this->showsLeads)
        <div id="customer-leads" class="flex scroll-mt-20 flex-col gap-4 rounded-xl border border-zinc-200 bg-card p-4 shadow-sm sm:p-5" data-test="customer-leads">
            <div>
                <flux:heading size="lg" level="2">{{ __('Leads') }}</flux:heading>
                <flux:subheading>{{ __('Inquiries from this customer that you can open.') }}</flux:subheading>
            </div>

            @if ($this->leads->isEmpty())
                <flux:text data-test="no-leads">{{ __('No leads to show.') }}</flux:text>
            @else
                <ul class="flex flex-col divide-y divide-zinc-200">
                    @foreach ($this->leads as $lead)
                        <li wire:key="lead-{{ $lead->id }}" class="flex flex-wrap items-center justify-between gap-x-6 gap-y-1 py-3 first:pt-0 last:pb-0" data-test="customer-lead">
                            <div class="flex flex-col">
                                <a href="{{ route('customers.journey', ['account' => $account, 'lead' => $lead, 'stage' => 'lead', ...$queue]) }}" wire:navigate class="font-semibold text-ink underline decoration-zinc-300 underline-offset-2 hover:decoration-ink">
                                    {{ $lead->primaryService()?->name ?? __('Lead') }}
                                    @if ($lead->services->count() > 1)
                                        <span class="text-sm font-normal text-zinc-500">+{{ $lead->services->count() - 1 }}</span>
                                    @endif
                                </a>
                                <span class="text-sm text-zinc-600">
                                    {{ __('Received') }} <x-local-time :at="$lead->received_at" />
                                    &middot;
                                    {{ $lead->projectSize?->name ?? __('Not classified') }}
                                </span>
                            </div>

                            <div class="flex flex-wrap items-center gap-x-4 gap-y-1 text-sm text-zinc-600">
                                <span>{{ $lead->location?->name ?? __('Unrouted') }}</span>
                                <span>{{ $lead->assignee?->name ?? __('Unassigned') }}</span>
                                <x-lead-status :status="$lead->status" />
                            </div>
                        </li>
                    @endforeach
                </ul>
            @endif
        </div>

        <div id="customer-appointments" class="flex scroll-mt-20 flex-col gap-4 rounded-xl border border-zinc-200 bg-card p-4 shadow-sm sm:p-5" data-test="customer-appointments">
            <div>
                <flux:heading size="lg" level="2">{{ __('Appointments') }}</flux:heading>
                <flux:subheading>{{ __('Newest first, in each location’s time zone.') }}</flux:subheading>
            </div>

            @if ($this->appointments->isEmpty())
                <flux:text data-test="no-appointments">{{ __('No appointments to show.') }}</flux:text>
            @else
                <ul class="flex flex-col divide-y divide-zinc-200">
                    @foreach ($this->appointments as $appointment)
                        @php
                            $startsAt = $appointment->starts_at->copy()->timezone($appointment->timezone);
                            $endsAt = $appointment->ends_at->copy()->timezone($appointment->timezone);
                            $upcoming = $appointment->isUpcomingAt(now());
                            $visitUrl = $appointment->location !== null && Auth::user()->hasPermissionAt(Permission::ViewLeads, $appointment->location)
                                ? route('customers.journey', ['account' => $account, 'lead' => $appointment->lead_id, 'stage' => 'appointment', 'appointment' => $appointment->id, ...$queue])
                                : route('leads.show', $appointment->lead_id);
                        @endphp

                        <li wire:key="appointment-{{ $appointment->id }}" class="flex flex-wrap items-center justify-between gap-x-6 gap-y-1 py-3 first:pt-0 last:pb-0" data-test="customer-appointment">
                            <div class="flex flex-col">
                                <a href="{{ $visitUrl }}" wire:navigate class="font-semibold text-ink underline decoration-zinc-300 underline-offset-2 hover:decoration-ink">
                                    {{ $startsAt->format('D, M j, Y') }} &middot; {{ $startsAt->format('g:i A') }} {{ __('to') }} {{ $endsAt->format('g:i A T') }}
                                </a>
                                <span class="text-sm text-zinc-600">{{ $appointment->property?->summary() }}</span>
                            </div>

                            <div class="flex flex-wrap items-center gap-x-4 gap-y-1 text-sm text-zinc-600">
                                <span>{{ $appointment->location?->name }}</span>
                                <span>{{ $appointment->salesperson_name }}</span>
                                {{-- The word carries the meaning; the color only reinforces it. --}}
                                <flux:badge size="sm" :color="match (true) { $upcoming => 'indigo', $appointment->stands() => 'zinc', $appointment->fellThrough() => 'rose', $appointment->state === \App\Enums\AppointmentState::Run => 'teal', default => 'zinc' }" data-test="customer-appointment-state">
                                    {{ match (true) {
                                        $upcoming => __('Upcoming'),
                                        $appointment->stands() => __('Time has passed'),
                                        $appointment->isCancelled() => $appointment->cancellation_reason_name === null ? __('Cancelled') : __('Cancelled: :reason', ['reason' => $appointment->cancellation_reason_name]),
                                        $appointment->state->isClosedOut() => $appointment->state->label(),
                                        default => $appointment->state->label(),
                                    } }}
                                </flux:badge>
                            </div>
                        </li>
                    @endforeach
                </ul>
            @endif
        </div>

        <div id="customer-estimates" class="flex scroll-mt-20 flex-col gap-4 rounded-xl border border-zinc-200 bg-card p-4 shadow-sm sm:p-5">
            <flux:heading size="lg" level="2">{{ __('Estimates') }}</flux:heading>
            @if ($this->estimates->isEmpty())
                <flux:text>{{ __('No estimates to show.') }}</flux:text>
            @else
                <ul class="divide-y divide-zinc-200">
                    @foreach ($this->estimates as $estimate)
                        <li wire:key="customer-estimate-{{ $estimate->id }}" class="flex flex-wrap items-center justify-between gap-3 py-3 text-sm first:pt-0 last:pb-0">
                            <div>
                                <flux:link :href="route('leads.estimate', [$estimate->lead_id, $estimate])" wire:navigate class="font-semibold">{{ __('Estimate #:id', ['id' => $estimate->id]) }} · {{ $estimate->estimate_type->label() }}</flux:link>
                                <p class="text-zinc-600">{{ __('Lead #:id', ['id' => $estimate->lead_id]) }} · {{ $estimate->created_by_name }} @if ($estimate->created_at) · <x-local-time :at="$estimate->created_at" /> @endif</p>
                            </div>
                            <div class="flex flex-wrap items-center gap-3">
                                @if ($agreement = $estimate->proposal?->agreement)
                                    <flux:link :href="route('leads.agreement', [$estimate->lead_id, $agreement])" wire:navigate>{{ __('Signed agreement') }}</flux:link>
                                @endif
                                @if ($estimate->proposal)
                                    <flux:badge size="sm">{{ $estimate->proposal->result->label() }}</flux:badge>
                                @endif
                            </div>
                        </li>
                    @endforeach
                </ul>
            @endif
        </div>
    @endif

    @if ($this->showsLeads || $this->projects->isNotEmpty())
        <div id="customer-jobs" class="flex scroll-mt-20 flex-col gap-4 rounded-xl border border-zinc-200 bg-card p-4 shadow-sm sm:p-5" data-test="customer-projects">
            <div>
                <flux:heading size="lg" level="2">{{ __('Projects') }}</flux:heading>
                <flux:subheading>{{ __('Each sold estimate has its own job record.') }}</flux:subheading>
            </div>

            @if ($this->projects->isEmpty())
                <flux:text data-test="no-projects">{{ __('No projects to show.') }}</flux:text>
            @else
                <ul class="flex flex-col divide-y divide-zinc-200">
                    @foreach ($this->projects as $project)
                        <li wire:key="project-{{ $project->id }}" class="flex flex-wrap items-center justify-between gap-x-6 gap-y-1 py-3 first:pt-0 last:pb-0" data-test="customer-project">
                            <div class="flex flex-col">
                                @can('view', $project)
                                    @php
                                        $jobUrl = $this->journeyProjectIds->has($project->id)
                                            ? route('customers.journey', ['account' => $account, 'project' => $project, ...$queue])
                                            : route('projects.show', $project);
                                    @endphp
                                    <a href="{{ $jobUrl }}" wire:navigate class="font-semibold text-ink underline decoration-zinc-300 underline-offset-2 hover:decoration-ink">{{ $project->title }}</a>
                                @else
                                    <span class="font-semibold text-ink">{{ $project->title }}</span>
                                @endcan
                                <span class="text-sm text-zinc-600">{{ __('Job #:id', ['id' => $project->id]) }} · {{ $project->proposal->name }} &middot; {{ $project->property->summary() }}</span>
                            </div>

                            <div class="flex flex-wrap items-center gap-x-4 gap-y-1 text-sm text-zinc-600">
                                <span>{{ $project->location->name }}</span>
                                <span>{{ $project->salesperson_name }}</span>
                                <span class="tabular-nums text-ink" data-test="customer-project-sold-for">{{ $project->soldFor() }}</span>
                                {{-- The word carries the meaning; the color only reinforces it. --}}
                                <flux:badge size="sm" :color="$project->isCancelled() ? 'zinc' : 'emerald'" data-test="customer-project-state">
                                    {{ $project->isCancelled() ? __('Cancelled: sale corrected') : __('Sold') }}
                                </flux:badge>
                            </div>
                            @if ($ledger = $this->ledgers->get($project->id))
                                <div class="mt-2 flex w-full flex-wrap items-center gap-x-4 gap-y-2 rounded-lg bg-ink/[0.035] px-3 py-2 text-sm tabular-nums">
                                    <flux:link :href="JobJourneyStep::paymentsUrl($project, context: $queue)" wire:navigate class="font-semibold">{{ __('Payments') }}</flux:link>
                                    <span>{{ $ledger->stateLabel() }}</span>
                                    @foreach ($ledger->invoices as $invoice)
                                        <flux:link wire:key="customer-invoice-{{ $invoice->id }}" :href="JobJourneyStep::paymentsUrl($project, $invoice, $queue)" wire:navigate>{{ $invoice->label() }} #{{ $invoice->number }}</flux:link>
                                    @endforeach
                                    @if ($ledger->invoices->isNotEmpty())
                                        <span>{{ __('Paid :amount', ['amount' => Money::format($ledger->paidCents())]) }}</span>
                                        <span class="font-semibold">{{ __('Invoice balance :amount', ['amount' => $ledger->balance()]) }}</span>
                                        @if ($pending = $ledger->awaitingApprovalCents())
                                            <span class="text-amber-800">{{ __(':amount awaiting verification', ['amount' => Money::format($pending)]) }}</span>
                                        @endif
                                    @endif
                                </div>
                                @can('viewPayouts', $project)
                                    @foreach ($project->workPackages as $package)
                                        <flux:link wire:key="customer-order-{{ $package->id }}" :href="route('projects.work-order', ['project' => $project, 'workPackage' => $package, 'via' => 'journey', ...$queue])" wire:navigate class="inline-flex min-h-10 items-center text-sm">{{ __('Work order') }} · {{ $package->name }}</flux:link>
                                    @endforeach
                                @endcan
                            @endif
                        </li>
                    @endforeach
                </ul>
            @endif
        </div>
    @endif

    @can('update', $account)
        <flux:modal name="account-form" class="w-full max-w-xl">
            <form wire:submit="saveAccount" class="flex flex-col gap-5">
                <div>
                    <flux:heading size="lg">{{ __('Edit customer') }}</flux:heading>
                    <flux:subheading>{{ __('Changing the kind of customer keeps its contacts, properties, leads and history exactly as they are.') }}</flux:subheading>
                </div>

                <fieldset class="flex flex-col gap-2" data-test="account-type-choice">
                    <legend class="text-sm font-medium text-ink">{{ __('Kind of customer') }}</legend>

                    <div class="grid gap-2 sm:grid-cols-2">
                        @foreach (AccountType::cases() as $option)
                            <label wire:key="account-type-{{ $option->value }}" class="cursor-pointer">
                                <input type="radio" wire:model.live="accountType" name="accountType" value="{{ $option->value }}" class="peer sr-only" />
                                <span class="flex min-h-14 flex-col justify-center rounded-lg border border-zinc-300 bg-white px-4 py-2 text-ink peer-checked:border-ink peer-checked:bg-banana peer-focus-visible:ring-2 peer-focus-visible:ring-wall-teal">
                                    <span class="font-nav text-sm font-bold">{{ $option->label() }}</span>
                                    <span class="text-xs text-zinc-700">
                                        {{ $option === AccountType::Residential ? __('Named after its primary contact') : __('Named by its business name') }}
                                    </span>
                                </span>
                            </label>
                        @endforeach
                    </div>

                    <flux:error name="accountType" />
                </fieldset>

                @if ($accountType === AccountType::Commercial->value)
                    <flux:input wire:model="accountBusinessName" :label="__('Business name')" type="text" autocomplete="off" />
                @endif

                <div class="flex justify-end gap-2">
                    <flux:modal.close>
                        <flux:button variant="ghost">{{ __('Cancel') }}</flux:button>
                    </flux:modal.close>

                    <flux:button type="submit" variant="primary" data-test="save-customer-edit">{{ __('Save') }}</flux:button>
                </div>
            </form>
        </flux:modal>

        <flux:modal name="contact-form" class="w-full max-w-xl">
            <form wire:submit="saveContact" class="flex flex-col gap-5">
                <div>
                    <flux:heading size="lg">{{ $editingLinkId === null ? __('Add contact') : __('Edit contact') }}</flux:heading>
                    <flux:subheading>
                        {{ __('Changes update this person\'s contact information wherever they\'re used in Backoffice.') }}
                    </flux:subheading>
                </div>

                <div class="grid gap-3 sm:grid-cols-2">
                    <flux:input wire:model="contactFirstName" :label="__('First name')" type="text" autocomplete="off" />
                    <flux:input wire:model="contactLastName" :label="__('Last name')" type="text" autocomplete="off" />
                </div>

                <div class="grid gap-3 sm:grid-cols-2">
                    <flux:input wire:model="contactPhone" :label="__('Phone')" type="tel" autocomplete="off" />
                    <flux:input wire:model="contactAlternatePhone" :label="__('Alternate phone')" type="tel" autocomplete="off" />
                </div>

                <flux:input wire:model="contactEmail" :label="__('Email')" type="email" autocomplete="off" />

                <fieldset class="flex flex-col gap-2" data-test="contact-roles">
                    <legend class="text-sm font-medium text-ink">
                        {{ __('What they are to this customer') }}
                        <span class="font-normal text-zinc-500">&middot; {{ __('choose every one that is true') }}</span>
                    </legend>

                    <div class="grid gap-2 sm:grid-cols-2">
                        @foreach (ContactRole::cases() as $role)
                            <flux:checkbox wire:model="contactRoles" :value="$role->value" :label="$role->label()" wire:key="role-{{ $role->value }}" />
                        @endforeach
                    </div>

                    <flux:error name="contactRoles" />
                </fieldset>

                @if ($editingLinkId === null && $this->contactLinks->isNotEmpty())
                    <flux:checkbox wire:model="contactPrimary" :label="__('Make this person the primary contact')" />
                @endif

                <div class="flex justify-end gap-2">
                    <flux:modal.close>
                        <flux:button variant="ghost">{{ __('Cancel') }}</flux:button>
                    </flux:modal.close>

                    <flux:button type="submit" variant="primary" data-test="save-contact">{{ __('Save') }}</flux:button>
                </div>
            </form>
        </flux:modal>

        <flux:modal name="link-contact" class="w-full max-w-xl">
            <form wire:submit="linkContact" class="flex flex-col gap-5">
                <div>
                    <flux:heading size="lg">{{ __('Link an existing contact') }}</flux:heading>
                    <flux:subheading>
                        {{ __('For someone who is already a contact of another customer, such as a property manager. They stay one person, with one set of details.') }}
                    </flux:subheading>
                </div>

                @if ($this->linkingContact === null)
                    <flux:input
                        wire:model.live.debounce.300ms="contactSearch"
                        type="search"
                        icon="magnifying-glass"
                        :label="__('Find the person')"
                        :placeholder="__('Name, phone or email')"
                        autocomplete="off"
                        data-test="contact-search"
                    />

                    @if (mb_strlen(trim($contactSearch)) >= 2)
                        @if ($this->contactMatches->isEmpty())
                            <flux:text data-test="no-contact-matches">{{ __('Nobody you can see matches that. If they are new, use "Add contact" instead.') }}</flux:text>
                        @else
                            <ul class="overflow-hidden rounded-lg border border-zinc-300 bg-white" data-test="contact-matches">
                                @foreach ($this->contactMatches as $match)
                                    <li wire:key="match-{{ $match->id }}" class="border-b border-zinc-200 last:border-0">
                                        <button
                                            type="button"
                                            wire:click="chooseContact({{ $match->id }})"
                                            class="flex w-full flex-col items-start px-4 py-2 text-left text-sm hover:bg-cream focus-visible:bg-cream focus-visible:outline-none"
                                        >
                                            <span class="font-semibold text-ink">{{ $match->fullName() ?? __('No name given') }}</span>
                                            <span class="tabular-nums text-zinc-600">{{ implode(' · ', array_filter([$match->displayPhone(), $match->email])) }}</span>
                                            <span class="text-zinc-500">{{ __('Contact of:') }} {{ $match->accountLinks->map(fn ($held) => $held->account->display_name)->implode(', ') }}</span>
                                        </button>
                                    </li>
                                @endforeach
                            </ul>
                        @endif
                    @endif
                @else
                    <div class="flex flex-wrap items-start justify-between gap-3 rounded-lg border border-zinc-300 bg-white p-4" data-test="contact-chosen">
                        <div>
                            <div class="font-semibold text-ink">{{ $this->linkingContact->fullName() ?? __('No name given') }}</div>
                            <div class="text-sm tabular-nums text-zinc-600">{{ implode(' · ', array_filter([$this->linkingContact->displayPhone(), $this->linkingContact->email])) }}</div>
                        </div>

                        <flux:button size="sm" type="button" wire:click="chooseAnotherContact">{{ __('Change') }}</flux:button>
                    </div>

                    <fieldset class="flex flex-col gap-2">
                        <legend class="text-sm font-medium text-ink">
                            {{ __('What they are to this customer') }}
                            <span class="font-normal text-zinc-500">&middot; {{ __('choose every one that is true') }}</span>
                        </legend>

                        <div class="grid gap-2 sm:grid-cols-2">
                            @foreach (ContactRole::cases() as $role)
                                <flux:checkbox wire:model="contactRoles" :value="$role->value" :label="$role->label()" wire:key="link-role-{{ $role->value }}" />
                            @endforeach
                        </div>

                        <flux:error name="contactRoles" />
                    </fieldset>

                    @if ($this->contactLinks->isNotEmpty())
                        <flux:checkbox wire:model="contactPrimary" :label="__('Make this person the primary contact')" />
                    @endif
                @endif

                <div class="flex justify-end gap-2">
                    <flux:modal.close>
                        <flux:button variant="ghost">{{ __('Cancel') }}</flux:button>
                    </flux:modal.close>

                    @if ($this->linkingContact !== null)
                        <flux:button type="submit" variant="primary" data-test="link-contact-submit">{{ __('Link to this customer') }}</flux:button>
                    @endif
                </div>
            </form>
        </flux:modal>

        <flux:modal name="property-form" class="w-full max-w-xl">
            <form wire:submit="saveProperty" class="flex flex-col gap-5">
                <div>
                    <flux:heading size="lg">{{ $editingPropertyId === null ? __('Add property') : __('Edit property') }}</flux:heading>
                    <flux:subheading>{{ __('A place where work could be done. Where it is does not decide which location handles it.') }}</flux:subheading>
                </div>

                <div class="flex flex-col gap-2">
                    <flux:input wire:model="propertyLabel" :label="__('Label')" :placeholder="__('What staff call it')" type="text" autocomplete="off" />

                    <div class="flex flex-wrap gap-2" data-test="property-labels">
                        @foreach ($this::PROPERTY_LABELS as $label)
                            <flux:button size="xs" type="button" wire:click="$set('propertyLabel', '{{ $label }}')" wire:key="label-{{ $label }}">{{ $label }}</flux:button>
                        @endforeach
                    </div>
                </div>

                <flux:select wire:model="propertyType" :label="__('Type')">
                    @foreach (PropertyType::cases() as $type)
                        <flux:select.option :value="$type->value">{{ $type->label() }}</flux:select.option>
                    @endforeach
                </flux:select>

                <x-lead.address-picker
                    :mode="$addressMode"
                    :suggestions="$addressSuggestions"
                    :selected="$selectedAddress"
                    :available="$this->addressLookupIsAvailable()"
                    :failed="$addressLookupFailed"
                    subject="property"
                />

                @error('sameAddress')
                    <div role="alert" class="flex flex-col gap-3 rounded-lg border border-amber-300 bg-amber-50 p-3 text-sm text-ink" data-test="same-address">
                        <div>{{ $message }}</div>
                        <div>
                            <flux:button size="sm" type="button" wire:click="savePropertyAnyway" data-test="save-property-anyway">{{ __('Save as a separate property') }}</flux:button>
                        </div>
                    </div>
                @enderror

                <div class="flex justify-end gap-2">
                    <flux:modal.close>
                        <flux:button variant="ghost">{{ __('Cancel') }}</flux:button>
                    </flux:modal.close>

                    <flux:button type="submit" variant="primary" data-test="save-property">{{ __('Save') }}</flux:button>
                </div>
            </form>
        </flux:modal>
    @endcan

    @can('archive', $account)
        <x-confirmation-modal
            name="archive-customer-confirmation"
            :title="__('Archive this customer?')"
            :description="__('It is hidden from lists and choices, and can be restored later.')"
            action="confirmArchiveAccount"
            :confirm-label="__('Archive customer')"
            error="account"
        />

        <x-confirmation-modal
            name="remove-contact-confirmation"
            :title="__('Remove :name from this customer?', ['name' => $pendingContactName ?: __('this person')])"
            :description="__('They stay a contact of any other customer.')"
            action="confirmRemoveContact"
            :confirm-label="__('Remove')"
            :error="['contact', 'account']"
        />

        <x-confirmation-modal
            name="archive-property-confirmation"
            :title="__('Archive this property?')"
            :description="__('It is removed from current choices and can be restored later.')"
            action="confirmArchiveProperty"
            :confirm-label="__('Archive property')"
            :error="['property', 'account']"
        />
    @endcan
</section>
