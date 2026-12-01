<?php

namespace Tests\Feature;

use App\Models\AuditEvent;
use App\Models\Company;
use App\Models\Driver;
use App\Models\Trip;
use App\Models\Truck;
use App\Models\User;
use App\Support\DriverSettlement;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class TripCancellationTest extends TestCase
{
    use LazilyRefreshDatabase;

    private User $user;

    private Driver $driver;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::factory()->create(['company_id' => Company::factory()->create()->id, 'role' => 'operator']);
        $this->actingAs($this->user);
        $this->driver = Driver::factory()->create();
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    private function trip(array $extra = []): Trip
    {
        return Trip::create([...[
            'truck_id' => Truck::factory()->create()->id,
            'driver_id' => $this->driver->id,
            'date' => '2026-11-10',
            'origin' => 'Montevideo',
            'destination' => 'Rivera',
            'cargo' => 'Granos',
            'tons' => 10,
            'planned_km' => 300,
            'status' => 'completado',
            'created_by' => $this->user->id,
        ], ...$extra]);
    }

    public function test_completed_trip_can_be_cancelled_with_reason_and_audit(): void
    {
        $trip = $this->trip();

        $this->post('/viajes/'.$trip->id.'/estado', ['status' => 'anulado'])->assertSessionHasErrors('cancellation_reason');
        $this->post('/viajes/'.$trip->id.'/estado', ['status' => 'anulado', 'cancellation_reason' => 'Cargado por error'])->assertSessionHasNoErrors();

        $this->assertSame('anulado', $trip->fresh()->status);
        $this->assertSame('Cargado por error', $trip->fresh()->cancellation_reason);
        $this->assertSame(1, AuditEvent::where('subject_type', 'trips')->where('subject_id', $trip->id)->count());
    }

    public function test_already_cancelled_trip_cannot_be_cancelled_again(): void
    {
        $trip = $this->trip(['status' => 'anulado', 'cancellation_reason' => 'Primera vez']);

        $this->post('/viajes/'.$trip->id.'/estado', ['status' => 'anulado', 'cancellation_reason' => 'Otra vez'])->assertSessionHasErrors('operation');
        $this->assertSame('Primera vez', $trip->fresh()->cancellation_reason);
    }

    public function test_cancelled_trips_are_hidden_by_default_and_shown_on_request(): void
    {
        $this->trip();
        $this->trip(['status' => 'anulado']);

        $this->get('/viajes')->assertInertia(fn (Assert $page) => $page->has('trips.data', 1)->where('trips.data.0.status', 'completado'));
        $this->get('/viajes?show_cancelled=1')->assertInertia(fn (Assert $page) => $page->has('trips.data', 2)->where('filters.show_cancelled', '1'));
        $this->get('/viajes?status=anulado')->assertInertia(fn (Assert $page) => $page->has('trips.data', 1)->where('trips.data.0.status', 'anulado'));
        $this->get('/viajes?show_cancelled=2')->assertSessionHasErrors('show_cancelled');
    }

    public function test_driver_and_truck_detail_hide_cancelled_trips_by_default(): void
    {
        $cancelled = $this->trip(['status' => 'anulado']);

        $this->get('/choferes/'.$this->driver->id)->assertInertia(fn (Assert $page) => $page->has('trips.data', 0));
        $this->get('/choferes/'.$this->driver->id.'?show_cancelled=1')->assertInertia(fn (Assert $page) => $page->has('trips.data', 1));
        $this->get('/camiones/'.$cancelled->truck_id)->assertInertia(fn (Assert $page) => $page->has('trips.data', 0));
        $this->get('/camiones/'.$cancelled->truck_id.'?show_cancelled=1')->assertInertia(fn (Assert $page) => $page->has('trips.data', 1));
    }

    public function test_cancelling_a_completed_trip_removes_it_from_settlement(): void
    {
        $trip = $this->trip(['value_amount' => '100.00', 'viaticos_qty' => 1]);
        $settle = fn () => app(DriverSettlement::class)->for($this->driver, CarbonImmutable::parse('2026-11-01'));
        $this->assertSame(1, $settle()['totals']['trips']);

        $this->post('/viajes/'.$trip->id.'/estado', ['status' => 'anulado', 'cancellation_reason' => 'Error'])->assertSessionHasNoErrors();

        $result = $settle();
        $this->assertSame([], $result['rows']);
        $this->assertSame(['trips' => 0, 'value' => 0, 'collected' => 0, 'commission' => 0, 'viaticos_qty' => 0, 'viaticos' => 0, 'payable' => 0], $result['totals']);
    }

    public function test_driver_pdf_hides_cancelled_trips_unless_requested(): void
    {
        $this->trip();
        $this->trip(['status' => 'anulado']);
        $counts = [];
        $pdf = \Mockery::mock(\Barryvdh\DomPDF\PDF::class);
        $pdf->shouldReceive('setPaper')->andReturnSelf();
        $pdf->shouldReceive('download')->andReturn(response('pdf'));
        Pdf::shouldReceive('loadView')->twice()->andReturnUsing(function ($view, $data) use (&$counts, $pdf) {
            $counts[] = $data['trips']->count();

            return $pdf;
        });

        $this->get('/choferes/'.$this->driver->id.'/pdf')->assertOk();
        $this->get('/choferes/'.$this->driver->id.'/pdf?show_cancelled=1')->assertOk();

        $this->assertSame([1, 2], $counts);
    }

    public function test_show_cancelled_with_explicit_status_still_filters_by_that_status(): void
    {
        $this->trip();
        $this->trip(['status' => 'anulado']);

        $this->get('/viajes?show_cancelled=1&status=completado')->assertInertia(fn (Assert $page) => $page->has('trips.data', 1)->where('trips.data.0.status', 'completado'));
    }
}
