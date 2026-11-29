<?php

namespace App\Models;

use Database\Factories\TripChargeFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One billed job inside a trip: who pays and how much
 * (docs/decisions/0005). `amount` is what the customer is billed, VAT
 * included, and `tax` the VAT inside it (docs/decisions/0006). A trip's
 * `price` — its income — is the sum of `amount - tax` over its charges.
 *
 * @property int $id
 * @property int $trip_id
 * @property int|null $customer_id
 * @property string $amount
 * @property string $tax
 * @property string|null $description
 * @property string|null $invoice_key
 * @property string|null $invoice_number
 * @property int|null $invoice_line
 * @property int|null $invoice_part
 */
#[Fillable(['trip_id', 'customer_id', 'amount', 'tax', 'description', 'invoice_key', 'invoice_number', 'invoice_line', 'invoice_part'])]
class TripCharge extends Model
{
    /** @use HasFactory<TripChargeFactory> */
    use HasFactory;

    /** Costa Rica's VAT (IVA), flat for every service of this company (discovery §L.2 #10). */
    public const VAT_RATE = 0.13;

    /**
     * The VAT contained in an amount that already includes it.
     */
    public static function vatIncludedIn(float $amount): float
    {
        return round($amount - round($amount / (1 + self::VAT_RATE), 2), 2);
    }

    /**
     * What this charge earns: the billed amount without VAT.
     */
    public function netAmount(): float
    {
        return round((float) $this->amount - (float) $this->tax, 2);
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'tax' => 'decimal:2',
        ];
    }

    /**
     * @return BelongsTo<Trip, $this>
     */
    public function trip(): BelongsTo
    {
        return $this->belongsTo(Trip::class);
    }

    /**
     * Includes deleted customers, so past charges keep their name.
     *
     * @return BelongsTo<Customer, $this>
     */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class)->withTrashed();
    }
}
