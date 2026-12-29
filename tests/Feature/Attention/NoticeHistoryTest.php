<?php

use App\Enums\Role;
use App\Models\Location;
use App\Models\User;
use Livewire\Livewire;

test('personal history filters notices, preserves read state and checks access again', function () {
    $this->travelTo('2026-10-07 14:00:00');
    $location = Location::factory()->create();
    $manager = User::factory()->withRoleAt(Role::LocationManager, $location)->create();
    $sales = User::factory()->withRoleAt(Role::SalesConsultant, $location)->create();
    $lead = bookableLead($location);
    bookAppointment($lead, $sales, $manager);

    $this->get(route('notices'))->assertRedirect(route('login'));
    $this->actingAs($manager)->get(route('notices'))->assertOk()->assertSee('No notices yet.');
    $this->actingAs($sales)->get(route('notices'))->assertOk()->assertSee(route('leads.show', $lead))
        ->assertSee('A new appointment was booked');
    $history = Livewire::test('pages::notifications.history')
        ->set('group', 'Jobs')->assertSee('No notices in this area')
        ->set('group', 'Appointments')->assertSee('A new appointment was booked');
    expect($sales->unreadNotifications()->count())->toBe(1);

    $sales->accessGrants()->delete();
    $this->actingAs($sales->fresh());
    $history->call('$refresh')->assertSee('This notice is no longer available.')
        ->assertDontSee('A new appointment was booked')->assertDontSee(route('leads.show', $lead));
});
