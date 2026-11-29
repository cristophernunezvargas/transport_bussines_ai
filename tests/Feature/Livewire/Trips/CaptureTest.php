<?php

namespace Tests\Feature\Livewire\Trips;

use App\Livewire\Trips\Index;
use App\Models\Driver;
use App\Models\Route;
use App\Models\Trip;
use App\Models\Truck;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Capturing a week of trips: "save and add another", the duplicate warning
 * and the suggested price.
 */
class CaptureTest extends TestCase
{
    use RefreshDatabase;

    private Truck $truck;

    private Driver $driver;

    private Route $route;

    protected function setUp(): void
    {
        parent::setUp();

        $this->truck = Truck::factory()->create();
        $this->driver = Driver::factory()->create();
        $this->route = Route::factory()->create(['name' => 'Ruta Dota', 'standard_km' => 38.7]);

        $this->actingAs(User::factory()->admin()->create());
    }

    private function form(string $date = '2026-09-11'): Testable
    {
        return Livewire::test(Index::class)
            ->call('create')
            ->set('actual_end', $date)
            ->set('truck_id', (string) $this->truck->id)
            ->set('driver_id', (string) $this->driver->id);
    }

    private function previousTrip(float $price, string $date, ?Route $route = null): Trip
    {
        return Trip::factory()->create([
            'truck_id' => $this->truck->id,
            'route_id' => ($route ?? $this->route)->id,
            'price' => $price,
            'actual_end' => $date,
        ]);
    }

    public function test_save_and_add_another_keeps_date_truck_and_driver(): void
    {
        $this->form()
            ->set('route_id', (string) $this->route->id)
            ->set('price', 55000)
            ->call('saveAndAddAnother')
            ->assertHasNoErrors()
            ->assertSet('actual_end', '2026-09-11')
            ->assertSet('truck_id', (string) $this->truck->id)
            ->assertSet('driver_id', (string) $this->driver->id)
            ->assertSet('route_id', '')
            ->assertSet('price', null)
            ->assertSet('distance', null)
            ->assertSee('Ya anotados para este camión en esta fecha');

        $this->assertDatabaseCount('trips', 1);
    }

    public function test_an_invalid_trip_is_not_saved_and_the_form_keeps_its_values(): void
    {
        $this->form()
            ->set('route_id', (string) $this->route->id)
            ->call('saveAndAddAnother')
            ->assertHasErrors('price')
            ->assertSet('route_id', (string) $this->route->id);

        $this->assertDatabaseCount('trips', 0);
    }

    public function test_it_warns_about_the_same_route_truck_and_date_but_still_saves(): void
    {
        $this->previousTrip(50000, '2026-09-11');

        $this->form()
            ->set('route_id', (string) $this->route->id)
            ->assertSee('Ya hay un viaje de esta ruta')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertDatabaseCount('trips', 2);
    }

    public function test_there_is_no_duplicate_warning_on_another_date(): void
    {
        $this->previousTrip(50000, '2026-09-10');

        $this->form()->set('route_id', (string) $this->route->id)->assertDontSee('Ya hay un viaje de esta ruta');
    }

    public function test_the_routes_last_price_is_suggested(): void
    {
        $this->previousTrip(40000, '2026-09-01');
        $this->previousTrip(47000, '2026-09-08');

        $this->form()
            ->set('route_id', (string) $this->route->id)
            ->assertSet('price', 47000.0)
            ->assertSee('Último precio de esta ruta (08/09/2026)');
    }

    public function test_a_suggested_price_follows_the_route_but_a_typed_one_is_kept(): void
    {
        $other = Route::factory()->create();
        $this->previousTrip(47000, '2026-09-08');
        $this->previousTrip(90000, '2026-09-08', $other);

        $this->form()
            ->set('route_id', (string) $this->route->id)
            ->set('route_id', (string) $other->id)
            ->assertSet('price', 90000.0)
            ->set('price', 61000)
            ->set('route_id', (string) $this->route->id)
            ->assertSet('price', 61000.0);
    }

    public function test_editing_a_trip_never_replaces_its_price(): void
    {
        $other = Route::factory()->create();
        $this->previousTrip(90000, '2026-09-08', $other);
        $trip = $this->previousTrip(47000, '2026-09-09');

        Livewire::test(Index::class)
            ->call('edit', $trip)
            ->set('route_id', (string) $other->id)
            ->assertSet('price', 47000.0)
            ->assertDontSee('Guardar y agregar otro');
    }

    public function test_a_zero_price_is_pointed_out(): void
    {
        $this->form()->set('price', 0)->assertSee('El precio es ₡0');
    }
}
