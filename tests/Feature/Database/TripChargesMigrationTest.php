<?php

namespace Tests\Feature\Database;

use App\Models\Customer;
use App\Models\RateAgreement;
use App\Models\Trip;
use App\Models\TripCharge;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The migration runs over the owner's real trips on deploy, so its backfill
 * is pinned here. Uses DatabaseMigrations because it changes the schema.
 */
class TripChargesMigrationTest extends TestCase
{
    use DatabaseMigrations;

    private function migration(): Migration
    {
        return require database_path('migrations/2026_11_28_203911_create_trip_charges_table.php');
    }

    public function test_each_existing_priced_trip_gets_one_charge_and_is_left_unchanged(): void
    {
        $this->migration()->down();

        $customer = Customer::factory()->create();
        $withAgreement = Trip::factory()->create([
            'rate_agreement_id' => RateAgreement::factory()->create(['customer_id' => $customer->id])->id,
            'price' => 75000.50,
        ]);
        $withoutCustomer = Trip::factory()->create(['price' => 40000]);
        $withoutPrice = Trip::factory()->create(['price' => null]);
        $before = DB::table('trips')->orderBy('id')->get()->toJson();

        $this->migration()->up();

        $charges = TripCharge::query()->get()->keyBy('trip_id');
        $this->assertCount(2, $charges);
        $this->assertSame('75000.50', $charges[$withAgreement->id]->amount);
        $this->assertSame($customer->id, $charges[$withAgreement->id]->customer_id);
        $this->assertSame('40000.00', $charges[$withoutCustomer->id]->amount);
        $this->assertNull($charges[$withoutCustomer->id]->customer_id);
        $this->assertFalse($charges->has($withoutPrice->id));
        $this->assertSame($before, DB::table('trips')->orderBy('id')->get()->toJson());
    }
}
