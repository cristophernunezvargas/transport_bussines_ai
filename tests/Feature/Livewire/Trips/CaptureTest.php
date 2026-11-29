<?php

namespace Tests\Feature\Livewire\Trips;

use App\Livewire\Customers\Index as CustomersIndex;
use App\Livewire\Trips\Index;
use App\Models\Customer;
use App\Models\Driver;
use App\Models\Route;
use App\Models\Trip;
use App\Models\TripCharge;
use App\Models\Truck;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Capturing trips and their charges: totals, required customers, editing,
 * "save and add another", the duplicate warning and suggested amounts.
 */
class CaptureTest extends TestCase
{
    use RefreshDatabase;

    private Truck $truck;

    private Driver $driver;

    private Route $route;

    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->truck = Truck::factory()->create();
        $this->driver = Driver::factory()->create();
        $this->route = Route::factory()->create(['name' => 'Ruta Dota', 'standard_km' => 38.7]);
        $this->customer = Customer::factory()->create(['name' => 'Cliente A']);

        $this->actingAs(User::factory()->admin()->create());
    }

    private function form(string $date = '2026-09-11'): Testable
    {
        return Livewire::test(Index::class)
            ->call('create')
            ->set('actual_end', $date)
            ->set('truck_id', (string) $this->truck->id)
            ->set('driver_id', (string) $this->driver->id)
            ->set('route_id', (string) $this->route->id);
    }

    private function previousTrip(float $amount, string $date, ?Route $route = null, ?Customer $customer = null): Trip
    {
        $trip = Trip::factory()->create([
            'truck_id' => $this->truck->id,
            'route_id' => ($route ?? $this->route)->id,
            'price' => $amount,
            'actual_end' => $date,
        ]);
        $trip->charges()->create(['customer_id' => ($customer ?? $this->customer)->id, 'amount' => $amount]);

        return $trip;
    }

    public function test_one_trip_bills_several_jobs_and_its_price_is_their_sum(): void
    {
        $other = Customer::factory()->create();

        $this->form()
            ->set('charges.0.customer_id', (string) $this->customer->id)
            ->set('charges.0.amount', 80000)
            ->set('charges.0.description', 'escuelas')
            ->call('addCharge')
            ->set('charges.1.customer_id', (string) $other->id)
            ->set('charges.1.amount', 25000)
            ->call('addCharge')
            ->set('charges.2.customer_id', (string) $this->customer->id)
            ->set('charges.2.amount', 45000)
            ->assertSee('₡150,000')
            ->call('save')
            ->assertHasNoErrors();

        $trip = Trip::query()->sole();
        // Billed 150,000 with VAT; the income is each line without its 13%.
        $this->assertSame('132743.36', $trip->price);
        $this->assertSame('17256.64', number_format((float) $trip->charges()->sum('tax'), 2, '.', ''));
        $this->assertSame('38.70', $trip->distance); // km counted once
        $this->assertSame(['80000.00', '25000.00', '45000.00'], $trip->charges()->orderBy('id')->pluck('amount')->all());
        $this->assertSame('escuelas', $trip->charges()->orderBy('id')->value('description'));
    }

    public function test_every_charge_needs_a_customer_and_an_amount(): void
    {
        $this->form()
            ->set('charges.0.amount', 5000)
            ->call('addCharge')
            ->set('charges.1.customer_id', (string) $this->customer->id)
            ->call('save')
            ->assertHasErrors(['charges.0.customer_id', 'charges.1.amount']);

        $this->assertDatabaseCount('trips', 0);
        $this->assertDatabaseCount('trip_charges', 0);
    }

    public function test_a_trip_keeps_at_least_one_line(): void
    {
        $this->form()
            ->call('removeCharge', 0)
            ->assertCount('charges', 1)
            ->call('addCharge')
            ->call('removeCharge', 0)
            ->assertCount('charges', 1);
    }

    public function test_editing_updates_adds_and_removes_charges(): void
    {
        $trip = $this->previousTrip(50000, '2026-09-10');
        $removed = $trip->charges()->create(['customer_id' => $this->customer->id, 'amount' => 7000]);
        $kept = $trip->charges()->orderBy('id')->firstOrFail();

        Livewire::test(Index::class)
            ->call('edit', $trip)
            ->assertCount('charges', 2)
            ->call('removeCharge', 1)
            ->set('charges.0.amount', 52000)
            ->call('addCharge')
            ->set('charges.1.customer_id', (string) $this->customer->id)
            ->set('charges.1.amount', 3000)
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame('48672.57', $trip->fresh()->price);
        $this->assertSame('52000.00', $kept->fresh()->amount);
        $this->assertModelMissing($removed);
        $this->assertSame(2, $trip->charges()->count());
    }

    public function test_a_charge_of_another_trip_cannot_be_taken_over(): void
    {
        $mine = $this->previousTrip(50000, '2026-09-10');
        $theirs = $this->previousTrip(90000, '2026-09-09')->charges()->firstOrFail();

        Livewire::test(Index::class)
            ->call('edit', $mine)
            ->set('charges.0.id', $theirs->id)
            ->set('charges.0.amount', 1)
            ->call('save');

        $this->assertSame('90000.00', $theirs->fresh()->amount);
        $this->assertNotSame($mine->id, $theirs->fresh()->trip_id);
    }

    public function test_an_old_charge_without_a_customer_can_be_edited_but_new_lines_need_one(): void
    {
        $trip = Trip::factory()->create(['truck_id' => $this->truck->id, 'price' => 40000, 'actual_end' => '2026-09-10']);
        $trip->charges()->create(['customer_id' => null, 'amount' => 40000]);

        Livewire::test(Index::class)
            ->call('edit', $trip)
            ->set('distance', 90)
            ->call('save')
            ->assertHasNoErrors();

        Livewire::test(Index::class)
            ->call('edit', $trip)
            ->call('addCharge')
            ->set('charges.1.amount', 1000)
            ->call('save')
            ->assertHasErrors(['charges.1.customer_id']);
    }

    public function test_deleting_a_trip_deletes_its_charges(): void
    {
        $trip = $this->previousTrip(50000, '2026-09-10');

        Livewire::test(Index::class)->call('delete', $trip);

        $this->assertSame(0, TripCharge::query()->count());
    }

    public function test_a_customer_with_charges_cannot_be_deleted(): void
    {
        $this->previousTrip(50000, '2026-09-10');

        Livewire::test(CustomersIndex::class)->call('delete', $this->customer);

        $this->assertNotSoftDeleted($this->customer);
    }

    public function test_save_and_add_another_keeps_date_truck_and_driver(): void
    {
        $this->form()
            ->set('charges.0.customer_id', (string) $this->customer->id)
            ->set('charges.0.amount', 55000)
            ->call('saveAndAddAnother')
            ->assertHasNoErrors()
            ->assertSet('actual_end', '2026-09-11')
            ->assertSet('truck_id', (string) $this->truck->id)
            ->assertSet('driver_id', (string) $this->driver->id)
            ->assertSet('route_id', '')
            ->assertSet('distance', null)
            ->assertSet('charges.0.amount', null)
            ->assertSet('charges.0.customer_id', '')
            ->assertSee('Ya anotados para este camión en esta fecha');

        $this->assertDatabaseCount('trips', 1);
    }

    public function test_it_warns_about_the_same_route_truck_and_date_but_still_saves(): void
    {
        $this->previousTrip(50000, '2026-09-11');

        $this->form()
            ->assertSee('Ya hay un viaje de esta ruta')
            ->set('charges.0.customer_id', (string) $this->customer->id)
            ->call('save')
            ->assertHasNoErrors();

        $this->assertDatabaseCount('trips', 2);
    }

    public function test_there_is_no_duplicate_warning_on_another_date(): void
    {
        $this->previousTrip(50000, '2026-09-10');

        $this->form()->assertDontSee('Ya hay un viaje de esta ruta');
    }

    public function test_the_customers_last_amount_on_the_route_is_suggested(): void
    {
        $this->previousTrip(40000, '2026-09-01');
        $this->previousTrip(47000, '2026-09-08');
        $this->previousTrip(99000, '2026-09-09', customer: Customer::factory()->create());

        $this->form()
            ->set('charges.0.customer_id', (string) $this->customer->id)
            ->assertSet('charges.0.amount', 47000.0)
            ->assertSee('El último (08/09/2026)');
    }

    public function test_a_suggested_amount_follows_the_route_but_a_typed_one_is_kept(): void
    {
        $other = Route::factory()->create();
        $this->previousTrip(47000, '2026-09-08');
        $this->previousTrip(90000, '2026-09-08', $other);

        $this->form()
            ->set('charges.0.customer_id', (string) $this->customer->id)
            ->set('route_id', (string) $other->id)
            ->assertSet('charges.0.amount', 90000.0)
            ->set('charges.0.amount', 61000)
            ->set('route_id', (string) $this->route->id)
            ->assertSet('charges.0.amount', 61000);
    }

    public function test_editing_never_replaces_a_saved_amount(): void
    {
        $other = Route::factory()->create();
        $this->previousTrip(90000, '2026-09-08', $other);
        $trip = $this->previousTrip(47000, '2026-09-09');

        Livewire::test(Index::class)
            ->call('edit', $trip)
            ->set('route_id', (string) $other->id)
            ->assertSet('charges.0.amount', 47000.0)
            ->assertDontSee('Guardar y agregar otro');
    }
}
