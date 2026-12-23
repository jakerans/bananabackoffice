<?php

namespace App\Livewire\Concerns;

use App\Actions\Audit\RecordAuditEvent;
use App\Actions\Customers\AddContactToAccount;
use App\Actions\Customers\SaveProperty;
use App\Actions\Customers\UpdateAccountContact;
use App\Actions\Estimates\EmailEstimate;
use App\Enums\AuditAction;
use App\Enums\ContactRole;
use App\Models\Account;
use App\Models\AccountContact;
use App\Models\Contact;
use App\Models\Estimate;
use App\Models\Lead;
use App\Models\Property;
use App\Support\Addresses\StructuredAddress;
use App\Support\Customers\ContactDetails;
use Flux\Flux;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;

/** @property-read Estimate $estimate */
trait EditsEstimateContact
{
    /** @var array{mode:string, account:int, version:string, target:?int, name:?string, email:?string}|null */
    #[Locked]
    public ?array $contactReview = null;

    /** @var array<string, string|null> */
    public array $contactForm = [];

    public string $contactQuery = '';

    public bool $useContactRecipient = false;

    #[Locked]
    public bool $contactFromEmail = false;

    /** @return list<array{id:int, name:string, email:?string}> */
    #[Computed]
    public function matchingEstimateContacts(): array
    {
        if (($this->contactReview['mode'] ?? '') !== 'pick' || (! $this->contactFromEmail && blank($this->contactQuery))) {
            return [];
        }

        $account = $this->contactAccount($this->estimate, 'pick');
        abort_unless($account->id === $this->contactReview['account'], 403);
        $query = mb_strtolower(trim($this->contactQuery));

        $matches = $account->contactLinks()->notArchived()->with('contact')
            ->whereHas('contact', fn ($contacts) => $contacts->whereNull('archived_at'))
            ->get()->map(fn (AccountContact $link) => $link->contact)
            ->filter(fn (Contact $person) => str_contains(mb_strtolower(implode(' ', [
                $person->fullName(), $person->phone, $person->alternate_phone, $person->email,
            ])), $query))
            ->take(12)->map(fn (Contact $person) => [
                'id' => $person->id, 'name' => (string) $person->fullName(), 'email' => $person->email,
            ])->all();

        return array_values($matches);
    }

    private function contactAccount(Estimate $estimate, string $mode, bool $lock = false): Account
    {
        $this->authorize('update', $estimate);
        $lead = $estimate->lead;
        $account = $lead->account()->when($lock, fn ($query) => $query->lockForUpdate())->firstOrFail();
        $this->authorize('view', $account);
        $this->authorize('update', $account);

        if ($mode !== 'edit') {
            $this->authorize('resolveCustomer', $lead);
            abort_unless($lead->isActive() && ! $estimate->proposal, 403);
        }

        return $account;
    }

    private function contactLink(Account $account, int $personId, bool $lock = false): AccountContact
    {
        $link = $account->contactLinks()->notArchived()->where('contact_id', $personId)
            ->when($lock, fn ($query) => $query->lockForUpdate())->firstOrFail();
        $person = $link->contact()->whereNull('archived_at')->when($lock, fn ($query) => $query->lockForUpdate())->firstOrFail();

        return $link->setRelation('account', $account)->setRelation('contact', $person);
    }

    private function contactVersion(Estimate $estimate, ?AccountContact $link, ?Property $property): string
    {
        return hash('sha256', json_encode([
            $estimate->lead->only(['account_id', 'contact_id', 'property_id', 'inquiry_name', 'inquiry_email']),
            $estimate->only(['draft_revision', 'recipient_contact_id', 'recipient_name', 'recipient_email']),
            $link?->id, $link?->contact->getAttributes(), $property?->getAttributes(),
        ], JSON_THROW_ON_ERROR));
    }

    /** @return array<string, string|null> */
    private function addressFields(Property $property): array
    {
        return [
            'label' => $property->label, 'street' => $property->address_line1 ?: $property->address,
            'unit' => $property->address_line2, 'city' => $property->address_city,
            'state' => $property->address_state, 'postal' => $property->address_postal_code,
        ];
    }

    public function chooseEmailRecipient(): void
    {
        abort_unless($this->emailReview !== null, 403);
        $this->openEstimateContact('pick');
        $this->contactFromEmail = true;
    }

    public function openEstimateContact(string $mode, ?int $personId = null): void
    {
        abort_unless(in_array($mode, ['pick', 'create', 'swap', 'edit', 'address', 'original'], true), 403);
        $estimate = $this->estimate;
        $lead = $estimate->lead;
        $account = $this->contactAccount($estimate, $mode);
        if (in_array($mode, ['swap', 'create'], true)) {
            abort_unless(($this->contactReview['mode'] ?? '') === 'pick'
                && $this->contactReview['account'] === $account->id
                && $this->contactReview['version'] === $this->contactVersion($estimate, null, null), 409);
        } else {
            $this->contactFromEmail = false;
        }
        $target = match ($mode) {
            'edit' => $estimate->recipient_contact_id ?? $lead->contact_id ?? abort(404),
            'swap' => $personId ?? abort(404),
            default => null,
        };
        $link = $target === null ? null : $this->contactLink($account, $target);
        $property = $mode === 'address'
            ? $account->properties()->whereNull('archived_at')->findOrFail($lead->property_id)
            : null;

        $this->resetValidation();
        $this->useContactRecipient = false;
        $this->contactQuery = '';
        $this->contactForm = $property ? $this->addressFields($property)
            : ($link ? ContactDetails::ofContact($link->contact)->forAudit() : []);
        $this->contactReview = [
            'mode' => $mode, 'account' => $account->id, 'target' => $target,
            'name' => $link?->contact->fullName(), 'email' => $link?->contact->email,
            'version' => $this->contactVersion($estimate, $link, $property),
        ];
        Flux::modal('estimate-contact')->show();
    }

    public function closeEstimateContact(): void
    {
        $this->reset('contactReview', 'contactForm', 'contactQuery', 'useContactRecipient', 'contactFromEmail');
        Flux::modal('estimate-contact')->close();
    }

    public function saveEstimateContact(): void
    {
        $review = $this->contactReview ?? abort(403);
        $mode = $review['mode'];
        abort_if($mode === 'pick', 403);

        $refreshEmail = DB::transaction(function () use ($review, $mode): bool {
            $lead = Lead::query()->lockForUpdate()->findOrFail($this->leadId);
            $estimate = $lead->estimates()->lockForUpdate()->findOrFail($this->estimateId);
            $estimate->setRelation('lead', $lead);
            $account = $this->contactAccount($estimate, $mode, true);
            abort_unless($account->id === $review['account'], 409);
            $link = $review['target'] === null ? null : $this->contactLink($account, $review['target'], true);
            $property = $mode === 'address'
                ? $account->properties()->whereNull('archived_at')->lockForUpdate()->findOrFail($lead->property_id)
                : null;
            if ($review['version'] !== $this->contactVersion($estimate, $link, $property)) {
                throw ValidationException::withMessages(['contactReview' => __('The contact or job changed. Close this window and review the latest details.')]);
            }

            if ($this->contactFromEmail) {
                $email = $this->emailReview ?? abort(403);
                $option = $estimate->options()->lockForUpdate()->findOrFail($email['option']);
                if ($email['version'] !== EmailEstimate::version($estimate, $option->setRelation('estimate', $estimate))) {
                    throw ValidationException::withMessages(['contactReview' => __('The estimate changed. Close both windows and review the estimate before sending.')]);
                }
            }

            if ($property) {
                $this->saveJobAddress($property);
                if ($property->wasChanged('address')) {
                    $estimate->options()->update(['quickbooks_synced_at' => null]);
                    $estimate->increment('draft_revision');
                }

                return false;
            } elseif ($mode === 'original') {
                abort_unless($estimate->recipient_name !== null, 403);
            } elseif ($mode === 'swap') {
                abort_unless($link !== null, 403);
            } else {
                $this->validate([
                    'contactForm.first_name' => ['nullable', 'required_without:contactForm.last_name', 'string', 'max:255'],
                    'contactForm.last_name' => ['nullable', 'string', 'max:255'],
                    'contactForm.phone' => ['nullable', 'string', 'max:50'],
                    'contactForm.alternate_phone' => ['nullable', 'string', 'max:50'],
                    'contactForm.email' => ['nullable', 'string', 'email', 'max:255'],
                ]);
                $details = ContactDetails::fromInput($this->contactForm);
                if ($mode === 'create') {
                    $this->validate(['contactForm.role' => ['required', Rule::enum(ContactRole::class)]]);
                    $link = app(AddContactToAccount::class)->handle($account, $details, [ContactRole::from((string) $this->contactForm['role'])]);
                } else {
                    abort_unless($link && $link->contact_id === ($estimate->recipient_contact_id ?? $lead->contact_id), 403);
                    $roles = [];
                    foreach ($link->roles()->lockForUpdate()->get() as $assignment) {
                        $roles[] = $assignment->role;
                    }
                    app(UpdateAccountContact::class)->handle($link, $details, $roles);
                }
                if (! $this->useContactRecipient) {
                    return false;
                }
            }

            $this->authorize('resolveCustomer', $lead);
            abort_unless($lead->isActive() && ! $estimate->proposal, 403);
            $this->changeRecipient($estimate, $link?->contact);

            return $this->contactFromEmail && $estimate->wasChanged(['recipient_contact_id', 'recipient_name', 'recipient_email']);
        });

        $this->closeEstimateContact();
        unset($this->documentStatus, $this->emailPlaceholders);
        $this->changed(false);
        $this->dispatch('estimate-recipient-changed', name: $this->estimate->recipient_name);
        if ($refreshEmail) {
            $this->prepareEstimateEmail();
        }
    }

    private function changeRecipient(Estimate $estimate, ?Contact $person): void
    {
        $before = ['contact_id' => $estimate->recipient_contact_id, 'name' => $estimate->recipientName(), 'email' => $estimate->recipientEmail()];
        if ($person !== null && (blank($person->fullName()) || mb_strlen((string) $person->fullName()) > 255)) {
            throw ValidationException::withMessages(['contactReview' => __('Use a full name of up to 255 characters.')]);
        }
        $estimate->forceFill([
            'recipient_contact_id' => $person?->id,
            'recipient_name' => $person?->fullName(),
            'recipient_email' => $person?->email,
        ]);
        if (! $estimate->isDirty()) {
            return;
        }
        $estimate->draft_revision++;
        $estimate->save();
        app(RecordAuditEvent::class)->handle(
            AuditAction::LeadEstimateRecipientChanged, $estimate->lead, actor: $this->user(),
            before: $before,
            after: ['estimate_id' => $estimate->id, 'contact_id' => $person?->id, 'name' => $estimate->recipientName(), 'email' => $estimate->recipientEmail()],
            location: $estimate->location,
        );
    }

    public function useInquiryAddress(): void
    {
        abort_unless(($this->contactReview['mode'] ?? '') === 'address', 403);
        $account = $this->contactAccount($this->estimate, 'address');
        abort_unless($account->id === $this->contactReview['account'], 409);
        $address = StructuredAddress::ofLead($this->estimate->lead) ?? abort(404);
        $this->contactForm = [
            'label' => $this->contactForm['label'] ?? null,
            'street' => $address->line1 ?: $address->formatted,
            'unit' => $address->line2, 'city' => $address->city,
            'state' => $address->state, 'postal' => $address->postalCode,
        ];
    }

    private function saveJobAddress(Property $property): void
    {
        $this->validate([
            'contactForm.label' => ['nullable', 'string', 'max:100'],
            'contactForm.street' => ['required', 'string', 'max:255'],
            'contactForm.unit' => ['nullable', 'string', 'max:255'],
            'contactForm.city' => ['nullable', 'string', 'max:255'],
            'contactForm.state' => ['nullable', 'string', 'max:100'],
            'contactForm.postal' => ['nullable', 'string', 'max:20'],
        ]);

        $form = $this->contactForm;
        $before = $this->addressFields($property);
        $address = StructuredAddress::ofProperty($property);
        foreach (['street', 'unit', 'city', 'state', 'postal'] as $field) {
            if (trim((string) ($form[$field] ?? '')) !== (string) $before[$field]) {
                $address = StructuredAddress::manual($form['street'], $form['unit'] ?? null, $form['city'] ?? null, $form['state'] ?? null, $form['postal'] ?? null);
                break;
            }
        }
        app(SaveProperty::class)->update($property, $form['label'] ?? null, $property->type, $address);
    }
}
