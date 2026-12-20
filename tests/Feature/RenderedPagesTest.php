<?php

use App\Enums\Role;
use App\Models\Location;
use App\Models\User;
use App\Support\Access\CurrentLocation;
use Dom\HTMLDocument;
use Livewire\Livewire;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use Tests\TestCase;

beforeEach(function () {
    $finder = new ExecutableFinder;
    $this->chrome = getenv('CHROME_BIN') ?: $finder->find('google-chrome') ?? $finder->find('chromium')
        ?? $finder->find('chrome', null, [
            getenv('ProgramFiles').'/Google/Chrome/Application',
            getenv('LOCALAPPDATA').'/Google/Chrome/Application',
        ]);
    if (! $this->chrome && is_executable('/Applications/Google Chrome.app/Contents/MacOS/Google Chrome')) {
        $this->chrome = '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome';
    }
    if (! $this->chrome || ! $finder->find('node')) {
        $message = 'Rendered page checks require Node and Chrome or Chromium. Set CHROME_BIN for a custom path.';
        if (getenv('GITHUB_ACTIONS')) {
            $this->fail($message);
        }
        $this->markTestSkipped($message);
    }
});

/**
 * Capture a single response from the same authenticated test session. The
 * offline renderer can replay it, but cannot submit anything to the site.
 *
 * @return array<string, mixed>
 */
function renderedUpdate(TestCase $test, string $html, string $component, string $action): array
{
    $document = HTMLDocument::createFromString($html, LIBXML_NOERROR);
    foreach ($document->querySelectorAll('[wire\\:snapshot]') as $element) {
        $snapshot = $element->getAttribute('wire:snapshot');
        if (json_decode($snapshot, true, flags: JSON_THROW_ON_ERROR)['memo']['name'] === $component) {
            return $test->postJson(route('default-livewire.update'), [
                'components' => [[
                    'snapshot' => $snapshot,
                    'updates' => [],
                    'calls' => [['method' => $action, 'params' => [], 'path' => '']],
                ]],
            ], ['X-Livewire' => 'true'])->assertOk()->json();
        }
    }

    throw new RuntimeException("Missing component {$component}");
}

/** @param array<string, mixed> $fixtures */
function checkRenderedPage(string $chrome, string $scenario, string $html, array $fixtures = []): void
{
    $process = new Process(['node', 'tests/Support/rendered-page.mjs', $chrome], base_path());
    $process->setInput(json_encode(compact('scenario', 'html', 'fixtures'), JSON_THROW_ON_ERROR));
    $process->mustRun();

    expect(trim($process->getOutput()))->toBe('passed');
}

test('the compact menu and keyboard links reach every missing lead field above the footer', function () {
    config(['services.mapbox.token' => 'offline']);
    $location = Location::factory()->create(['name' => 'Harbor Heights and North Riverside Residential Services']);
    $agent = User::factory()->withRoleAt(Role::CallCenterAgent, $location)
        ->withRoleAt(Role::SalesConsultant, Location::factory()->create())->create();
    $html = $this->actingAs($agent)->withSession([CurrentLocation::SESSION_KEY => $location->id])
        ->get(route('leads.create'))->assertOk()->getContent();

    checkRenderedPage($this->chrome, 'intake', $html, [
        'save' => renderedUpdate($this, $html, 'pages::leads.create', 'save'),
        'enterAddressManually' => renderedUpdate($this, $html, 'pages::leads.create', 'enterAddressManually'),
    ]);
});

test('removing a customer link starts on Cancel and returns focus without making the change', function () {
    $location = Location::factory()->create();
    $agent = User::factory()->withRoleAt(Role::CallCenterAgent, $location)->create();
    $lead = bookableLead($location);
    $html = $this->actingAs($agent)->get(route('leads.show', $lead))->assertOk()->getContent();

    checkRenderedPage($this->chrome, 'confirmation', $html, [
        'openUnlinkCustomer' => renderedUpdate($this, $html, 'pages::leads.show', 'openUnlinkCustomer'),
    ]);
    expect($lead->fresh()->account_id)->toBe($lead->account_id);
});

test('a resumed handoff visibly identifies its job, restores the draft and offers the route back to Home', function () {
    $location = Location::factory()->create();
    $sales = User::factory()->withRoleAt(Role::SalesConsultant, $location)->create();
    $job = soldProject($location, $sales, ['title' => 'Exterior siding, trim and detached garage']);
    Livewire::actingAs($sales)->test('pages::projects.handoff', ['project' => $job])
        ->set('handoff.includedScope', 'All four sides.');
    $html = $this->get(route('projects.handoff', ['project' => $job, 'queue' => 'home']))->assertOk()->getContent();

    checkRenderedPage($this->chrome, 'handoff', $html, ['job' => $job->id, 'home' => route('dashboard')]);
});
