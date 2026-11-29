<?php

namespace Tests\Feature\Http\Requests;

use App\Http\Requests\StoreTripRequest;
use App\Models\Customer;
use App\Models\Driver;
use App\Models\Route;
use App\Models\Truck;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Validator;
use Tests\TestCase;

/**
 * StoreTripRequest::buildRules() is shared verbatim by UpdateTripRequest and
 * by the Trips Livewire component, so testing it here covers all three.
 * `status` is deliberately not a field — the component always sets it
 * itself (every trip is captured after the fact). `actual_end` ("fecha de
 * realización") is a field, but can never be in the future.
 */
class TripRequestsTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array<string, mixed>
     */
    private function validPayload(): array
    {
        return [
            'truck_id' => Truck::factory()->create()->id,
            'driver_id' => Driver::factory()->create()->id,
            'route_id' => Route::factory()->create()->id,
            'distance' => 45.5,
            'distance_estimated' => true,
            'charges' => [
                ['customer_id' => Customer::factory()->create()->id, 'amount' => 65000, 'description' => 'cartón'],
            ],
            'actual_end' => now()->toDateString(),
        ];
    }

    public function test_accepts_a_valid_payload(): void
    {
        $validator = Validator::make($this->validPayload(), StoreTripRequest::buildRules());

        $this->assertFalse($validator->fails());
    }

    public function test_requires_distance(): void
    {
        $data = $this->validPayload();
        unset($data['distance']);

        $validator = Validator::make($data, StoreTripRequest::buildRules());

        $this->assertTrue($validator->fails());
        $this->assertArrayHasKey('distance', $validator->errors()->toArray());
    }

    public function test_requires_at_least_one_charge(): void
    {
        $data = $this->validPayload();
        $data['charges'] = [];

        $validator = Validator::make($data, StoreTripRequest::buildRules());

        $this->assertArrayHasKey('charges', $validator->errors()->toArray());
    }

    public function test_every_charge_requires_a_customer_and_a_positive_amount(): void
    {
        $data = $this->validPayload();
        $data['charges'][] = ['customer_id' => null, 'amount' => 0, 'description' => null];

        $errors = Validator::make($data, StoreTripRequest::buildRules())->errors()->toArray();

        $this->assertArrayHasKey('charges.1.customer_id', $errors);
        $this->assertArrayHasKey('charges.1.amount', $errors);
        $this->assertArrayNotHasKey('charges.0.customer_id', $errors);
    }

    public function test_only_the_listed_old_charges_may_lack_a_customer(): void
    {
        $data = $this->validPayload();
        $data['charges'] = [
            ['customer_id' => null, 'amount' => 1000, 'description' => null],
            ['customer_id' => null, 'amount' => 1000, 'description' => null],
        ];

        $errors = Validator::make($data, StoreTripRequest::buildRules([0]))->errors()->toArray();

        $this->assertSame(['charges.1.customer_id'], array_keys($errors));
    }

    public function test_rejects_a_deleted_customer(): void
    {
        $data = $this->validPayload();
        Customer::query()->findOrFail($data['charges'][0]['customer_id'])->delete();

        $validator = Validator::make($data, StoreTripRequest::buildRules());

        $this->assertArrayHasKey('charges.0.customer_id', $validator->errors()->toArray());
    }

    public function test_rejects_a_zero_distance(): void
    {
        $data = $this->validPayload();
        $data['distance'] = 0;

        $validator = Validator::make($data, StoreTripRequest::buildRules());

        $this->assertTrue($validator->fails());
    }

    public function test_requires_a_completion_date(): void
    {
        $data = $this->validPayload();
        unset($data['actual_end']);

        $validator = Validator::make($data, StoreTripRequest::buildRules());

        $this->assertTrue($validator->fails());
        $this->assertArrayHasKey('actual_end', $validator->errors()->toArray());
    }

    public function test_rejects_a_completion_date_in_the_future(): void
    {
        $data = $this->validPayload();
        $data['actual_end'] = now()->addDay()->toDateString();

        $validator = Validator::make($data, StoreTripRequest::buildRules());

        $this->assertTrue($validator->fails());
        $this->assertArrayHasKey('actual_end', $validator->errors()->toArray());
    }
}
