<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A trip is one run of a truck in a day; each billed job inside it is a
 * charge with its own customer and amount (docs/decisions/0005).
 * `trips.price` stays, as the sum of the trip's charges.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('trip_charges', function (Blueprint $table) {
            $table->id();
            $table->foreignId('trip_id')->constrained()->cascadeOnDelete();
            // Required by the form; nullable only for trips recorded before
            // charges existed whose customer isn't known.
            $table->foreignId('customer_id')->nullable()->constrained()->restrictOnDelete();
            $table->decimal('amount', 15, 2);
            $table->string('description', 150)->nullable();
            $table->timestamps();
        });

        $this->backfill();
    }

    public function down(): void
    {
        Schema::dropIfExists('trip_charges');
    }

    /**
     * Every trip that already has a price gets one charge for it, with the
     * customer taken from its rate agreement or else its invoice. Trip rows
     * themselves are not modified.
     */
    private function backfill(): void
    {
        $now = now();

        DB::table('trips')
            ->leftJoin('rate_agreements', 'rate_agreements.id', '=', 'trips.rate_agreement_id')
            ->leftJoin('invoice_trip', 'invoice_trip.trip_id', '=', 'trips.id')
            ->leftJoin('invoices', 'invoices.id', '=', 'invoice_trip.invoice_id')
            ->whereNotNull('trips.price')
            ->select([
                'trips.id',
                'trips.price',
                DB::raw('coalesce(rate_agreements.customer_id, invoices.customer_id) as customer_id'),
            ])
            ->orderBy('trips.id')
            ->chunk(500, function ($trips) use ($now) {
                DB::table('trip_charges')->insert($trips->map(fn (object $trip) => [
                    'trip_id' => $trip->id,
                    'customer_id' => $trip->customer_id,
                    'amount' => $trip->price,
                    'created_at' => $now,
                    'updated_at' => $now,
                ])->all());
            });
    }
};
