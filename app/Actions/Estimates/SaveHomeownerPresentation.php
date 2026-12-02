<?php

namespace App\Actions\Estimates;

use App\Models\Estimate;
use App\Models\User;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class SaveHomeownerPresentation
{
    public function __construct(private ChangeEstimate $changeEstimate) {}

    /** @param array<string, mixed> $form */
    public function handle(Estimate $estimate, array $form, User $actor): void
    {
        $this->changeEstimate->handle($estimate, $actor, function (Estimate $locked) use ($form): void {
            $form = array_map(fn (mixed $value): mixed => is_string($value) ? trim($value) : $value, $form);
            $wantsReference = filled($form['reference_url'] ?? null) || filled($form['reference_kind'] ?? null);
            $rules = array_fill_keys(array_keys(Estimate::PRESENTATION_SCOPE), ['nullable', 'string', 'max:1200']);
            $validated = Validator::make($form, [
                ...$rules,
                'reference_kind' => [Rule::requiredIf($wantsReference), 'nullable', 'string', Rule::in(array_keys(Estimate::PRESENTATION_REFERENCES))],
                'reference_url' => [Rule::requiredIf($wantsReference), 'nullable', 'string', 'max:2048', 'url:https'],
                'approved' => $wantsReference ? ['accepted'] : ['exclude'],
            ], ['approved.accepted' => __('Confirm this public page is approved to share, or remove the reference.')])->validate();

            unset($validated['approved']);
            $presentation = array_filter($validated, fn (mixed $value): bool => is_string($value) && $value !== '');
            $locked->forceFill(['homeowner_presentation' => $presentation === [] ? null : $presentation])->save();
        });
    }
}
