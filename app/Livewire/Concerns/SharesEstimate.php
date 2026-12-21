<?php

namespace App\Livewire\Concerns;

use App\Actions\Audit\RecordAuditEvent;
use App\Enums\AgreementEmailOutcome;
use App\Enums\AuditAction;
use App\Enums\Permission;
use App\Enums\Role;
use App\Models\Estimate;
use App\Models\EstimateEmail;
use App\Models\User;
use App\Notifications\EstimateShared;
use Flux\Flux;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * @property-read Estimate $estimate
 * @property-read Collection<int, User> $shareableStaff
 */
trait SharesEstimate
{
    /** @var list<string> */
    public array $shareRecipients = [];

    #[Locked]
    public bool $reviewingStaff = false;

    /** @return Collection<int, User> */
    #[Computed]
    public function shareableStaff(): Collection
    {
        if (! $this->reviewingStaff) {
            return new Collection;
        }

        $this->authorize('update', $this->estimate);

        return $this->recipientsFor($this->estimate);
    }

    public function openStaffShare(): void
    {
        $this->authorize('update', $this->estimate);
        $this->resetValidation();
        $this->shareRecipients = [];
        $this->reviewingStaff = true;
        Flux::modal('share-estimate')->show();
    }

    public function closeStaffShare(): void
    {
        $this->reset('shareRecipients', 'reviewingStaff');
    }

    public function shareEstimate(RecordAuditEvent $audit): void
    {
        abort_unless($this->reviewingStaff, 403);
        $this->authorize('update', $this->estimate);
        $this->validate([
            'shareRecipients' => ['required', 'array', 'list', 'min:1'],
            'shareRecipients.*' => ['integer', 'min:1', 'distinct'],
        ]);
        $actor = $this->user();
        $ids = array_map('intval', $this->shareRecipients);

        DB::transaction(function () use ($audit, $actor, $ids): void {
            $estimate = Estimate::query()->where('lead_id', $this->estimate->lead_id)
                ->lockForUpdate()->findOrFail($this->estimate->id);
            $this->authorize('update', $estimate);
            $recipients = $this->recipientsFor($estimate, $ids);
            if ($recipients->count() !== count($ids)) {
                throw ValidationException::withMessages(['shareRecipients' => __('Review your selection. A staff member no longer has access.')]);
            }

            foreach ($recipients as $recipient) {
                $recipient->notify(new EstimateShared($estimate->id, $actor->name));
            }
            $audit->handle(AuditAction::LeadEstimateShared, $estimate->lead, actor: $actor,
                after: ['estimate' => $estimate->id, 'recipients' => $ids], location: $estimate->location);
        });

        $this->closeStaffShare();
        Flux::modal('share-estimate')->close();
        Flux::toast(variant: 'success', text: __('Staff notified.'));
    }

    /**
     * @param  list<int>|null  $ids
     * @return Collection<int, User>
     */
    private function recipientsFor(Estimate $estimate, ?array $ids = null): Collection
    {
        $estimate->loadMissing('lead.location');
        $roles = array_filter(Role::cases(), fn (Role $role): bool => $role->allows(Permission::ViewLeads));
        $staff = User::query()->where('is_active', true)->whereKeyNot($this->user()->id)
            ->whereHas('accessGrants', fn (Builder $grants): Builder => $grants->whereIn('role', array_column($roles, 'value')))
            ->with('accessGrants');
        if ($ids !== null) {
            $staff->whereKey($ids)->orderBy('id')->lockForUpdate();
        }

        return $staff->orderBy('name')->get()->filter(fn (User $user): bool => ! $user->invitationIsPending() && $user->can('view', $estimate));
    }

    /** Only copy an existing, still-valid invitation. This never creates a delivery or marks one viewed. */
    public function currentEstimateLink(): ?string
    {
        $this->authorize('update', $this->estimate);
        $sent = EstimateEmail::query()->where('estimate_id', $this->estimate->id)
            ->where('outcome', AgreementEmailOutcome::Sent)->latest('id')->first();

        if ($sent === null) {
            return null;
        }

        try {
            $sent->reviewableEstimate();
        } catch (HttpException $exception) {
            if ($exception->getStatusCode() !== 410) {
                throw $exception;
            }

            return null;
        }

        return $sent->customerUrl();
    }
}
