<?php

namespace App\Livewire\Trips;

use App\Enums\TripStatus;
use App\Http\Requests\StoreTripRequest;
use App\Models\Driver;
use App\Models\RateAgreement;
use App\Models\Route;
use App\Models\Trip;
use App\Models\Truck;
use Flux\Flux;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Validator;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithPagination;

/**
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

    public string $rate_agreement_id = '';

    public ?float $distance = null;

    public bool $distance_estimated = true;

    public ?float $price = null;

    /**
     * True while the price was filled in for the person (the route's last
     * price, or a rate agreement), so choosing another route may replace it.
     * A typed price is never overwritten.
     */
    public bool $price_suggested = false;

    /** Date of the trip the suggested price comes from, for the hint. */
    public ?string $price_suggested_from = null;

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
            ->with(['truck', 'driver', 'route'])
            ->when($this->search !== '', function ($query): void {
                $term = "%{$this->search}%";
                $query->whereHas('truck', fn ($q) => $q->where('plate', 'like', $term))
                    ->orWhereHas('driver', fn ($q) => $q->where('name', 'like', $term))
                    ->orWhereHas('route', fn ($q) => $q->where('name', 'like', $term));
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
     * Rate agreements for the currently selected route (or customer-wide
     * agreements with no route), used only to prefill the price/customer —
     * trips.price stays authoritative and editable after selection.
     *
     * @return array<int, string>
     */
    #[Computed]
    public function rateAgreementOptions(): array
    {
        if ($this->route_id === '') {
            return [];
        }

        return RateAgreement::query()
            ->with('customer')
            ->where('active', true)
            ->where(fn ($q) => $q->where('route_id', $this->route_id)->orWhereNull('route_id'))
            ->get()
            ->mapWithKeys(fn (RateAgreement $agreement) => [
                $agreement->id => "{$agreement->customer->name} — ₡".number_format((float) $agreement->price, 2),
            ])
            ->all();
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
            ->with('route')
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
     * Selecting a route defaults the trip's distance to its standard_km
     * (docs/decisions/0002) and clears any rate agreement tied to the
     * previous route.
     */
    public function updatedRouteId(): void
    {
        $this->rate_agreement_id = '';

        $route = $this->route_id !== '' ? Route::find($this->route_id) : null;

        if ($route !== null) {
            $this->distance = (float) $route->standard_km;
            $this->distance_estimated = true;
        }

        $this->suggestPrice();
    }

    public function updatedPrice(): void
    {
        $this->price_suggested = false;
        $this->price_suggested_from = null;
    }

    /**
     * A manual edit to the distance means it's no longer the route's
     * default — mark it as a real, non-estimated value.
     */
    public function updatedDistance(): void
    {
        $this->distance_estimated = false;
    }

    /**
     * Selecting a rate agreement defaults the price to its negotiated rate;
     * the field stays editable since trips.price is always authoritative.
     */
    public function updatedRateAgreementId(): void
    {
        $agreement = $this->rate_agreement_id !== '' ? RateAgreement::find($this->rate_agreement_id) : null;

        if ($agreement !== null) {
            $this->price = (float) $agreement->price;
            $this->price_suggested = true;
            $this->price_suggested_from = null;
        }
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

        $this->editingId = $trip->id;
        $this->truck_id = (string) $trip->truck_id;
        $this->driver_id = (string) $trip->driver_id;
        $this->route_id = (string) $trip->route_id;
        $this->rate_agreement_id = $trip->rate_agreement_id !== null ? (string) $trip->rate_agreement_id : '';
        $this->distance = $trip->distance !== null ? (float) $trip->distance : null;
        $this->distance_estimated = $trip->distance_estimated;
        $this->price = $trip->price !== null ? (float) $trip->price : null;
        $this->actual_end = $trip->actual_end?->toDateString();
        $this->price_suggested = false;
        $this->price_suggested_from = null;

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

        $this->reset(['route_id', 'rate_agreement_id', 'distance', 'price', 'price_suggested', 'price_suggested_from']);
        $this->distance_estimated = true;
        unset($this->sameDayTrips, $this->isPossibleDuplicate);

        Flux::toast(variant: 'success', text: __('Viaje guardado. Agrega el siguiente.'));
    }

    /**
     * Fill the price with what this route was last charged, on a new trip and
     * only while the person has not typed one.
     */
    private function suggestPrice(): void
    {
        if ($this->editingId !== null || ($this->price !== null && ! $this->price_suggested)) {
            return;
        }

        $last = $this->route_id === '' ? null : Trip::query()
            ->where('route_id', $this->route_id)
            ->where('price', '>', 0)
            ->orderByDesc('actual_end')
            ->orderByDesc('id')
            ->first();

        $this->price = $last !== null ? (float) $last->price : null;
        $this->price_suggested = $last !== null;
        $this->price_suggested_from = $last?->actual_end?->format('d/m/Y');
    }

    /**
     * Validate, authorize and persist the trip being created or edited.
     */
    private function persist(): Trip
    {
        $trip = $this->editingId ? Trip::findOrFail($this->editingId) : null;

        $this->authorize($trip ? 'update' : 'create', $trip ?? Trip::class);

        // Built explicitly (not $this->validate()) so an unselected
        // rate_agreement_id ('' from the select) can normalize to null
        // before the "nullable"+"integer" rule sees it.
        $validated = Validator::make([
            'truck_id' => $this->truck_id,
            'driver_id' => $this->driver_id,
            'route_id' => $this->route_id,
            'rate_agreement_id' => $this->rate_agreement_id !== '' ? $this->rate_agreement_id : null,
            'distance' => $this->distance,
            'distance_estimated' => $this->distance_estimated,
            'price' => $this->price,
            'actual_end' => $this->actual_end,
        ], StoreTripRequest::buildRules())->validate();

        if ($trip) {
            $trip->update($validated);
        } else {
            // Every trip is captured after the fact — never planned ahead in
            // this UI — so it's always completed, rather than asking for a
            // status too.
            $validated['status'] = TripStatus::Completed;

            // created_by is intentionally not mass-assignable — set it directly.
            $trip = new Trip($validated);
            $trip->created_by = auth()->user()->id;
            $trip->save();
        }

        unset($this->trips);

        return $trip;
    }

    /**
     * Delete a trip.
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
        $this->reset(['editingId', 'truck_id', 'driver_id', 'route_id', 'rate_agreement_id', 'distance', 'price', 'price_suggested', 'price_suggested_from']);
        $this->distance_estimated = true;
        $this->actual_end = now()->toDateString();
        $this->resetErrorBag();
    }
}
