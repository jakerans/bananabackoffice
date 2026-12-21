<?php

namespace App\Livewire\Concerns;

use App\Actions\Estimates\ApplyEstimateTemplate;
use App\Actions\Estimates\SaveEstimateTemplate;
use App\Models\Estimate;
use App\Models\EstimateArea;
use App\Models\EstimateOption;
use App\Models\EstimateTemplate;
use Flux\Flux;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;

/**
 * @property-read Estimate $estimate
 * @property-read EstimateOption $option
 * @property-read bool $editable
 * @property-read Collection<int, EstimateTemplate> $savedEstimateTemplates
 */
trait ManagesEstimateTemplates
{
    /** @var array{option: int, version: string, mode: string, selection: ?string, name: ?string}|null */
    #[Locked]
    public ?array $templateReview = null;

    public string $templateName = '';

    /** @var array<mixed> */
    public array $templateDescriptions = [];

    /** @return Collection<int, EstimateTemplate> */
    #[Computed]
    public function savedEstimateTemplates(): Collection
    {
        if (! $this->editable) {
            return new Collection;
        }

        $estimate = $this->estimate;

        return EstimateTemplate::forContext($estimate->location_id, $estimate->price_book_id, $estimate->estimate_type)
            ->orderBy('name')->get(['id', 'name', 'revision', 'created_by']);
    }

    /** @return array<string, array{string, string}> */
    #[Computed]
    public function reusableDescriptions(): array
    {
        $choices = [];
        $labels = ['area_description' => __('Area View Description'), 'substrate_description' => __('Substrate View Description')];
        foreach ($this->option->areas->concat($this->option->lineItems) as $row) {
            if ($row->scope_status === 'archived') {
                continue;
            }
            if (filled($row->description)) {
                $choices[$row->scopeKey()] = [$row->name, $row->description];
            }
            if (! $row instanceof EstimateArea) {
                continue;
            }
            foreach ($row->surfaces->where('scope_status', '!=', 'archived') as $surface) {
                foreach ($labels as $field => $label) {
                    $text = $surface->rate['details'][$field] ?? null;
                    if (filled($text)) {
                        $choices[$surface->scopeKey().':'.$field] = [$row->name.' · '.$surface->rateSnapshot()->customerName().' · '.$label, $text];
                    }
                }
            }
        }

        return $choices;
    }

    public function openSaveEstimateTemplate(): void
    {
        $this->beginTemplateReview('save');
        Flux::modal('save-estimate-template')->show();
    }

    public function chooseMyTemplate(string $selection): void
    {
        $this->authorize('update', $this->estimate);
        $this->checkTemplateReview('save');
        $template = $selection === '' ? null : $this->findSavedTemplate($selection);
        abort_if($template !== null && $template->created_by !== $this->user()->id, 403);
        $this->resetValidation();
        $this->templateReview['selection'] = $template?->selection();
        $this->templateReview['name'] = $template?->name;
        $this->templateName = $template->name ?? '';
    }

    public function saveEstimateTemplate(SaveEstimateTemplate $save): void
    {
        $this->checkTemplateReview('save');
        $save->handle($this->estimate, $this->option->id, $this->templateReview['version'],
            $this->templateName, $this->user(), $this->templateReview['selection'], $this->templateDescriptions);

        $this->closeTemplateReview();
        unset($this->savedEstimateTemplates);
        Flux::modal('save-estimate-template')->close();
        Flux::toast(variant: 'success', text: __('Estimate template saved.'));
    }

    public function reviewEstimateTemplate(string $selection): void
    {
        $this->beginTemplateReview('apply');
        $template = $this->findSavedTemplate($selection);
        $this->templateReview['selection'] = $selection;
        $this->templateReview['name'] = $template->name;
        Flux::modal('apply-estimate-template')->show();
    }

    public function applyEstimateTemplate(ApplyEstimateTemplate $apply): void
    {
        $this->checkTemplateReview('apply');
        $apply->handle($this->estimate, $this->option->id, $this->templateReview['version'],
            (string) $this->templateReview['selection'], $this->user());

        $this->closeTemplateReview();
        $this->tab = 'estimate';
        $this->changed();
        Flux::modal('apply-estimate-template')->close();
        Flux::toast(variant: 'success', text: __('Template applied. Previous work is in Archived.'));
    }

    public function closeTemplateReview(): void
    {
        $this->reset('templateReview', 'templateName', 'templateDescriptions');
    }

    /** @phpstan-assert !null $this->templateReview */
    private function beginTemplateReview(string $mode): void
    {
        $this->authorize('update', $this->estimate);
        $this->resetValidation();
        $this->templateName = '';
        $this->templateDescriptions = [];
        $this->templateReview = [
            'option' => $this->option->id, 'version' => $this->reviewedScope,
            'mode' => $mode, 'selection' => null, 'name' => null,
        ];
    }

    /** @phpstan-assert !null $this->templateReview */
    private function checkTemplateReview(string $mode): void
    {
        if ($this->templateReview === null || $this->templateReview['mode'] !== $mode
            || $this->templateReview['option'] !== $this->option->id) {
            throw ValidationException::withMessages(['template' => __('Review this estimate again before continuing.')]);
        }
    }

    private function findSavedTemplate(string $selection): EstimateTemplate
    {
        return $this->savedEstimateTemplates->first(fn (EstimateTemplate $template): bool => $template->selection() === $selection)
            ?? throw ValidationException::withMessages(['template' => __('This template changed. Choose it again.')]);
    }
}
