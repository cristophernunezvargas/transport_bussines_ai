<?php

namespace App\Livewire\Trips;

use App\Enums\TripStatus;
use App\Http\Requests\StoreTripRequest;
use App\Models\Customer;
use App\Models\Driver;
use App\Models\Route;
use App\Models\Trip;
use App\Models\TripCharge;
use App\Models\Truck;
use Flux\Flux;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * A trip is one run of a truck within a day, from leaving the base until it
 * is back. Its km are counted once; each billed job inside it is a charge
 * with its own customer and amount (docs/decisions/0005).
 *
 * @phpstan-type ChargeRow array{
 *     key: string, id: int|null, customer_id: string,
 *     amount: float|int|string|null, description: string|null,
 *     suggested: bool, suggested_from: string|null,
 * }
 *
 * @property-read Collection<int, Trip> $sameDayTrips
 */
#[Title('Viajes')]
class Index extends Component
{
    use WithPagination;

    public string $search = '';

    public ?int $editingId = null;

    public string $truck_id = '';

    public string $driver_id = '';

    public string $route_id = '';

    public ?float $distance = null;

    /**
     * The trip's charges as edited in the form. `suggested` is true while the
     * amount was filled in for the person, so changing the customer or route
     * may replace it; a typed amount is never overwritten.
     *
     * @var list<ChargeRow>
     */
    public array $charges = [];

    /**
     * "Fecha de realización" — the trip's completion date. Defaults to
     * today but stays editable, since a trip is sometimes entered a few
     * days after it actually happened.
     */
    public ?string $actual_end = null;

    /**
     * Mount the component.
     */
    public function mount(): void
    {
        $this->authorize('viewAny', Trip::class);
        $this->resetForm();
    }

    public function updatingSearch(): void
    {
        $this->resetPage();
    }

    /**
     * @return LengthAwarePaginator<int, Trip>
     */
    #[Computed]
    public function trips(): LengthAwarePaginator
    {
        return Trip::query()
            ->with(['truck', 'driver', 'route', 'charges.customer'])
            ->when($this->search !== '', function ($query): void {
                $term = "%{$this->search}%";
                $query->whereHas('truck', fn ($q) => $q->where('plate', 'like', $term))
                    ->orWhereHas('driver', fn ($q) => $q->where('name', 'like', $term))
                    ->orWhereHas('route', fn ($q) => $q->where('name', 'like', $term))
                    ->orWhereHas('charges.customer', fn ($q) => $q->where('name', 'like', $term));
            })
            ->orderByDesc('actual_end')
            ->orderByDesc('id')
            ->paginate(10);
    }

    /**
     * @return array<int, string>
     */
    #[Computed]
    public function truckOptions(): array
    {
        return Truck::query()->orderBy('plate')->pluck('plate', 'id')->all();
    }

    /**
     * @return array<int, string>
     */
    #[Computed]
    public function driverOptions(): array
    {
        return Driver::query()->orderBy('name')->pluck('name', 'id')->all();
    }

    /**
     * @return array<int, string>
     */
    #[Computed]
    public function routeOptions(): array
    {
        return Route::query()->orderBy('name')->pluck('name', 'id')->all();
    }

    /**
     * @return array<int, string>
     */
    #[Computed]
    public function customerOptions(): array
    {
        return Customer::query()->orderBy('name')->pluck('name', 'id')->all();
    }

    /**
     * What is already recorded for the chosen truck on the chosen date: shown
     * in the form so a week can be captured without losing track, and the
     * basis of the duplicate warning.
     *
     * @return Collection<int, Trip>
     */
    #[Computed]
    public function sameDayTrips(): Collection
    {
        if ($this->truck_id === '' || ! $this->actual_end) {
            return new Collection;
        }

        return Trip::query()
            ->with(['route', 'charges.customer'])
            ->where('truck_id', $this->truck_id)
            ->whereDate('actual_end', $this->actual_end)
            ->when($this->editingId, fn ($query) => $query->whereKeyNot($this->editingId))
            ->orderBy('id')
            ->get();
    }

    /**
     * Same truck, route and date already recorded. Only a warning: two real
     * runs of one route on a day are possible.
     */
    #[Computed]
    public function isPossibleDuplicate(): bool
    {
        return $this->route_id !== '' && $this->sameDayTrips->contains('route_id', (int) $this->route_id);
    }

    /**
     * What the trip bills in total, VAT included — what the person types.
     */
    #[Computed]
    public function chargesTotal(): float
    {
        return round(array_sum(array_map(fn (array $row) => (float) $row['amount'], $this->charges)), 2);
    }

    /**
     * The VAT inside that total. An imported line keeps its invoice's VAT
     * while its amount is unchanged; any other amount carries the flat 13%.
     */
    #[Computed]
    public function chargesVat(): float
    {
        $stored = $this->editingId === null ? collect() : TripCharge::query()
            ->where('trip_id', $this->editingId)
            ->get()
            ->keyBy('id');

        return round(array_sum(array_map(
            fn (array $row) => $this->vatFor($stored->get($row['id'] ?? 0), (float) $row['amount']),
            $this->charges,
        )), 2);
    }

    /**
     * Selecting a route defaults the trip's distance to its standard_km
     * (docs/decisions/0002) and refreshes any suggested amounts.
     */
    public function updatedRouteId(): void
    {
        $route = $this->route_id !== '' ? Route::find($this->route_id) : null;

        if ($route !== null) {
            $this->distance = (float) $route->standard_km;
        }

        foreach (array_keys($this->charges) as $index) {
            $this->suggestAmount($index);
        }
    }

    /**
     * @param  string  $key  e.g. "0.customer_id"
     */
    public function updatedCharges(mixed $value, string $key): void
    {
        [$index, $field] = array_pad(explode('.', $key, 2), 2, '');
        $index = (int) $index;

        if (! isset($this->charges[$index])) {
            return;
        }

        if ($field === 'customer_id') {
            $this->suggestAmount($index);
        }

        if ($field === 'amount') {
            $row = $this->charges[$index];
            $row['suggested'] = false;
            $row['suggested_from'] = null;
            $this->putCharge($index, $row);
        }
    }

    public function addCharge(): void
    {
        $this->charges[] = $this->chargeRow();
    }

    /**
     * Drop a line from the form; nothing is deleted until the trip is saved.
     * A trip always keeps at least one charge.
     */
    public function removeCharge(int $index): void
    {
        if (count($this->charges) <= 1) {
            return;
        }

        $this->charges = array_values(array_filter($this->charges, fn (int $position) => $position !== $index, ARRAY_FILTER_USE_KEY));
        $this->resetErrorBag();
    }

    /**
     * Open the form to create a new trip.
     */
    public function create(): void
    {
        $this->authorize('create', Trip::class);

        $this->resetForm();
        Flux::modal('trip-form')->show();
    }

    /**
     * Open the form to edit an existing trip.
     */
    public function edit(Trip $trip): void
    {
        $this->authorize('update', $trip);

        $this->resetErrorBag();
        $this->editingId = $trip->id;
        $this->truck_id = (string) $trip->truck_id;
        $this->driver_id = (string) $trip->driver_id;
        $this->route_id = (string) $trip->route_id;
        $this->distance = $trip->distance !== null ? (float) $trip->distance : null;
        $this->actual_end = $trip->actual_end?->toDateString();

        $this->charges = array_values($trip->charges()->orderBy('id')->get()
            ->map(fn (TripCharge $charge) => $this->chargeRow($charge->id, (string) $charge->customer_id, (float) $charge->amount, $charge->description))
            ->all());

        // A trip with no charge rows yet shows its income as one line, with
        // the VAT added back since amounts are typed VAT included.
        if ($this->charges === []) {
            $this->charges = [$this->chargeRow(amount: $trip->price !== null ? round((float) $trip->price * (1 + TripCharge::VAT_RATE), 2) : null)];
        }

        Flux::modal('trip-form')->show();
    }

    /**
     * Save the trip and close the form.
     */
    public function save(): void
    {
        $trip = $this->persist();

        Flux::modal('trip-form')->close();
        $this->resetForm();

        Flux::toast(variant: 'success', text: $trip->wasRecentlyCreated ? __('Viaje creado.') : __('Viaje actualizado.'));
    }

    /**
     * Save a new trip and keep the form open for the next one, keeping the
     * date, truck and driver — capturing a week no longer means re-picking
     * everything (and silently falling back to today's date) each time.
     */
    public function saveAndAddAnother(): void
    {
        if ($this->editingId !== null) {
            $this->save();

            return;
        }

        $this->persist();

        $this->reset(['route_id', 'distance']);
        $this->charges = [$this->chargeRow()];
        unset($this->sameDayTrips, $this->isPossibleDuplicate, $this->chargesTotal, $this->chargesVat);

        Flux::toast(variant: 'success', text: __('Viaje guardado. Agrega el siguiente.'));
    }

    /**
     * Delete a trip (its charges go with it).
     */
    public function delete(Trip $trip): void
    {
        $this->authorize('delete', $trip);

        $trip->delete();

        unset($this->trips);
        Flux::toast(variant: 'success', text: __('Viaje eliminado.'));
    }

    /**
     * Reset the create/edit form back to its defaults.
     */
    public function resetForm(): void
    {
        $this->reset(['editingId', 'truck_id', 'driver_id', 'route_id', 'distance']);
        $this->charges = [$this->chargeRow()];
        $this->actual_end = now()->toDateString();
        $this->resetErrorBag();
    }

    /**
     * @return ChargeRow
     */
    private function chargeRow(?int $id = null, string $customerId = '', ?float $amount = null, ?string $description = null): array
    {
        return [
            'key' => Str::random(8),
            'id' => $id,
            'customer_id' => $customerId,
            'amount' => $amount,
            'description' => $description,
            'suggested' => false,
            'suggested_from' => null,
        ];
    }

    /**
     * @param  ChargeRow  $row
     */
    private function putCharge(int $index, array $row): void
    {
        $this->charges = array_values(array_replace($this->charges, [$index => $row]));
    }

    /**
     * Fill a line's amount with what that customer was last charged on this
     * route, only while the person has not typed one.
     */
    private function suggestAmount(int $index): void
    {
        $row = $this->charges[$index];
        $isEmpty = $row['amount'] === null || $row['amount'] === '';

        if (! $isEmpty && ! $row['suggested']) {
            return;
        }

        $last = $this->route_id === '' || $row['customer_id'] === '' ? null : TripCharge::query()
            ->select('trip_charges.*')
            ->join('trips', 'trips.id', '=', 'trip_charges.trip_id')
            ->where('trips.route_id', $this->route_id)
            ->where('trip_charges.customer_id', $row['customer_id'])
            ->when($this->editingId, fn ($query) => $query->where('trip_charges.trip_id', '!=', $this->editingId))
            ->orderByDesc('trips.actual_end')
            ->orderByDesc('trip_charges.id')
            ->with('trip')
            ->first();

        $row['amount'] = $last !== null ? (float) $last->amount : null;
        $row['suggested'] = $last !== null;
        $row['suggested_from'] = $last?->trip->actual_end?->format('d/m/Y');
        $this->putCharge($index, $row);
    }

    /**
     * Validate, authorize and persist the trip and its charges.
     */
    private function persist(): Trip
    {
        $trip = $this->editingId ? Trip::findOrFail($this->editingId) : null;

        $this->authorize($trip ? 'update' : 'create', $trip ?? Trip::class);

        $validated = Validator::make([
            'truck_id' => $this->truck_id,
            'driver_id' => $this->driver_id,
            'route_id' => $this->route_id,
            'distance' => $this->distance,
            // No odometer per trip: every distance is an estimate (ADR 0002),
            // including one adjusted by hand.
            'distance_estimated' => true,
            'actual_end' => $this->actual_end,
            'charges' => array_map(fn (array $row) => [
                'customer_id' => $row['customer_id'] === '' ? null : $row['customer_id'],
                'amount' => $row['amount'] === '' ? null : $row['amount'],
                'description' => trim((string) $row['description']) ?: null,
            ], $this->charges),
        ], StoreTripRequest::buildRules($this->customerOptionalRows($trip)), StoreTripRequest::chargeMessages())->validate();

        $lines = array_values($validated['charges']);
        unset($validated['charges']);
        $existing = $trip ? $trip->charges()->get()->keyBy('id') : collect();

        $lines = array_map(fn (int $index) => [
            'customer_id' => $lines[$index]['customer_id'],
            'amount' => $lines[$index]['amount'],
            'description' => $lines[$index]['description'],
            'tax' => $this->vatFor($existing->get($this->charges[$index]['id'] ?? 0), (float) $lines[$index]['amount']),
        ], array_keys($lines));

        // The trip's income is what is billed without VAT.
        $validated['price'] = round(array_sum(array_map(fn (array $line) => (float) $line['amount'] - $line['tax'], $lines)), 2);

        $trip = DB::transaction(function () use ($trip, $validated, $lines): Trip {
            if ($trip) {
                $trip->update($validated);
            } else {
                // Every trip is captured after the fact — never planned ahead
                // in this UI — so it's always completed.
                $validated['status'] = TripStatus::Completed;

                // created_by is intentionally not mass-assignable — set it directly.
                $trip = new Trip($validated);
                $trip->created_by = auth()->user()->id;
                $trip->save();
            }

            $this->syncCharges($trip, $lines);

            return $trip;
        });

        unset($this->trips);

        return $trip;
    }

    /**
     * Lines allowed to have no customer: only ones that already existed
     * without one (read from the database, never trusted from the form).
     *
     * @return list<int>
     */
    private function customerOptionalRows(?Trip $trip): array
    {
        if ($trip === null) {
            return [];
        }

        if (! $trip->charges()->exists()) {
            return [0];
        }

        $withoutCustomer = $trip->charges()->whereNull('customer_id')->pluck('id')->all();

        return array_keys(array_filter($this->charges, fn (array $row) => in_array($row['id'], $withoutCustomer, true)));
    }

    private function vatFor(?TripCharge $stored, float $amount): float
    {
        if ($stored !== null && abs((float) $stored->amount - $amount) < 0.005) {
            return (float) $stored->tax;
        }

        return TripCharge::vatIncludedIn($amount);
    }

    /**
     * Make the trip's charges match the form's lines. A line's id only
     * counts if it belongs to this trip.
     *
     * @param  list<array{customer_id: int|string|null, amount: int|float|string, description: string|null, tax: float}>  $lines
     */
    private function syncCharges(Trip $trip, array $lines): void
    {
        $existing = $trip->charges()->get()->keyBy('id');
        $kept = [];

        foreach ($lines as $index => $line) {
            $charge = $existing->get($this->charges[$index]['id'] ?? 0);

            if ($charge !== null && ! in_array($charge->id, $kept, true)) {
                $charge->update($line);
            } else {
                $charge = $trip->charges()->create($line);
            }

            $kept[] = $charge->id;
        }

        $trip->charges()->whereNotIn('id', $kept)->delete();
    }
}
