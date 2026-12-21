<?php

use App\Actions\Estimates\SaveEstimateArea;
use App\Enums\Role;
use App\Models\Location;
use App\Models\User;
use App\Support\Agreements\AgreementDetails;
use App\Support\Pricing\EstimateText;
use Livewire\Livewire;

test('an estimate keeps supported formatting and rejects active markup while legacy text stays literal', function () {
    $raw = EstimateText::PREFIX.'<div onclick="bad()"><b>Paint &amp; prep</b><i>trim</i><u>wall</u></div>'
        .'<ol><li><font color="#113355">Wash</font></li><li><span style="background-color: rgb(20, 80, 60); position: fixed;">Protect</span></li></ol>'
        .'<a href="javascript:bad()">No link</a><a href="https://example.org/paint" wire:click="delete">Details</a>'
        .'<script>bad()</script><svg><a href="data:text/html">Bad</a></svg><img src="bad()" onerror="bad()">';

    $saved = EstimateText::clean($raw);
    expect($saved)->toBe(EstimateText::PREFIX.'<div><b>Paint &amp; prep</b><i>trim</i><u>wall</u></div>'
        .'<ol><li><span style="color:#113355">Wash</span></li><li><span style="background-color:rgb(20, 80, 60)">Protect</span></li></ol>'
        .'No link<a href="https://example.org/paint" target="_blank" rel="noopener noreferrer">Details</a>');
    expect(EstimateText::html($raw)->toHtml())->toBe(EstimateText::html($saved)->toHtml());
    expect(EstimateText::html('<b>Literal & safe</b>')->toHtml())->toBe('&lt;b&gt;Literal &amp; safe&lt;/b&gt;');
    expect(EstimateText::plain(EstimateText::PREFIX.'<u>Paint</u><div>Two coats</div><div>Protect &amp; cover</div>'))->toBe("Paint\nTwo coats\nProtect & cover");
    expect(EstimateText::optional(EstimateText::PREFIX.'<div><br></div>'))->toBeNull();
});

test('a formatted room, line item and scope reach preview and plain agreement details while staff notes stay private', function () {
    $location = Location::factory()->create();
    $manager = User::factory()->withRoleAt(Role::LocationManager, $location)->create();
    $rep = User::factory()->withRoleAt(Role::SalesConsultant, $location)->create();
    $lead = bookableLead($location);
    bookAppointment($lead, $rep, $manager);
    $lead->refresh();
    $estimate = estimateFor($lead, $rep, ['Trip' => '20']);
    $option = $estimate->options->sole();
    $params = compact('lead', 'estimate');
    app(SaveEstimateArea::class)->handle($estimate, $option, null, [
        'name' => 'Den', 'shape' => 'room', 'width' => '10', 'length' => '12', 'height' => '8',
        'description' => EstimateText::PREFIX.'<b>Cover the piano.</b>',
    ], $rep);

    Livewire::actingAs($rep)->test('pages::leads.estimate', $params)
        ->assertSeeHtml('data-test="rich-areaForm.description"')
        ->call('editLineItem', $option->lineItems->sole()->id)
        ->set('lineItemForm.description', EstimateText::PREFIX.'<ul><li>Delivery</li><li>Pickup</li></ul><script>unsafe()</script>')
        ->call('saveLineItem')->assertHasNoErrors()
        ->call('editPresentation')
        ->set('presentationForm.recap', EstimateText::PREFIX.'<u>Welcome</u> <a href="https://example.org/unapproved">home</a>')
        ->call('savePresentation')->assertHasNoErrors()
        ->set('tab', 'work-order')
        ->call('editEstimateNote', 'crew_note')
        ->set('noteText', EstimateText::PREFIX.'<i>'.str_repeat('a', 501).'</i>')
        ->call('saveEstimateNote')->assertHasErrors(['noteText'])
        ->set('noteText', EstimateText::PREFIX.'<i>Protect the rug</i>')
        ->call('saveEstimateNote')->assertHasNoErrors()->assertSeeHtml('<i>Protect the rug</i>');

    Livewire::actingAs($rep)->test('pages::leads.estimate-present', $params)
        ->assertSeeHtml('<b>Cover the piano.</b>')
        ->assertSeeHtml('<ul><li>Delivery</li><li>Pickup</li></ul>')
        ->assertSeeHtml('<u>Welcome</u> home')
        ->assertDontSee('Protect the rug')->assertDontSee('unsafe()')->assertDontSee('example.org/unapproved');

    $details = app(AgreementDetails::class)->for($lead, $estimate->refresh(), $option->refresh(), null);
    expect($details['area_work'])->toContain('Den — Cover the piano.');
    expect($details['line_items'][0]['description'])->toBe("Delivery\nPickup");
    expect($details['scope'])->toBe(['recap' => 'Welcome home']);
});
