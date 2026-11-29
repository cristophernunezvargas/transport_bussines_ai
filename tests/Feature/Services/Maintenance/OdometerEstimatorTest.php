<?php

namespace Tests\Feature\Services\Maintenance;

use App\Enums\MaintenanceIntervalType;
use App\Enums\TripStatus;
use App\Livewire\Trucks\Index as TrucksIndex;
use App\Models\Maintenance;
use App\Models\MaintenanceSchedule;
use App\Models\Trip;
use App\Models\Truck;
use App\Models\User;
use App\Services\Maintenance\OdometerEstimator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

class OdometerEstimatorTest extends TestCase
{
    use RefreshDatabase;

    private function truck(float $startingOdometer = 500000, string $createdAt = '2026-09-01'): Truck
    {
        return Truck::factory()->create(['current_odometer' => $startingOdometer, 'created_at' => $createdAt]);
    }

    private function trip(Truck $truck, string $date, float $km, TripStatus $status = TripStatus::Completed): Trip
    {
        return Trip::factory()->create(['truck_id' => $truck->id, 'actual_end' => $date, 'distance' => $km, 'status' => $status]);
    }

    private function estimate(Truck $truck): float
    {
        return app(OdometerEstimator::class)->forTruck($truck->fresh());
    }

    public function test_without_a_service_it_adds_the_trips_made_since_the_truck_was_registered(): void
    {
        $truck = $this->truck();
        $this->trip($truck, '2026-08-15', 999); // before the starting reading
        $this->trip($truck, '2026-09-05', 120);
        $this->trip($truck, '2026-09-06', 80);
        $this->trip($truck, '2026-09-07', 70, TripStatus::Planned);

        $this->assertSame(500200.0, $this->estimate($truck));
    }

    public function test_a_service_reading_becomes_the_new_starting_point(): void
    {
        $truck = $this->truck();
        $this->trip($truck, '2026-09-05', 120);
        Maintenance::factory()->for($truck)->create(['odometer' => 503000, 'entry_date' => '2026-09-10', 'completion_date' => '2026-09-10']);
        $this->trip($truck, '2026-09-10', 90); // same day as the reading: may already be in it
        $this->trip($truck, '2026-09-11', 100);

        $this->assertSame(503100.0, $this->estimate($truck));
    }

    public function test_deleting_a_trip_corrects_the_estimate(): void
    {
        $truck = $this->truck();
        $trip = $this->trip($truck, '2026-09-05', 120);

        $trip->delete();

        $this->assertSame(500000.0, $this->estimate($truck));
    }

    public function test_trips_alone_make_an_oil_change_become_upcoming_and_then_overdue(): void
    {
        $truck = $this->truck();
        $schedule = MaintenanceSchedule::factory()->create([
            'truck_id' => $truck->id,
            'interval_type' => MaintenanceIntervalType::Km,
            'interval_value' => 5000,
            'last_done_odometer' => 500000,
            'lead_km' => 500,
            'active' => true,
        ]);

        $this->trip($truck, '2026-09-05', 4000);
        $this->assertSame('AL_DIA', $schedule->fresh()->status());

        $this->trip($truck, '2026-09-06', 600);
        $this->assertSame('PROXIMO', $schedule->fresh()->status());
        $this->assertSame(['overdue' => 0, 'upcoming' => 1], MaintenanceSchedule::alertCounts());

        $this->trip($truck, '2026-09-07', 400);
        $this->assertSame('VENCIDO', $schedule->fresh()->status());
        $this->assertSame(['overdue' => 1, 'upcoming' => 0], MaintenanceSchedule::alertCounts());
    }

    public function test_estimating_many_trucks_takes_the_same_two_queries(): void
    {
        $trucks = Truck::factory()->count(6)->create(['created_at' => '2026-09-01']);
        $trucks->each(fn (Truck $truck) => $this->trip($truck, '2026-09-05', 100));
        $trucks = Truck::query()->get();

        DB::enableQueryLog();
        app(OdometerEstimator::class)->forTrucks($trucks);

        $this->assertCount(2, DB::getQueryLog());
    }

    public function test_the_trucks_screen_shows_the_estimate(): void
    {
        $truck = $this->truck();
        $this->trip($truck, '2026-09-05', 1234);
        $this->actingAs(User::factory()->viewer()->create());

        Livewire::test(TrucksIndex::class)->assertSee('501,234 km');
    }
}
