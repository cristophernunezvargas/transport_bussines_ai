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
 * These migrations run over the owner's real trips on deploy, and the VAT one
 * changes their prices, so what they do (and undo) is pinned here. Uses
 * DatabaseMigrations because it changes the schema; every test leaves both
 * migrations applied so the rollback at the end works.
 */
class TripChargesMigrationTest extends TestCase
{
    use DatabaseMigrations;

    private function charges(): Migration
    {
        return require database_path('migrations/2026_11_28_203911_create_trip_charges_table.php');
    }

    private function vat(): Migration
    {
        return require database_path('migrations/2026_11_28_213213_add_vat_and_invoice_reference_to_trip_charges_table.php');
    }

    private function price(Trip $trip): ?string
    {
        $price = DB::table('trips')->where('id', $trip->id)->value('price');

        return $price === null ? null : (string) $price;
    }

    public function test_backfill_gives_each_priced_trip_one_charge_and_vat_is_taken_out_reversibly(): void
    {
        $this->vat()->down();
        $this->charges()->down();

        $customer = Customer::factory()->create();
        $withAgreement = Trip::factory()->create([
            'rate_agreement_id' => RateAgreement::factory()->create(['customer_id' => $customer->id])->id,
            'price' => 113000,
        ]);
        $withoutCustomer = Trip::factory()->create(['price' => 420000]);
        $withoutPrice = Trip::factory()->create(['price' => null]);
        $before = DB::table('trips')->orderBy('id')->get()->toJson();

        // Creating the charges doesn't touch the trips.
        $this->charges()->up();

        $this->assertSame($before, DB::table('trips')->orderBy('id')->get()->toJson());
        $backfilled = DB::table('trip_charges')->get()->keyBy('trip_id');
        $this->assertCount(2, $backfilled);
        $this->assertSame($customer->id, (int) $backfilled[$withAgreement->id]->customer_id);
        $this->assertNull($backfilled[$withoutCustomer->id]->customer_id);

        // The VAT migration keeps what was billed and lowers the income.
        $this->vat()->up();

        $charges = TripCharge::query()->get()->keyBy('trip_id');
        $this->assertSame('113000.00', $charges[$withAgreement->id]->amount);
        $this->assertSame('13000.00', $charges[$withAgreement->id]->tax);
        $this->assertSame('100000.00', $this->price($withAgreement));
        $this->assertSame('48318.58', $charges[$withoutCustomer->id]->tax);
        $this->assertSame('371681.42', $this->price($withoutCustomer));
        $this->assertNull($this->price($withoutPrice));

        // Rolling it back restores the previous prices exactly.
        $this->vat()->down();

        $this->assertSame('113000.00', $this->price($withAgreement));
        $this->assertSame('420000.00', $this->price($withoutCustomer));

        $this->vat()->up();
    }
}
