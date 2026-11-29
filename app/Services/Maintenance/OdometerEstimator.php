<?php

namespace App\Services\Maintenance;

use App\Enums\TripStatus;
use App\Models\Maintenance;
use App\Models\Trip;
use App\Models\Truck;
use Carbon\CarbonInterface;

/**
 * The truck's estimated odometer today, per docs/decisions/0002 point 3:
 * the last real reading **plus** the km of the completed trips made since.
 *
 * The last real reading ("anchor") is the most recent maintenance odometer,
 * dated by the service's completion (or entry) date. A truck with no service
 * reading yet is anchored at its starting odometer (`current_odometer`, only
 * entered when the truck is created), dated the day the truck was created.
 *
 * Only trips dated **after** the anchor day count: a reading taken that day
 * may already include that day's driving.
 *
 * Computed on read and never stored, so editing, back-dating or deleting a
 * trip corrects the estimate by itself.
 */
class OdometerEstimator
{
    public function forTruck(Truck $truck): float
    {
        return $this->forTrucks([$truck])[$truck->id];
    }

    /**
     * Two queries however many trucks are given.
     *
     * @param  iterable<array-key, Truck>  $trucks
     * @return array<int, float> keyed by truck id
     */
    public function forTrucks(iterable $trucks): array
    {
        $trucks = collect($trucks)->keyBy('id');

        if ($trucks->isEmpty()) {
            return [];
        }

        $readings = Maintenance::query()
            ->whereIn('truck_id', $trucks->keys()->all())
            ->whereNotNull('odometer')
            ->orderByDesc('completion_date')
            ->orderByDesc('entry_date')
            ->orderByDesc('id')
            ->get(['truck_id', 'odometer', 'completion_date', 'entry_date'])
            ->unique('truck_id')
            ->keyBy('truck_id');

        $estimates = [];
        /** @var array<int, string> $anchorDays */
        $anchorDays = [];

        foreach ($trucks as $truck) {
            $reading = $readings->get($truck->id);

            $estimates[$truck->id] = (float) ($reading->odometer ?? $truck->current_odometer ?? 0);
            $anchorDays[$truck->id] = $this->day($reading !== null
                ? ($reading->completion_date ?? $reading->entry_date)
                : $truck->created_at);
        }

        $trips = Trip::query()
            ->where('status', TripStatus::Completed)
            ->whereIn('truck_id', array_keys($anchorDays))
            ->whereDate('actual_end', '>', collect($anchorDays)->min())
            ->get(['truck_id', 'actual_end', 'distance']);

        foreach ($trips as $trip) {
            if ($this->day($trip->actual_end) > $anchorDays[$trip->truck_id]) {
                $estimates[$trip->truck_id] += (float) $trip->distance;
            }
        }

        return array_map(fn (float $km) => round($km, 2), $estimates);
    }

    private function day(?CarbonInterface $date): string
    {
        return $date?->toDateString() ?? '0000-00-00';
    }
}
