<?php

namespace Tests\Feature\Livewire\Invoices;

use App\Livewire\Invoices\Import;
use App\Models\Customer;
use App\Models\Driver;
use App\Models\Route;
use App\Models\Trip;
use App\Models\TripCharge;
use App\Models\Truck;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Support\BuildsInvoiceXml;
use Tests\TestCase;

class ImportTest extends TestCase
{
    use BuildsInvoiceXml;
    use RefreshDatabase;

    private Truck $truck;

    private Driver $driver;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('tmp-for-tests');
        $this->truck = Truck::factory()->create(['plate' => 'CL100001', 'internal_no' => 'azul']);
        $this->driver = Driver::factory()->create(['name' => 'Iván']);
        $this->actingAs(User::factory()->admin()->create());
    }

    /**
     * @param  list<array<string, mixed>>  $invoices
     */
    private function upload(array $invoices, ?Testable $component = null): Testable
    {
        $files = array_map(
            fn (array $with) => UploadedFile::fake()->createWithContent('factura-'.($with['number'] ?? '8001').'.xml', $this->invoiceXml($with)),
            $invoices,
        );

        return ($component ?? Livewire::test(Import::class))->set('invoiceFiles', $files);
    }

    /**
     * @param  array<string, mixed>  $plan
     */
    private function withPlan(Testable $component, array $plan): Testable
    {
        return $component->set('planFile', UploadedFile::fake()->createWithContent('plan.json', (string) json_encode($plan)));
    }

    /**
     * @param  list<mixed>  $invoices
     * @return array<string, mixed>
     */
    private function planTrip(array $invoices, string $date = '2026-11-21', string $route = 'Walmart', float $km = 59.3): array
    {
        return ['date' => $date, 'truck' => 'CL100001', 'driver' => 'ivan', 'route' => $route, 'km' => $km, 'invoices' => $invoices];
    }

    public function test_guests_and_viewers_cannot_import(): void
    {
        auth()->logout();
        $this->get(route('invoices.import'))->assertRedirect(route('login'));

        $this->actingAs(User::factory()->viewer()->create());
        Livewire::test(Import::class)->assertForbidden();
    }

    public function test_uploading_fills_what_the_invoice_says_and_leaves_the_assignment_empty(): void
    {
        $this->upload([['number' => '8001'], ['number' => '8002', 'note' => 'Ruta Corralillo']])
            ->assertCount('rows', 2)
            ->assertSet('rows.0.date', '2026-11-21')
            ->assertSet('rows.1.date', null) // never assumed from the issue date
            ->assertSet('rows.0.truck_id', '')
            ->assertSee('La factura no la dice')
            ->assertSee('Falta completar');

        $this->assertDatabaseCount('trips', 0);
    }

    public function test_uploads_in_batches_add_up_and_are_counted(): void
    {
        $component = $this->upload([['number' => '8001']])->assertSee('Facturas leídas: 1');

        // The second batch repeats one invoice, which is not counted twice.
        $this->upload([['number' => '8001'], ['number' => '8002']], $component)
            ->assertSee('Facturas leídas: 2')
            ->assertCount('rows', 2);
    }

    public function test_confirming_creates_customer_route_trip_and_charges_with_vat_taken_out(): void
    {
        $component = $this->upload([['number' => '8001', 'total' => 113000], ['number' => '8002', 'total' => 56500]]);

        $this->withPlan($component, ['trips' => [$this->planTrip(['8001', '8002'])]])
            ->assertSee('2 cobros en 1 viajes nuevos')
            ->assertSee('Cooperativa de Prueba RL')
            ->call('confirm')
            ->assertHasNoErrors()
            ->assertCount('rows', 0)
            ->assertSee('Listo');

        $trip = Trip::query()->sole();
        $this->assertSame('150000.00', $trip->price); // 169,500 billed without VAT
        $this->assertSame('59.30', $trip->distance);
        $this->assertSame('2026-11-21', $trip->actual_end->toDateString());
        $this->assertSame($this->truck->id, $trip->truck_id);
        $this->assertSame($this->driver->id, $trip->driver_id);

        $customer = Customer::query()->sole();
        $this->assertSame('3004000001', $customer->tax_id);
        $this->assertSame(8, $customer->credit_days);
        $this->assertSame('Walmart', Route::query()->sole()->name);

        $charge = TripCharge::query()->orderBy('id')->firstOrFail();
        $this->assertSame('113000.00', $charge->amount);
        $this->assertSame('13000.00', $charge->tax);
        $this->assertNotNull($charge->invoice_key);
    }

    public function test_an_invoice_split_among_trips_keeps_its_exact_total_and_vat(): void
    {
        $component = $this->upload([['number' => '8449', 'total' => 420000]]);
        $trips = array_map(
            fn (int $day) => $this->planTrip(['8449'], "2026-11-{$day}"),
            [19, 20, 21],
        );

        $this->withPlan($component, ['trips' => $trips])->assertCount('rows', 3)->call('confirm')->assertHasNoErrors();

        $this->assertSame(3, Trip::query()->count());
        $this->assertSame(420000.0, (float) TripCharge::query()->sum('amount'));
        $this->assertSame(48318.58, round((float) TripCharge::query()->sum('tax'), 2));
        $this->assertSame(371681.42, round((float) Trip::query()->sum('price'), 2));
        $this->assertSame([1, 2, 3], TripCharge::query()->orderBy('invoice_part')->pluck('invoice_part')->all());
    }

    public function test_parts_that_do_not_add_up_block_the_whole_import(): void
    {
        $component = $this->upload([['number' => '8001'], ['number' => '8002']]);

        $this->withPlan($component, ['trips' => [$this->planTrip(['8001', ['number' => '8002', 'amount' => 1000]])]])
            ->assertSee('las partes suman')
            ->call('confirm');

        $this->assertDatabaseCount('trips', 0);
        $this->assertDatabaseCount('customers', 0);
        $this->assertDatabaseCount('routes', 0);
    }

    public function test_an_invoice_cannot_be_loaded_twice(): void
    {
        $plan = ['trips' => [$this->planTrip(['8001'])]];
        $this->withPlan($this->upload([['number' => '8001']]), $plan)->call('confirm');

        $this->upload([['number' => '8001']])
            ->assertCount('rows', 0)
            ->assertSee('Ya estaban cargadas');

        $this->assertDatabaseCount('trip_charges', 1);
    }

    public function test_a_later_invoice_joins_the_same_existing_trip(): void
    {
        $this->withPlan($this->upload([['number' => '8001']]), ['trips' => [$this->planTrip(['8001'])]])->call('confirm');

        $this->withPlan($this->upload([['number' => '8002', 'total' => 56500]]), ['trips' => [$this->planTrip(['8002'])]])
            ->assertSee('0 viajes nuevos y 1 que ya existen')
            ->call('confirm');

        $this->assertSame('150000.00', Trip::query()->sole()->price);
        $this->assertDatabaseCount('trip_charges', 2);
    }

    public function test_existing_customers_are_matched_by_tax_id_or_else_by_name(): void
    {
        $byId = Customer::factory()->create(['name' => 'Nombre corto', 'tax_id' => '3-004-000001']);
        $byName = Customer::factory()->create(['name' => 'Otra Cooperativa', 'tax_id' => null]);

        $component = $this->upload([['number' => '8001'], ['number' => '8002', 'customer' => 'otra cooperativa', 'tax_id' => '3004000002']])
            ->assertSet('rows.0.customer_name', 'Nombre corto');
        $this->withPlan($component, ['trips' => [$this->planTrip(['8001', '8002'])]])->call('confirm')->assertHasNoErrors();

        $this->assertDatabaseCount('customers', 2);
        $this->assertSame('3004000002', $byName->fresh()->tax_id);
        $this->assertSame(1, TripCharge::query()->where('customer_id', $byId->id)->count());
    }

    public function test_the_plan_can_rename_a_customer_and_reports_unknown_trucks(): void
    {
        $trip = [...$this->planTrip(['8001']), 'truck' => 'NO-EXISTE'];

        $component = $this->withPlan(Livewire::test(Import::class), ['customer_names' => ['3101000003' => 'ROMO'], 'trips' => [$trip]]);

        $this->upload([['number' => '8001', 'customer' => '3-101-000003', 'tax_id' => '3101000003']], $component)
            ->assertSet('rows.0.customer_name', 'ROMO')
            ->assertSet('rows.0.truck_id', '')
            ->assertSee('No encontré el camión «NO-EXISTE»');
    }

    public function test_the_plan_finds_a_truck_by_its_internal_number_and_uses_the_routes_km(): void
    {
        Route::factory()->create(['name' => 'Verdura', 'standard_km' => 35]);
        $trip = ['date' => '2026-11-25', 'truck' => 'Azul', 'driver' => 'Iván', 'route' => 'verdura', 'invoices' => ['8001']];

        $this->withPlan($this->upload([['number' => '8001']]), ['trips' => [$trip]])
            ->assertSet('rows.0.truck_id', (string) $this->truck->id)
            ->assertSet('rows.0.route_name', 'Verdura')
            ->assertSet('rows.0.km', 35.0);
    }

    public function test_rows_can_be_split_and_removed_by_hand(): void
    {
        $component = $this->upload([['number' => '8001', 'total' => 100001]]);
        $uid = $component->get('rows')[0]['uid'];

        $component->call('split', $uid)
            ->assertCount('rows', 2)
            ->assertSet('rows.0.amount', 50000.5)
            ->assertSet('rows.1.amount', 50000.5)
            ->call('removeRow', $uid)
            ->assertCount('rows', 1);
    }

    public function test_the_invoice_figures_cannot_be_altered_from_the_form(): void
    {
        $component = $this->upload([['number' => '8001', 'total' => 113000]]);
        $this->withPlan($component, ['trips' => [$this->planTrip(['8001'])]])
            ->set('rows.0.line_total', 999999)
            ->set('rows.0.amount', 999999)
            ->call('confirm');

        $this->assertDatabaseCount('trip_charges', 0);
    }

    public function test_a_file_that_is_not_an_invoice_is_reported(): void
    {
        $this->upload([['number' => '8001', 'root' => 'MensajeHacienda']])
            ->assertCount('rows', 0)
            ->assertSee('No es una factura electrónica');
    }
}
