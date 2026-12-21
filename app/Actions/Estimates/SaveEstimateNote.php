<?php

namespace App\Actions\Estimates;

use App\Actions\Audit\RecordAuditEvent;
use App\Enums\AuditAction;
use App\Models\Estimate;
use App\Models\User;
use App\Support\Pricing\EstimateText;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class SaveEstimateNote
{
    public const array FIELDS = [
        'crew_note' => 'Crew Note',
        'product_description' => 'Products',
        'internal_notes' => 'Internal notes',
    ];

    public function __construct(
        private ChangeEstimate $changeEstimate,
        private RecordAuditEvent $recordAuditEvent,
    ) {}

    public function handle(Estimate $estimate, string $field, string $text, ?string $original, User $actor): void
    {
        $this->changeEstimate->handle($estimate, $actor, function (Estimate $locked) use ($field, $text, $original, $actor): void {
            Gate::forUser($actor)->authorize('update', $locked);
            abort_unless(isset(self::FIELDS[$field]), 404);

            $text = trim($text);
            $limit = $field === 'internal_notes' ? 4000 : 500;
            Validator::make(['noteText' => $text], ['noteText' => EstimateText::rules($limit)], [], ['noteText' => __(self::FIELDS[$field])])->validate();

            if ($locked->getAttribute($field) !== $original) {
                throw ValidationException::withMessages(['noteText' => __('This note changed. Cancel and reopen it to see the saved text.')]);
            }

            $value = EstimateText::optional($text);
            if ($value === $original) {
                return;
            }

            $locked->forceFill([$field => $value])->save();
            $this->recordAuditEvent->handle(
                AuditAction::LeadEstimateNoteChanged,
                $locked->lead,
                actor: $actor,
                before: ['estimate' => $locked->id, 'field' => $field, 'characters' => mb_strlen(EstimateText::plain($original))],
                after: ['estimate' => $locked->id, 'field' => $field, 'characters' => mb_strlen(EstimateText::plain($value))],
                location: $locked->location,
            );
        });
    }
}
