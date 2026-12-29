<?php

use App\Enums\ContactRole;
use App\Enums\PropertyType;
use App\Enums\Role;
use App\Models\Account;
use App\Models\Contact;
use App\Models\Lead;
use App\Models\Location;
use App\Models\Property;
use App\Models\User;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

beforeEach(function () {
    Location::factory()->create(['name' => 'Lakeview']);

    $this->owner = User::factory()->withRoleEverywhere(Role::Owner)->create();
});

/**
 * The Customers page as an Owner sees it, across every location.
 */
function allCustomers(User $owner): Testable
{
    return Livewire::actingAs($owner)->withQueryParams(['location' => 'any'])->test('pages::customers.index');
}

test('customers are listed by name with their type, primary contact and properties', function () {
    $maria = Contact::factory()->named('Maria', 'Lopez')->create([
        'phone' => '5552013344', 'phone_normalized' => '+15552013344', 'email' => 'maria@example.com', 'email_normalized' => 'maria@example.com',
    ]);

    $household = Account::factory()->withPrimaryContact($maria)->create();

    Property::factory()->of($household)->create(['label' => 'Home', 'address_line1' => '123 Oak Street', 'address' => '123 Oak Street, Lakeview, GA 30301']);
    Property::factory()->of($household)->create(['label' => 'Rental', 'address_line1' => '456 Main Street']);
    Property::factory()->of($household)->create(['label' => 'Cabin']);

    $business = Account::factory()
        ->commercial('Bakery on Main')
        ->withPrimaryContact(Contact::factory()->named('Pat', 'Baker')->create(), [ContactRole::BusinessContact])
        ->create();

    Account::factory()->commercial('Zebra Storage')->create();

    allCustomers($this->owner)
        ->assertSeeHtml('href="'.route('customers.journey', $household).'"')
        ->assertSeeInOrder(['Bakery on Main', 'Commercial', 'Pat Baker'])
        ->assertSeeInOrder(['Bakery on Main', 'Maria Lopez', 'Zebra Storage'])
        // The first property by its label and short street; the city and ZIP code are left for the customer's page.
        ->assertSeeInOrder(['Maria Lopez', 'Residential', '(555) 201-3344', 'maria@example.com', 'Home — 123 Oak St', '+2 more'])
        ->assertDontSee('456 Main');
});

test('a bookmarked journey opens the main customer page with the same work and queue selected', function () {
    $job = soldProject(Location::factory()->create(), $this->owner);
    $account = $job->account;
    $query = ['project' => $job->id, 'stage' => 'handoff', 'queue' => 'production', 'queue_location' => $job->location_id];
    $canonical = url('/customers/'.$account->id).'?'.http_build_query($query);

    $this->actingAs($this->owner)->get('/customers/'.$account->id.'/journey?'.http_build_query($query))
        ->assertRedirect($canonical);
    $this->get($canonical)->assertOk()->assertSee($job->title)->assertSee('data-test="customer-journey"', false);
});

test('the list can be searched by what staff know about a customer', function (string $search) {
    $maria = Contact::factory()->named('Maria', 'Lopez')->create([
        'phone' => '(555) 201-3344', 'phone_normalized' => '+15552013344',
        'alternate_phone' => '555-777-8899', 'alternate_phone_normalized' => '+15557778899',
        'email' => 'Maria@Example.com', 'email_normalized' => 'maria@example.com',
    ]);
    $paula = Contact::factory()->named('Paula', 'Manager')->create();

    $account = Account::factory()
        ->commercial('Lopez Bakery')
        ->withPrimaryContact($maria, [ContactRole::Owner])
        ->withContact($paula, [ContactRole::PropertyManager])
        ->create();

    Property::factory()->of($account)->create(['address' => '14 Oak Street, Lakeview, GA 30377', 'address_line1' => '14 Oak Street', 'address_postal_code' => '30377']);

    Account::factory()->withPrimaryContact(Contact::factory()->named('Someone', 'Else')->create())->create();

    allCustomers($this->owner)
        ->set('search', $search)
        ->assertSee('Lopez Bakery')
        ->assertDontSee('Someone Else');
})->with([
    'the business name, any case' => ['lopez BAKERY'],
    'the primary contact, first and last name' => ['maria lopez'],
    'the primary contact, last name first' => ['Lopez Maria'],
    'another contact' => ['paula'],
    'the phone as people type it' => ['555-201'],
    'the last digits of the phone' => ['3344'],
    'the alternate phone' => ['777 8899'],
    'the email' => ['maria@EXAMPLE'],
    'the street' => ['14 oak'],
    'the zip code' => ['30377'],
]);

test('a household is found by its primary contact\'s name', function () {
    Account::factory()->withPrimaryContact(Contact::factory()->named('Maria', 'Lopez')->create())->create();
    Account::factory()->withPrimaryContact(Contact::factory()->named('Someone', 'Else')->create())->create();

    allCustomers($this->owner)->set('search', 'maria lop')->assertSee('Maria Lopez')->assertDontSee('Someone Else');
});

test('an archived contact or property does not make a customer match a search', function () {
    $account = Account::factory()->commercial('Lopez Bakery')->create();
    $former = Contact::factory()->named('Former', 'Employee')->archived()->create();

    Account::factory()->commercial('Other Business')->withContact($former)->create();
    Property::factory()->of($account)->archived()->create(['address' => '99 Sold Street, Lakeview, GA 30301']);

    allCustomers($this->owner)
        ->set('search', 'Former')
        ->assertSee('No customers here')
        ->set('search', 'Sold Street')
        ->assertSee('No customers here');
});

test('the list can be narrowed to residential or commercial customers', function () {
    Account::factory()->withPrimaryContact(Contact::factory()->named('Maria', 'Lopez')->create())->create();
    Account::factory()->commercial('Bakery on Main')->create();

    allCustomers($this->owner)
        ->set('type', 'commercial')
        ->assertSee('Bakery on Main')
        ->assertDontSee('Maria Lopez')
        ->set('type', 'residential')
        ->assertSee('Maria Lopez')
        ->assertDontSee('Bakery on Main')
        ->set('type', 'not-a-type')
        ->assertSee(['Maria Lopez', 'Bakery on Main']);
});

test('archived customers are hidden until they are asked for', function () {
    Account::factory()->commercial('Current Customer')->create();
    Account::factory()->commercial('Closed Business')->archived()->create();

    allCustomers($this->owner)
        ->assertSee('Current Customer')
        ->assertDontSee('Closed Business')
        ->set('archived', true)
        ->assertSeeInOrder(['Closed Business', 'Archived'])
        ->assertSee('Current Customer');
});

test('an archived property is not counted or shown on the list', function () {
    $account = Account::factory()->commercial('Lopez Bakery')->create();

    Property::factory()->of($account)->create(['label' => 'Shop', 'address_line1' => '1 Main Street', 'type' => PropertyType::Commercial]);
    Property::factory()->of($account)->archived()->create(['label' => 'Sold', 'address_line1' => '99 Sold Street']);

    allCustomers($this->owner)->assertSee('Shop — 1 Main St')->assertDontSee('99 Sold')->assertDontSee('more');
});

test('open leads are counted, and only open ones', function () {
    $lakeview = Location::query()->sole();
    $account = Account::factory()->commercial('Lopez Bakery')->create();

    Lead::factory()->count(2)->at($lakeview)->from($account)->create();
    Lead::factory()->at($lakeview)->from($account)->working()->create();

    allCustomers($this->owner)->assertSeeInOrder(['Lopez Bakery', 'data-test="open-leads">3</span>'], false);
});

test('an empty list says so plainly', function () {
    allCustomers($this->owner)
        ->assertSee('No customers here')
        ->assertSee('A customer appears here once a lead you can see has been linked to them.');
});

test('an intake search expands to the other permitted locations and keeps its search term', function () {
    $here = Location::query()->sole();
    $other = Location::factory()->create();
    $hidden = Location::factory()->create();
    $agent = User::factory()->withRoleAt(Role::CallCenterAgent, $here)->withRoleAt(Role::CallCenterAgent, $other)->create();
    Lead::factory()->at($other)->from(Account::factory()->commercial('Meadow Barn')->create())->create();
    Lead::factory()->at($hidden)->from(Account::factory()->commercial('Meadow Cottage')->create())->create();

    Livewire::actingAs($agent)->withQueryParams(['location' => (string) $here->id, 'intake' => 1])->test('pages::customers.index')
        ->set('search', 'Meadow')->assertSee('Find a customer')->assertSee('Start a new inquiry')
        ->assertSee('Search my other locations')->assertDontSee('Meadow Barn')
        ->set('location', 'any')->assertSet('search', 'Meadow')->assertSee('Meadow Barn')->assertDontSee('Meadow Cottage');
});

test('the list is paged', function () {
    Account::factory()->count(26)->commercial()->create();

    $page = allCustomers($this->owner);

    expect(substr_count($page->html(), 'data-test="open-leads"'))->toBe(25);
});

test('clearing a customer search keeps intake mode and only returns active customers in permitted locations', function () {
    $here = Location::query()->sole();
    $other = Location::factory()->create();
    $hidden = Location::factory()->create();
    $agent = User::factory()->withRoleAt(Role::CallCenterAgent, $here)->withRoleAt(Role::CallCenterAgent, $other)->create();
    Lead::factory()->at($other)->from(Account::factory()->commercial('Other branch bakery')->create())->create();
    Lead::factory()->at($hidden)->from(Account::factory()->commercial('Hidden bakery')->create())->create();

    Livewire::actingAs($agent)->withQueryParams(['location' => (string) $here->id, 'intake' => 1])->test('pages::customers.index')
        ->set('search', 'Missing')->set('archived', true)->set('type', 'residential')
        ->call('clearFilters')->assertSet('search', '')->assertSet('type', '')->assertSet('archived', false)
        ->assertSee('Find a customer')->assertSee('Other branch bakery')->assertDontSee('Hidden bakery');
});
