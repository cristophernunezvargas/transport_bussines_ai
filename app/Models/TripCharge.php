<?php

namespace App\Models;

use Database\Factories\TripChargeFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One billed job inside a trip: who pays and how much
 * (docs/decisions/0005). A trip's `price` is the sum of its charges.
 *
 * @property int $id
 * @property int $trip_id
 * @property int|null $customer_id
 * @property string $amount
 * @property string|null $description
 */
#[Fillable(['trip_id', 'customer_id', 'amount', 'description'])]
class TripCharge extends Model
{
    /** @use HasFactory<TripChargeFactory> */
    use HasFactory;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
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
