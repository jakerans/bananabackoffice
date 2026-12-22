<?php

namespace App\Livewire\Concerns;

use App\Actions\Estimates\SaveEstimateArea;
use App\Actions\Estimates\SaveEstimateRoom;
use App\Actions\Estimates\SaveEstimateSurface;
use App\Enums\RateCalculation;
use App\Enums\RateMeasure;
use App\Models\Estimate;
use App\Models\EstimateArea;
use App\Models\EstimateOption;
use App\Models\EstimateSurface;
use App\Models\ProductionRate;
use App\Support\Pricing\Decimal;
use App\Support\Pricing\EstimateInput;
use App\Support\Pricing\EstimateText;
use App\Support\Pricing\PricedArea;
use App\Support\Pricing\PricedSurface;
use App\Support\Pricing\PricingEngine;
use Flux\Flux;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;

/**
 * @property-read PricedArea $roomPrice
 * @property-read PricedSurface|null $surfacePreview
 * @property-read string $roomSummary
 * @property-read string $generatedRoomDescription
 * @property-read Estimate $estimate
 * @property-read EstimateOption $option
 * @property-read ProductionRate|null $chosenRate
 *
 * @phpstan-import-type Row from SaveEstimateRoom
 */
trait StagesEstimateArea
{
    #[Locked]
    public ?string $roomVersion = null;

    #[Locked]
    public ?int $roomId = null;

    #[Locked]
    public ?int $roomFocus = null;

    #[Locked]
    public string $roomStatus = 'included';

    /** @var array<string, mixed> */
    #[Locked]
    public array $roomDetails = [];

    /** @var array<string, mixed> */
    public array $roomNotes = ['client_note' => '', 'crew_note' => ''];

    /** @var list<Row> */
    #[Locked]
    public array $roomRows = [];

    #[Locked]
    public bool $stagingSurface = false;

    #[Locked]
    public ?int $roomIndex = null;

    #[Locked]
    public string $roomSurfaceStatus = 'included';

    #[Locked]
    public ?int $removingRoomRow = null;

    private function beginRoomDraft(?EstimateArea $area = null): void
    {
        $this->authorize('update', $this->estimate);
        abort_if($area && ($area->estimate_option_id !== $this->option->id || $area->scope_status === 'archived'), 403);
        $this->resetRoomDraft();
        $this->roomVersion = $this->option->scopeVersion();
        $this->roomStatus = $area->scope_status ?? ($this->addingOption ? 'optional' : 'included');
        $this->areaForm['description'] = (string) $area?->description;

        if ($area) {
            $this->roomId = $area->id;
            $this->roomDetails = $this->areaForm + [
                'scope_status' => $this->roomStatus,
                'notes' => $area->only(['client_note', 'crew_note']),
            ];
            foreach ($area->surfaces as $surface) {
                if ($surface->scope_status !== 'archived') {
                    $this->roomRows[] = ['origin' => $surface->id, 'attributes' => $surface->getAttributes(), 'input' => null];
                }
            }
        }
    }

    private function detachRoomSurface(): void
    {
        $this->reset('stagingSurface', 'roomIndex', 'roomSurfaceStatus');
    }

    private function resetRoomDraft(): void
    {
        $this->detachRoomSurface();
        $this->resetMediaEditor();
        $this->reset('roomNotes', 'roomMedia', 'roomVersion', 'roomStatus', 'roomId', 'roomFocus', 'roomDetails', 'roomRows', 'removingRoomRow');
    }

    public function cancelRoom(): void
    {
        $this->resetRoomDraft();
        $this->resetValidation();
        Flux::modal('estimate-room')->close();
    }

    /** @return \Illuminate\Support\Collection<int, PricedSurface> */
    private function includedRoomSurfaces(): \Illuminate\Support\Collection
    {
        if ($this->roomDetails === []) {
            return collect();
        }

        return collect($this->roomPrice->surfaces)
            ->filter(fn ($row, $index) => $row->isCounted && ! in_array($this->roomRows[$index]['attributes']['scope_status'], ['archived', 'deleted'], true));
    }

    #[Computed]
    public function roomSummary(): string
    {
        return $this->includedRoomSurfaces()->map(fn ($row) => $row->input->rate->customerName())->implode(', ');
    }

    #[Computed]
    public function generatedRoomDescription(): string
    {
        $included = $this->includedRoomSurfaces()
            ->reject(fn ($row, $index) => $this->roomSurface($index)->visibility()['hide_from_customer']);

        return $included
            ->map(fn ($row) => EstimateText::plain($row->input->areaDescription))
            ->prepend($included->map(fn ($row) => $row->input->rate->customerName())->implode(', '))
            ->filter()->unique()->implode("\n");
    }

    public function editRoomDetails(): void
    {
        $this->authorizeRoom();
        $this->areaForm = array_diff_key($this->roomDetails, ['notes' => true]);
        if (blank($this->areaForm['description'] ?? null)) {
            $this->areaForm['description'] = $this->generatedRoomDescription;
        }
        $this->resetValidation();
        Flux::modal('estimate-area')->show();
    }

    public function stageRoomDetails(SaveEstimateArea $areas): void
    {
        $this->authorize('update', $this->estimate);
        abort_if($this->roomVersion === null, 403);
        $first = $this->roomDetails === [];
        $this->asForm('areaForm', function () use ($areas): void {
            $input = array_intersect_key($this->areaForm, self::NO_AREA + ['description' => '']);
            if (($input['description'] ?? null) === $this->generatedRoomDescription) {
                $input['description'] = '';
            }
            $input['id'] = $this->roomId;
            $input['scope_status'] = $this->roomStatus;
            $room = $this->roomId === null ? null : $this->area($this->roomId);
            $areas->prepare($this->estimate, $this->option, $room, $input);
            $this->roomDetails = $input + ['notes' => $this->roomDetails['notes'] ?? []];
        });

        Flux::modal('estimate-area')->close();
        if ($first) {
            Flux::modal('estimate-room')->show();
            $this->addRoomSurface();
        }
    }

    public function editRoomNotes(): void
    {
        $this->authorizeRoom();
        $this->resetValidation();
        $this->roomNotes = $this->roomDetails['notes'] + ['client_note' => '', 'crew_note' => ''];
        Flux::modal('estimate-room')->close();
        Flux::modal('estimate-room-notes')->show();
    }

    public function stageRoomNotes(): void
    {
        $this->authorizeRoom();
        $this->asForm('roomNotes', function (): void {
            $this->roomDetails['notes'] = SaveEstimateRoom::notes($this->roomNotes);
        });

        Flux::modal('estimate-room-notes')->close();
    }

    private function authorizeRoom(): void
    {
        $this->authorize('update', $this->estimate);
        abort_if($this->roomVersion === null || $this->roomDetails === [], 403);
    }

    #[Computed]
    public function roomPrice(): PricedArea
    {
        $room = (new EstimateArea)->forceFill($this->roomDetails);
        $surfaces = new Collection;
        foreach ($this->roomRows as $row) {
            $surfaces->push((new EstimateSurface)->setRawAttributes($row['attributes']));
        }
        $room->setRelation('surfaces', $surfaces);

        return app(PricingEngine::class)->price(new EstimateInput($this->estimate->hourly_rate_cents, [$room->toInput()]))->areas[0];
    }

    public function addRoomSurface(bool $optional = false): void
    {
        $this->authorizeRoom();
        abort_if($optional && $this->roomStatus !== 'included', 403);
        $this->resetValidation();
        $this->stagingSurface = true;
        $this->roomIndex = null;
        $this->roomSurfaceStatus = $optional ? 'optional' : 'included';
        $this->surfaceForm = ['area_id' => $this->roomId] + self::NO_SURFACE;
        Flux::modal('estimate-surface')->show();
    }

    public function editRoomSurface(int $index): void
    {
        $surface = $this->roomSurface($index);
        $this->resetValidation();
        $this->stagingSurface = true;
        $this->roomIndex = $index;
        $this->roomSurfaceStatus = $surface->scope_status;
        $this->surfaceForm = [
            'id' => $surface->id,
            'area_id' => $this->roomId,
            'category_id' => (string) $surface->productionRate?->rate_category_id,
            'production_rate_id' => (string) $surface->production_rate_id,
            'coats' => (string) $surface->coats,
            'quantity' => Decimal::plain($surface->quantity),
            'paint_product_id' => (string) $surface->paint_product_id,
            'prep_hours' => (string) Decimal::plain($surface->prep_hours),
            'details' => $surface->editorDetails(),
            ...$surface->editorSettings(),
        ];
        Flux::modal('estimate-surface')->show();
    }

    /** Price the draft with the same saved rate, paint and measurements as Confirm. */
    #[Computed]
    public function surfacePreview(): ?PricedSurface
    {
        if (! $this->chosenRate) {
            return null;
        }

        $areaId = $this->stagingSurface ? $this->roomId : ($this->surfaceForm['area_id'] ?? null);
        $area = $this->option->areas->firstWhere('id', (int) $areaId);
        $origin = $this->stagingSurface
            ? ($this->roomRows[$this->roomIndex]['origin'] ?? null)
            : ($this->surfaceForm['id'] ?? null);
        $surface = $origin === null ? null : $area?->surfaces->firstWhere('id', (int) $origin);
        if ((! $this->stagingSurface && ! $area) || ($origin !== null && ! $surface)) {
            return null;
        }

        $draft = $this->stagingSurface ? (new EstimateArea)->forceFill($this->roomDetails) : clone $area;
        try {
            $work = app(SaveEstimateSurface::class)->prepare($this->estimate, $draft, $surface ? clone $surface : null, $this->surfaceForm, $this->user());
        } catch (ValidationException) {
            return null;
        }
        $draft->setRelation('surfaces', new Collection([$work]));

        return app(PricingEngine::class)->price(new EstimateInput($this->estimate->hourly_rate_cents, [$draft->toInput()]))->areas[0]->surfaces[0];
    }

    public function selectSurfaceRate(int $id): void
    {
        $this->authorize('update', $this->estimate);
        $this->resetValidation();
        $this->surfaceForm['production_rate_id'] = (string) $id;
        unset($this->chosenRate);
        $this->updatedSurfaceFormProductionRateId();
        $this->surfaceForm['category_id'] = (string) $this->chosenRate?->rate_category_id;
        $this->surfaceForm['additional_products'] = [];
        $this->surfaceForm['visibility'] ??= ['show_coats' => false] + EstimateSurface::VISIBILITY;
        $this->surfaceForm['custom_hourly_rate'] ??= '';
        $this->surfaceForm['use_custom_hourly_rate'] ??= false;
        $this->surfaceForm['details'] = [
            'internal_label' => (string) $this->chosenRate?->name,
            'client_label' => (string) $this->chosenRate?->customer_label,
            'color' => '',
            'area_description' => '',
            'substrate_description' => '',
            'crew_note' => '',
        ];
        if ($this->stagingSurface && $this->roomIndex === null && $this->chosenRate?->measure !== RateMeasure::Count) {
            $this->stageRoomSurface();
        }
    }

    /** @return list<array{paint_product_id: string, color: string}> */
    #[Computed]
    public function surfaceProducts(): array
    {
        $rows = [[
            'paint_product_id' => (string) ($this->surfaceForm['paint_product_id'] ?? ''),
            'color' => (string) ($this->surfaceForm['details']['color'] ?? ''),
        ]];
        foreach ((array) ($this->surfaceForm['additional_products'] ?? []) as $row) {
            $rows[] = [
                'paint_product_id' => (string) ($row['paint_product_id'] ?? ''),
                'color' => (string) ($row['color'] ?? ''),
            ];
        }

        return $rows;
    }

    public function chooseSurfaceProduct(int $id, ?int $index = null): void
    {
        $this->selectSurfaceProduct($id, $index, null);
    }

    private function selectSurfaceProduct(int $id, ?int $index, ?string $color): void
    {
        $this->authorize('update', $this->estimate);
        abort_unless($this->paints->contains('id', $id), 404);
        $rows = $this->surfaceProducts();
        if ($index !== null) {
            abort_unless(isset($rows[$index]), 404);
            $rows[$index]['paint_product_id'] = (string) $id;
            if (filled($color)) {
                $rows[$index]['color'] = trim($color);
            }
        } elseif (blank($rows[0]['paint_product_id'])) {
            $rows[0] = ['paint_product_id' => (string) $id, 'color' => filled($color) ? trim($color) : ($rows[0]['color'] ?? '')];
        } else {
            $rows[] = ['paint_product_id' => (string) $id, 'color' => trim((string) $color)];
        }
        $this->setSurfaceProducts($rows);
    }

    public function removeSurfaceProduct(int $index): void
    {
        $rows = $this->surfaceProducts();
        abort_unless(isset($rows[$index]), 404);
        array_splice($rows, $index, 1);
        $this->setSurfaceProducts($rows);
    }

    public function moveSurfaceProduct(int $index, int $target): void
    {
        $rows = $this->surfaceProducts();
        abort_unless(isset($rows[$index], $rows[$target]), 404);
        $moved = array_splice($rows, $index, 1);
        array_splice($rows, $target, 0, $moved);
        $this->setSurfaceProducts($rows);
    }

    /** @param list<array{paint_product_id: string, color: string}> $rows */
    private function setSurfaceProducts(array $rows): void
    {
        $this->authorize('update', $this->estimate);
        abort_unless($this->chosenRate && $this->chosenRate->calculation !== RateCalculation::PricePerUnit, 403);
        $this->resetValidation();
        $primary = array_shift($rows);
        $this->surfaceForm['paint_product_id'] = $primary['paint_product_id'] ?? '';
        $this->surfaceForm['details']['color'] = $primary['color'] ?? '';
        $this->surfaceForm['additional_products'] = $rows;
        unset($this->surfaceProducts, $this->surfacePreview);
    }

    public function stageRoomSurface(): void
    {
        $this->authorizeRoom();
        abort_unless($this->stagingSurface, 403);
        $this->asForm('surfaceForm', function (): void {
            $index = $this->roomIndex;
            $original = $index === null ? null : $this->roomSurface($index);
            $origin = $this->roomRows[$index]['origin'] ?? null;
            $source = $origin === null ? null : $this->surface($origin);
            $area = (new EstimateArea)->forceFill($this->roomDetails);
            $input = array_intersect_key($this->surfaceForm, array_flip(['production_rate_id', 'coats', 'quantity', 'paint_product_id', 'prep_hours', 'details', 'additional_products', 'visibility', 'use_custom_hourly_rate', 'custom_hourly_rate']));
            $input['scope_status'] = $this->roomSurfaceStatus;
            $prepared = app(SaveEstimateSurface::class)->prepare($this->estimate, $area, $source, $input, $this->user());
            $prepared->scope_status = $this->roomSurfaceStatus;
            $attributes = $prepared->getAttributes();
            if ($original?->id === null) {
                unset($attributes['id']);
            }
            $this->roomRows[$index ?? count($this->roomRows)] = ['origin' => $origin, 'input' => $input, 'attributes' => $attributes];
        });
        $this->detachRoomSurface();
        Flux::modal('estimate-surface')->close();
    }

    private function roomSurface(int $index): EstimateSurface
    {
        $this->authorizeRoom();
        $attributes = $this->roomRows[$index]['attributes'] ?? abort(404);
        abort_if(in_array($attributes['scope_status'], ['archived', 'deleted'], true), 404);

        return (new EstimateSurface)->setRawAttributes($attributes);
    }

    public function moveRoomSurface(int $index, string $status): void
    {
        $this->roomSurface($index);
        abort_unless(in_array($status, ['included', 'optional', 'archived'], true), 403);
        abort_if($status === 'optional' && $this->roomStatus !== 'included', 403);
        $this->roomRows[$index]['attributes']['scope_status'] = $status;
    }

    public function duplicateRoomSurface(int $index): void
    {
        $this->roomSurface($index);
        $copy = $this->roomRows[$index];
        unset($copy['attributes']['id']);
        $this->roomRows[] = $copy;
    }

    public function confirmRoomRemoval(int $index): void
    {
        $this->roomSurface($index);
        $this->removingRoomRow = $index;
        Flux::modal('estimate-room-remove')->show();
    }

    public function deleteRoomSurface(): void
    {
        $index = $this->removingRoomRow ?? abort(403);
        $this->roomSurface($index);
        $this->roomRows[$index]['attributes']['scope_status'] = 'deleted';
        $this->removingRoomRow = null;
        Flux::modal('estimate-room-remove')->close();
    }

    public function commitRoom(SaveEstimateRoom $rooms): void
    {
        $this->persistRoom($rooms);
        $this->cancelRoom();
    }

    private function persistRoom(SaveEstimateRoom $rooms): void
    {
        $this->authorizeRoom();
        $this->resetValidation();
        try {
            $rooms->handle($this->estimate, $this->option, $this->roomDetails, $this->roomRows, (string) $this->roomVersion, $this->user(), $this->roomMedia);
        } catch (ValidationException $exception) {
            throw ValidationException::withMessages(['room' => $exception->validator->errors()->first()]);
        }
        $this->changed();
    }
}
