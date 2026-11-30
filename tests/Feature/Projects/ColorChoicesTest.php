<?php

use App\Actions\Estimates\SaveEstimateArea;
use App\Actions\Estimates\SaveEstimateSurface;
use App\Actions\Estimates\StartEstimate;
use App\Actions\Projects\TakeProject;
use App\Actions\Proposals\RecordProposalResult;
use App\Enums\EstimateType;
use App\Enums\Role;
use App\Models\ColorSpecificationLine;
use App\Models\Location;
use App\Models\PaintProduct;
use App\Models\PriceBook;
use App\Models\ProductionRate;
use App\Models\Project;
use App\Models\RateCategory;
use App\Models\User;
use App\Support\Projects\ColorChoices;
use App\Support\Queue\CallingHours;
use Livewire\Livewire;

/*
 * Slice 44 (docs/slice-44-colors-plan.md; decision 242): a job's colors are
 * picked from the rooms of the signed estimate and from the price book's
 * manufacturers and products. Made-up names only.
 */

beforeEach(function () {
    $this->lakeview = Location::factory()->create(['name' => 'Lakeview', 'deposit_percent' => 0]);
    $this->manager = User::factory()->withRoleAt(Role::LocationManager, $this->lakeview)->create(['name' => 'Morgan Manager']);
    $this->sam = User::factory()->withRoleAt(Role::SalesConsultant, $this->lakeview)->create(['name' => 'Sam Sales']);
    $this->pat = User::factory()->withRoleAt(Role::ProductionManager, $this->lakeview)->create(['name' => 'Pat Production']);

    $book = PriceBook::factory()->create(['hourly_rate_cents' => 5000]);
    $category = RateCategory::factory()->create(['price_book_id' => $book->id]);
    $paint = fn (string $name, ?string $maker): PaintProduct => PaintProduct::factory()->create(['price_book_id' => $book->id, 'name' => $name, 'manufacturer' => $maker, 'price_cents' => 3050, 'coverage_area' => '250']);
    $flat = $paint('Sample Flat', 'Acme Paint Co');
    $paint('Sample Satin', 'Acme Paint Co');
    $paint('Other Gloss', 'Zenith Coatings');
    $paint('No maker named', null);
    $rate = fn (string $name, string $label): ProductionRate => ProductionRate::factory()->create([
        'price_book_id' => $book->id, 'rate_category_id' => $category->id, 'name' => $name, 'customer_label' => $label, 'value_1' => '150', 'value_2' => '90', 'value_3' => null,
        'uses_coats' => true, 'default_coats' => 2, 'paint_product_id' => $flat->id,
    ]);
    $walls = $rate('Sample Walls Roll', 'Paint walls');
    $ceiling = $rate('Sample Ceiling Roll', 'Paint ceiling');

    $lead = bookableLead($this->lakeview);
    bookAppointment($lead, $this->sam, $this->manager);
    $this->travelTo(now()->timezone(CallingHours::timezoneFor($this->lakeview))->addDay()->setTime(15, 30));
    runAppointment($lead->fresh(), $this->sam);

    $estimate = app(StartEstimate::class)->handle($lead->fresh(), EstimateType::ResidentialInterior->value, $this->sam);
    $option = $estimate->options()->sole();

    foreach (['Bedroom' => [$walls, $ceiling], 'Hall' => [$walls]] as $name => $rates) {
        $room = app(SaveEstimateArea::class)->handle($estimate, $option, null, ['name' => $name, 'shape' => 'room', 'width' => '12', 'length' => '14', 'height' => '8'], $this->sam);

        foreach ($rates as $work) {
            app(SaveEstimateSurface::class)->handle($estimate, $room, null, ['production_rate_id' => $work->id, 'coats' => '2', 'paint_product_id' => $flat->id], $this->sam);
        }
    }

    $proposal = presentEstimate($estimate->refresh(), $this->sam);
    app(RecordProposalResult::class)->handle($lead->fresh(), $proposal, 'sold', ['optionId' => $option->id], $this->sam);

    $this->project = Project::query()->where('lead_id', $lead->id)->sole();
    completeHandoff($this->project, $this->sam);
    app(TakeProject::class)->handle($this->project->fresh(), $this->pat);
    $this->project = $this->project->fresh();
});

test('the choices are the signed estimate\'s rooms and work, and the price book\'s manufacturers and products', function () {
    $choices = ColorChoices::for($this->project);

    expect($choices->areas)->toBe([['name' => 'Bedroom', 'surfaces' => ['Paint walls', 'Paint ceiling']], ['name' => 'Hall', 'surfaces' => ['Paint walls']]])
        ->and($choices->manufacturers())->toBe(['Acme Paint Co', 'Zenith Coatings'])
        ->and($choices->products['Acme Paint Co'])->toBe(['Sample Flat', 'Sample Satin'])
        ->and($choices->surfaces(['Hall']))->toBe(['Paint walls'])
        ->and($choices->surfaces())->toBe(['Paint walls', 'Paint ceiling']);
});

test('one color goes to the whole job at once, chosen from the lists', function () {
    Livewire::actingAs($this->pat)->test('pages::projects.colors', ['project' => $this->project])
        ->call('openAdd')
        ->assertSeeHtml('data-test="color-areas"')
        ->call('everyArea')
        ->assertSet('areas', ['Bedroom', 'Hall'])
        ->set('line.surface', 'Paint walls')
        ->set('manufacturerChoice', 'Acme Paint Co')
        ->assertSee('Sample Satin')
        ->assertDontSee('Other Gloss')
        ->set('productChoice', 'Sample Satin')
        ->set('line.colorName', 'Quiet White')
        ->set('line.sheen', 'eggshell')
        ->call('saveLine')
        ->assertHasNoErrors();

    $lines = ColorSpecificationLine::query()->orderBy('position')->get();

    expect($lines->pluck('area')->all())->toBe(['Bedroom', 'Hall'])
        ->and($lines->pluck('manufacturer')->unique()->all())->toBe(['Acme Paint Co'])
        ->and($lines->pluck('product')->unique()->all())->toBe(['Sample Satin'])
        ->and($lines->pluck('color_name')->unique()->all())->toBe(['Quiet White']);
});

test('a room of its own gets its own color, and anything not in the lists is typed in', function () {
    $page = Livewire::actingAs($this->pat)->test('pages::projects.colors', ['project' => $this->project])
        ->call('openAdd')
        ->set('areas', ['Bedroom'])
        ->set('line.area', 'Front door')
        ->set('line.surface', 'Paint ceiling')
        ->set('manufacturerChoice', '__typed')
        ->set('line.manufacturer', 'Corner Hardware')
        ->set('line.product', 'House brand')
        ->set('line.colorName', 'Sky')
        ->set('line.sheen', 'flat')
        ->call('saveLine')
        ->assertHasNoErrors();

    $lines = ColorSpecificationLine::query()->orderBy('position')->get();

    expect($lines->pluck('area')->all())->toBe(['Bedroom', 'Front door'])
        ->and($lines->first())->manufacturer->toBe('Corner Hardware')->product->toBe('House brand');

    // Changing it opens on what was typed, shown as typed.
    $page->call('openChange', $lines->first()->id)
        ->assertSet('manufacturerChoice', '__typed')
        ->assertSet('line.manufacturer', 'Corner Hardware')
        ->set('manufacturerChoice', 'Zenith Coatings')
        ->set('productChoice', 'Other Gloss')
        ->call('saveLine')
        ->assertHasNoErrors();

    expect($lines->first()->fresh())->manufacturer->toBe('Zenith Coatings')->product->toBe('Other Gloss');
});

test('with nowhere ticked or typed, and no manufacturer chosen, it is refused as before', function () {
    Livewire::actingAs($this->pat)->test('pages::projects.colors', ['project' => $this->project])
        ->call('openAdd')
        ->set('line.surface', 'Walls')
        ->set('line.colorName', 'Sky')
        ->set('line.sheen', 'flat')
        ->call('saveLine')
        ->assertHasErrors(['line.area', 'line.manufacturer']);

    expect(ColorSpecificationLine::query()->count())->toBe(0);
});
