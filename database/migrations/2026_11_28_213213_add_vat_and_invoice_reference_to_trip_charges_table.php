<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * VAT is not income (owner decision, 2026-11-28, docs/decisions/0006). Each
 * charge keeps what the customer is billed (`amount`, VAT included) and the
 * VAT inside it (`tax`); `trips.price` becomes the sum of `amount - tax`.
 *
 * Charges recorded so far include VAT (confirmed by the owner), so the flat
 * 13% is taken out of them. `down()` restores the previous prices exactly,
 * because `amount` is never touched.
 *
 * The invoice columns remember which electronic invoice a charge came from,
 * so the same line can't be imported twice. `invoice_part` allows one
 * invoice line to be split among several trips.
 */
return new class extends Migration
{
    private const VAT_RATE = 0.13;

    public function up(): void
    {
        Schema::table('trip_charges', function (Blueprint $table) {
            $table->decimal('tax', 15, 2)->default(0)->after('amount');
            $table->char('invoice_key', 50)->nullable()->after('description');
            $table->string('invoice_number', 20)->nullable()->after('invoice_key');
            $table->unsignedSmallInteger('invoice_line')->nullable()->after('invoice_number');
            $table->unsignedSmallInteger('invoice_part')->nullable()->after('invoice_line');

            $table->unique(['invoice_key', 'invoice_line', 'invoice_part'], 'trip_charges_invoice_unique');
        });

        DB::table('trip_charges')->orderBy('id')->each(function (object $charge) {
            $amount = (float) $charge->amount;

            DB::table('trip_charges')->where('id', $charge->id)->update([
                'tax' => round($amount - round($amount / (1 + self::VAT_RATE), 2), 2),
            ]);
        });

        $this->setTripPrices(withoutVat: true);
    }

    public function down(): void
    {
        $this->setTripPrices(withoutVat: false);

        Schema::table('trip_charges', function (Blueprint $table) {
            $table->dropUnique('trip_charges_invoice_unique');
            $table->dropColumn(['tax', 'invoice_key', 'invoice_number', 'invoice_line', 'invoice_part']);
        });
    }

    /**
     * Only trips that have charges are touched.
     */
    private function setTripPrices(bool $withoutVat): void
    {
        $totals = DB::table('trip_charges')
            ->select('trip_id')
            ->selectRaw($withoutVat ? 'sum(amount - tax) as price' : 'sum(amount) as price')
            ->groupBy('trip_id')
            ->get();

        foreach ($totals as $total) {
            DB::table('trips')->where('id', $total->trip_id)->update(['price' => $total->price]);
        }
    }
};
