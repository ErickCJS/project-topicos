<?php

namespace Tests\Feature\Citizen;

use App\Models\Citizen;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class CitizenProgrammingApiTest extends TestCase
{
    private const BASE = '/api/v1/ciudadano/programaciones';

    private Citizen $citizen;

    protected function setUp(): void
    {
        parent::setUp();

        if (
            !app()->environment('testing')
            || DB::connection()->getDriverName() !== 'sqlite'
            || DB::connection()->getDatabaseName() !== ':memory:'
        ) {
            throw new \RuntimeException(
                'Tests require an isolated SQLite memory database.'
            );
        }

        $this->travelTo(
            \Illuminate\Support\Carbon::parse(
                '2026-11-30 12:00:00',
                'America/Lima'
            )
        );

        Schema::create('districts', function (Blueprint $table) {
            $table->id();
            $table->string('name');
        });

        $migrations = [
            '2026_10_23_213000_create_zones_table.php',
            '2026_11_20_000000_create_citizens_table.php',
        ];

        foreach ($migrations as $file) {
            $migration = require database_path('migrations/'.$file);
            $migration->up();
        }

        Schema::create('personal_access_tokens', function (Blueprint $table) {
            $table->id();
            $table->morphs('tokenable');
            $table->string('name');
            $table->string('token', 64)->unique();
            $table->text('abilities')->nullable();
            $table->timestamp('last_used_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamps();
        });

        Schema::create('shifts', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->time('start_time');
            $table->time('end_time');
        });

        Schema::create('vehicles', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('plate');
        });

        Schema::create('programmings', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('parent_programming_id')->nullable();
            $table->unsignedBigInteger('zone_id');
            $table->unsignedBigInteger('shift_id');
            $table->unsignedBigInteger('vehicle_id');
            $table->date('date');
            $table->string('status', 20);
            $table->json('snapshot');
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        DB::table('districts')->insert([
            'id' => 1,
            'name' => 'Distrito de prueba',
        ]);

        DB::table('zones')->insert([
            ['id' => 1, 'name' => 'Sector 01', 'district_id' => 1],
            ['id' => 2, 'name' => 'Sector 02', 'district_id' => 1],
        ]);

        DB::table('shifts')->insert([
            'id' => 1,
            'name' => 'Turno actual',
            'start_time' => '07:00:00',
            'end_time' => '13:00:00',
        ]);

        DB::table('vehicles')->insert([
            'id' => 1,
            'name' => 'Vehiculo actual',
            'plate' => 'ABC-999',
        ]);

        $this->citizen = Citizen::create([
            'dni' => '00000001',
            'first_name' => 'Ciudadano',
            'last_name' => 'Prueba',
            'email' => 'citizen@example.com',
            'password' => 'Password123',
        ]);

        $this->citizen->forceFill(['zone_id' => 1])->save();
    }

    private function authenticate(
        array $abilities = ['citizen']
    ): void {
        $token = $this->citizen->createToken(
            'flutter-citizen',
            $abilities,
            now()->addDays(30)
        )->plainTextToken;

        $this->withToken($token);
    }

    private function programming(
        array $attributes = []
    ): int {
        return DB::table('programmings')->insertGetId(
            array_merge([
                'zone_id' => 1,
                'shift_id' => 1,
                'vehicle_id' => 1,
                'date' => '2026-11-30',
                'status' => 'Programado',
                'snapshot' => json_encode([
                    'zone' => 'Sector 01',
                    'shift' => 'Manana original',
                    'hours' => '06:00 - 12:00',
                    'vehicle' => 'Camion original',
                    'plate' => 'ABC-123',
                    'driver' => 'Conductor de prueba',
                    'helpers' => ['Ayudante de prueba'],
                ]),
            ], $attributes)
        );
    }

    public function test_endpoints_require_authentication(): void
    {
        $this->getJson(self::BASE)
            ->assertUnauthorized();

        $this->getJson(self::BASE.'/hoy')
            ->assertUnauthorized();
    }

    public function test_requires_citizen_token_ability(): void
    {
        $this->authenticate(['other']);

        $this->getJson(self::BASE)
            ->assertForbidden();
    }

    public function test_citizen_without_zone_cannot_consult(): void
    {
        $this->citizen->forceFill(['zone_id' => null])->save();

        $this->authenticate();

        $this->getJson(self::BASE)
            ->assertConflict()
            ->assertJsonPath('code', 'zone_required');
    }

    public function test_only_returns_current_zone_programmings(): void
    {
        $this->authenticate();

        $id = $this->programming();

        $this->programming(['zone_id' => 2]);

        $this->getJson(self::BASE.'?month=2026-11')
            ->assertOk()
            ->assertJsonPath('zone.id', 1)
            ->assertJsonPath('total', 1)
            ->assertJsonPath('data.0.id', $id);
    }

    public function test_cannot_override_zone_using_query_parameter(): void
    {
        $this->authenticate();

        $this->getJson(self::BASE.'?zone_id=2')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('zone_id');
    }

    public function test_month_filter_excludes_other_months(): void
    {
        $this->authenticate();

        $id = $this->programming([
            'date' => '2026-12-05',
        ]);

        $this->programming([
            'date' => '2026-11-20',
        ]);

        $this->getJson(self::BASE.'?month=2026-12')
            ->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('data.0.id', $id)
            ->assertJsonPath('filters.from', '2026-12-01')
            ->assertJsonPath('filters.to', '2026-12-31');
    }

    public function test_date_range_is_inclusive(): void
    {
        $this->authenticate();

        $this->programming(['date' => '2026-12-01']);
        $this->programming(['date' => '2026-12-03']);
        $this->programming(['date' => '2026-12-04']);

        $this->getJson(
            self::BASE.'?from=2026-12-01&to=2026-12-03'
        )->assertOk()
            ->assertJsonPath('total', 2);
    }

    public function test_cancelled_and_deleted_programmings_are_hidden(): void
    {
        $this->authenticate();

        $this->programming(['status' => 'Anulado']);

        $this->programming(['deleted_at' => now()]);

        $id = $this->programming();

        $this->getJson(self::BASE)
            ->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('data.0.id', $id);
    }

    public function test_replaced_programming_is_excluded(): void
    {
        $this->authenticate();

        $parent = $this->programming([
            'status' => 'Reprogramado',
        ]);

        $child = $this->programming([
            'parent_programming_id' => $parent,
            'date' => '2026-12-02',
            'status' => 'Reprogramado',
        ]);

        $this->getJson(
            self::BASE.'?from=2026-11-01&to=2026-12-31'
        )->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('data.0.id', $child);
    }

    public function test_status_filter_uses_effective_route_status(): void
    {
        $this->authenticate();

        $started = $this->programming([
            'started_at' => '2026-11-30 08:00:00',
        ]);

        $finished = $this->programming([
            'status' => 'Iniciado',
            'started_at' => '2026-11-30 07:00:00',
            'finished_at' => '2026-11-30 10:00:00',
        ]);

        $this->programming();

        $this->getJson(self::BASE.'?status=Iniciado')
            ->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('data.0.id', $started)
            ->assertJsonPath('data.0.status', 'Iniciado');

        $this->getJson(self::BASE.'?status=Finalizado')
            ->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('data.0.id', $finished)
            ->assertJsonPath('data.0.route_finished', true);
    }

    public function test_snapshot_information_has_priority(): void
    {
        $this->authenticate();

        $this->programming();

        $this->getJson(self::BASE)
            ->assertOk()
            ->assertJsonPath('data.0.hours', '06:00 - 12:00')
            ->assertJsonPath('data.0.plate', 'ABC-123')
            ->assertJsonPath('data.0.vehicle', 'Camion original')
            ->assertJsonMissingPath('data.0.snapshot')
            ->assertJsonMissingPath('data.0.driver')
            ->assertJsonMissingPath('data.0.helpers');
    }

    public function test_missing_snapshot_fields_use_related_information(): void
    {
        $this->authenticate();

        $this->programming(['snapshot' => '{}']);

        $this->getJson(self::BASE)
            ->assertOk()
            ->assertJsonPath('data.0.zone', 'Sector 01')
            ->assertJsonPath('data.0.shift', 'Turno actual')
            ->assertJsonPath('data.0.hours', '07:00 - 13:00')
            ->assertJsonPath('data.0.plate', 'ABC-999');
    }

    public function test_today_uses_lima_calendar_date(): void
    {
        $this->authenticate();

        $id = $this->programming();

        $this->programming(['date' => '2026-11-29']);
        $this->programming(['date' => '2026-12-01']);

        $this->getJson(self::BASE.'/hoy')
            ->assertOk()
            ->assertJsonPath('today', '2026-11-30')
            ->assertJsonPath('timezone', 'America/Lima')
            ->assertJsonPath('total', 1)
            ->assertJsonPath('data.0.id', $id);
    }

    public function test_empty_programming_list_is_successful(): void
    {
        $this->authenticate();

        $this->getJson(self::BASE.'/hoy')
            ->assertOk()
            ->assertJsonPath('has_programming', false)
            ->assertJsonPath('total', 0)
            ->assertJsonCount(0, 'data');
    }

    public function test_pagination_is_supported(): void
    {
        $this->authenticate();

        $this->programming();
        $second = $this->programming();
        $this->programming();

        $this->getJson(self::BASE.'?page=2&per_page=1')
            ->assertOk()
            ->assertJsonPath('total', 3)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $second)
            ->assertJsonPath('pagination.current_page', 2)
            ->assertJsonPath('pagination.last_page', 3)
            ->assertJsonPath('pagination.has_more_pages', true);
    }

    public function test_invalid_filters_are_rejected(): void
    {
        $this->authenticate();

        $this->getJson(self::BASE.'?month=2026-15')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('month');

        $this->getJson(self::BASE.'?from=2026-12-01')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('to');

        $this->getJson(
            self::BASE.'?from=2026-12-10&to=2026-12-01'
        )->assertUnprocessable()
            ->assertJsonValidationErrors('to');

        $this->getJson(
            self::BASE.'?from=2026-01-01&to=2026-12-31'
        )->assertUnprocessable()
            ->assertJsonValidationErrors('to');

        $this->getJson(self::BASE.'?status=Anulado&per_page=101')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['status', 'per_page']);
    }

    public function test_detail_requires_authentication(): void
    {
        $id = $this->programming();

        $this->getJson(self::BASE.'/'.$id)
            ->assertUnauthorized();
    }

    public function test_detail_requires_citizen_ability(): void
    {
        $this->authenticate(['other']);

        $id = $this->programming();

        $this->getJson(self::BASE.'/'.$id)
            ->assertForbidden();
    }

    public function test_detail_returns_complete_snapshot_information(): void
    {
        $this->authenticate();

        $id = $this->programming();

        $this->getJson(self::BASE.'/'.$id)
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('timezone', 'America/Lima')
            ->assertJsonPath('data.id', $id)
            ->assertJsonPath('data.zone_id', 1)
            ->assertJsonPath('data.date', '2026-11-30')
            ->assertJsonPath('data.driver', 'Conductor de prueba')
            ->assertJsonPath('data.helpers.0', 'Ayudante de prueba')
            ->assertJsonPath('data.vehicle', 'Camion original')
            ->assertJsonPath('data.plate', 'ABC-123')
            ->assertJsonPath('data.shift', 'Manana original')
            ->assertJsonPath('data.hours', '06:00 - 12:00')
            ->assertJsonMissingPath('data.snapshot')
            ->assertJsonMissingPath('data.notes')
            ->assertJsonMissingPath('data.dni');
    }

    public function test_detail_cannot_access_another_zone(): void
    {
        $this->authenticate();

        $id = $this->programming(['zone_id' => 2]);

        $this->getJson(self::BASE.'/'.$id)
            ->assertNotFound()
            ->assertJsonPath('code', 'programming_not_found')
            ->assertJsonMissingPath('data');
    }

    public function test_detail_returns_not_found_for_unknown_id(): void
    {
        $this->authenticate();

        $this->getJson(self::BASE.'/999999')
            ->assertNotFound()
            ->assertJsonPath('code', 'programming_not_found');
    }

    public function test_detail_requires_assigned_zone(): void
    {
        $this->citizen->forceFill([
            'zone_id' => null,
        ])->save();

        $this->authenticate();

        $id = $this->programming();

        $this->getJson(self::BASE.'/'.$id)
            ->assertConflict()
            ->assertJsonPath('code', 'zone_required');
    }

    public function test_detail_hides_cancelled_and_deleted_programmings(): void
    {
        $this->authenticate();

        $cancelled = $this->programming([
            'status' => 'Anulado',
        ]);

        $deleted = $this->programming([
            'deleted_at' => now(),
        ]);

        $this->getJson(self::BASE.'/'.$cancelled)
            ->assertNotFound();

        $this->getJson(self::BASE.'/'.$deleted)
            ->assertNotFound();
    }

    public function test_detail_hides_replaced_programming(): void
    {
        $this->authenticate();

        $parent = $this->programming([
            'status' => 'Reprogramado',
        ]);

        $child = $this->programming([
            'parent_programming_id' => $parent,
            'date' => '2026-12-05',
            'status' => 'Reprogramado',
        ]);

        $this->getJson(self::BASE.'/'.$parent)
            ->assertNotFound();

        $this->getJson(self::BASE.'/'.$child)
            ->assertOk()
            ->assertJsonPath('data.id', $child);
    }

    public function test_detail_returns_zone_perimeter(): void
    {
        $this->authenticate();

        $perimeter = [
            'type' => 'Polygon',
            'coordinates' => [[
                [-79.85, -6.75],
                [-79.835, -6.75],
                [-79.835, -6.745],
                [-79.85, -6.745],
                [-79.85, -6.75],
            ]],
        ];

        DB::table('zones')
            ->where('id', 1)
            ->update([
                'perimeter' => json_encode($perimeter),
            ]);

        $id = $this->programming();

        $this->getJson(self::BASE.'/'.$id)
            ->assertOk()
            ->assertJsonPath('data.perimeter.type', 'Polygon')
            ->assertJsonPath(
                'data.perimeter.coordinates.0.0.0',
                -79.85
            )
            ->assertJsonPath(
                'data.perimeter.coordinates.0.0.1',
                -6.75
            );
    }

    public function test_detail_returns_effective_route_status(): void
    {
        $this->authenticate();

        $id = $this->programming([
            'status' => 'Programado',
            'started_at' => '2026-11-30 07:00:00',
            'finished_at' => '2026-11-30 10:00:00',
        ]);

        $this->getJson(self::BASE.'/'.$id)
            ->assertOk()
            ->assertJsonPath('data.status', 'Finalizado')
            ->assertJsonPath('data.route_started', true)
            ->assertJsonPath('data.route_finished', true)
            ->assertJsonPath(
                'data.started_at',
                '2026-11-30T07:00:00-05:00'
            )
            ->assertJsonPath(
                'data.finished_at',
                '2026-11-30T10:00:00-05:00'
            );
    }

    public function test_detail_can_use_related_employee_names(): void
    {
        Schema::create('employees', function (Blueprint $table) {
            $table->id();
            $table->string('first_name');
            $table->string('last_name');
        });

        Schema::create('programming_employees', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('programming_id');
            $table->unsignedBigInteger('employee_id');
        });

        Schema::table('programmings', function (Blueprint $table) {
            $table->unsignedBigInteger('driver_id')->nullable();
        });

        DB::table('employees')->insert([
            [
                'id' => 1,
                'first_name' => 'Juan',
                'last_name' => 'Prueba',
            ],
            [
                'id' => 2,
                'first_name' => 'Pedro',
                'last_name' => 'Prueba',
            ],
        ]);

        $id = $this->programming([
            'driver_id' => 1,
            'snapshot' => '{}',
        ]);

        DB::table('programming_employees')->insert([
            [
                'programming_id' => $id,
                'employee_id' => 1,
            ],
            [
                'programming_id' => $id,
                'employee_id' => 2,
            ],
        ]);

        $this->authenticate();

        $this->getJson(self::BASE.'/'.$id)
            ->assertOk()
            ->assertJsonPath('data.driver', 'Juan Prueba')
            ->assertJsonCount(1, 'data.helpers')
            ->assertJsonPath('data.helpers.0', 'Pedro Prueba');
    }

    private function prepareTrackingSchema(): void
    {
        Schema::table('programmings', function (Blueprint $table) {
            $table->unsignedBigInteger('driver_id')->nullable();
        });

        Schema::create('programming_locations', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('programming_id');
            $table->unsignedBigInteger('employee_id');
            $table->decimal('latitude', 10, 7);
            $table->decimal('longitude', 10, 7);
            $table->decimal('accuracy', 8, 2)->nullable();
            $table->timestamp('recorded_at');
            $table->timestamps();
            $table->index(['programming_id', 'id']);
        });
    }

    private function trackingProgramming(
        array $attributes = []
    ): int {
        return $this->programming(array_merge([
            'driver_id' => 78,
            'status' => 'Iniciado',
            'started_at' => '2026-11-30 11:00:00',
        ], $attributes));
    }

    private function trackingPoint(
        int $programmingId,
        array $attributes = []
    ): int {
        return DB::table('programming_locations')->insertGetId(
            array_merge([
                'programming_id' => $programmingId,
                'employee_id' => 78,
                'latitude' => -6.745,
                'longitude' => -79.842,
                'accuracy' => 8.50,
                'recorded_at' => '2026-11-30 16:59:45',
            ], $attributes)
        );
    }

    private function trackingUrl(int $id): string
    {
        return self::BASE.'/'.$id.'/seguimiento';
    }

    public function test_tracking_requires_authentication(): void
    {
        $this->prepareTrackingSchema();

        $id = $this->trackingProgramming();

        $this->getJson($this->trackingUrl($id))
            ->assertUnauthorized();
    }

    public function test_tracking_requires_citizen_ability(): void
    {
        $this->prepareTrackingSchema();

        $this->authenticate(['other']);

        $id = $this->trackingProgramming();

        $this->getJson($this->trackingUrl($id))
            ->assertForbidden();
    }

    public function test_tracking_requires_assigned_zone(): void
    {
        $this->prepareTrackingSchema();

        $this->citizen->forceFill([
            'zone_id' => null,
        ])->save();

        $this->authenticate();

        $id = $this->trackingProgramming();

        $this->getJson($this->trackingUrl($id))
            ->assertConflict()
            ->assertJsonPath('code', 'zone_required');
    }

    public function test_tracking_does_not_expose_other_zones(): void
    {
        $this->prepareTrackingSchema();

        $this->authenticate();

        $id = $this->trackingProgramming([
            'zone_id' => 2,
        ]);

        $this->trackingPoint($id);

        $this->getJson($this->trackingUrl($id))
            ->assertNotFound()
            ->assertJsonPath('code', 'programming_not_found')
            ->assertJsonMissingPath('data');
    }

    public function test_tracking_hides_invalid_programmings(): void
    {
        $this->prepareTrackingSchema();

        $this->authenticate();

        $cancelled = $this->trackingProgramming([
            'status' => 'Anulado',
        ]);

        $deleted = $this->trackingProgramming([
            'deleted_at' => now(),
        ]);

        $parent = $this->trackingProgramming([
            'status' => 'Reprogramado',
            'started_at' => null,
        ]);

        $this->trackingProgramming([
            'parent_programming_id' => $parent,
            'date' => '2026-12-01',
        ]);

        foreach ([$cancelled, $deleted, $parent, 999999] as $id) {
            $this->getJson($this->trackingUrl($id))
                ->assertNotFound()
                ->assertJsonMissingPath('data');
        }
    }

    public function test_pending_tracking_hides_location_data(): void
    {
        $this->prepareTrackingSchema();

        $this->authenticate();

        $id = $this->trackingProgramming([
            'status' => 'Programado',
            'started_at' => null,
        ]);

        $this->trackingPoint($id);

        $this->getJson($this->trackingUrl($id))
            ->assertOk()
            ->assertJsonPath('data.tracking_state', 'pending')
            ->assertJsonPath('data.is_active', false)
            ->assertJsonPath('data.has_location', false)
            ->assertJsonPath('data.latest_location', null)
            ->assertJsonCount(0, 'data.route');
    }

    public function test_active_tracking_waits_for_first_location(): void
    {
        $this->prepareTrackingSchema();

        $this->authenticate();

        $id = $this->trackingProgramming();

        $this->getJson($this->trackingUrl($id))
            ->assertOk()
            ->assertJsonPath(
                'data.tracking_state',
                'waiting_location'
            )
            ->assertJsonPath('data.is_active', true)
            ->assertJsonPath('data.has_location', false)
            ->assertJsonPath('data.is_stale', false)
            ->assertJsonPath('data.location_age_seconds', null)
            ->assertJsonPath('data.latest_location', null)
            ->assertJsonCount(0, 'data.route');
    }

    public function test_tracking_returns_recent_location_and_route(): void
    {
        $this->prepareTrackingSchema();

        $this->authenticate();

        $id = $this->trackingProgramming();

        $first = $this->trackingPoint($id, [
            'recorded_at' => '2026-11-30 16:59:00',
        ]);

        $last = $this->trackingPoint($id, [
            'latitude' => -6.744,
            'longitude' => -79.841,
        ]);

        $this->getJson($this->trackingUrl($id))
            ->assertOk()
            ->assertJsonPath('timezone', 'America/Lima')
            ->assertJsonPath('data.programming_id', $id)
            ->assertJsonPath('data.zone_id', 1)
            ->assertJsonPath('data.tracking_state', 'live')
            ->assertJsonPath('data.is_active', true)
            ->assertJsonPath('data.has_location', true)
            ->assertJsonPath('data.is_stale', false)
            ->assertJsonPath('data.location_age_seconds', 15)
            ->assertJsonPath('data.poll_interval_seconds', 15)
            ->assertJsonPath('data.stale_after_seconds', 120)
            ->assertJsonPath('data.latest_location.id', $last)
            ->assertJsonPath('data.latest_location.latitude', -6.744)
            ->assertJsonPath('data.latest_location.longitude', -79.841)
            ->assertJsonPath(
                'data.latest_location.recorded_at',
                '2026-11-30T11:59:45-05:00'
            )
            ->assertJsonPath('data.route.0.id', $first)
            ->assertJsonPath('data.route.1.id', $last)
            ->assertJsonPath('data.point_count', 2)
            ->assertJsonPath('data.route_truncated', false)
            ->assertJsonMissingPath('data.latest_location.employee_id')
            ->assertJsonMissingPath('data.driver_id')
            ->assertHeader('Cache-Control', 'no-store, private');
    }

    public function test_tracking_detects_stale_location(): void
    {
        $this->prepareTrackingSchema();

        $this->authenticate();

        $id = $this->trackingProgramming();

        $this->trackingPoint($id, [
            'recorded_at' => '2026-11-30 16:57:59',
        ]);

        $this->getJson($this->trackingUrl($id))
            ->assertOk()
            ->assertJsonPath('data.tracking_state', 'stale')
            ->assertJsonPath('data.is_active', true)
            ->assertJsonPath('data.has_location', true)
            ->assertJsonPath('data.is_stale', true)
            ->assertJsonPath('data.location_age_seconds', 121);
    }

    public function test_location_at_120_seconds_is_not_stale(): void
    {
        $this->prepareTrackingSchema();

        $this->authenticate();

        $id = $this->trackingProgramming();

        $this->trackingPoint($id, [
            'recorded_at' => '2026-11-30 16:58:00',
        ]);

        $this->getJson($this->trackingUrl($id))
            ->assertOk()
            ->assertJsonPath('data.location_age_seconds', 120)
            ->assertJsonPath('data.is_stale', false)
            ->assertJsonPath('data.tracking_state', 'live');
    }

    public function test_tracking_excludes_other_drivers_and_services(): void
    {
        $this->prepareTrackingSchema();

        $this->authenticate();

        $id = $this->trackingProgramming();

        $other = $this->trackingProgramming();

        $valid = $this->trackingPoint($id);

        $this->trackingPoint($id, [
            'employee_id' => 99,
        ]);

        $this->trackingPoint($other);

        $this->getJson($this->trackingUrl($id))
            ->assertOk()
            ->assertJsonPath('data.latest_location.id', $valid)
            ->assertJsonCount(1, 'data.route');
    }

    public function test_tracking_excludes_invalid_location_times(): void
    {
        $this->prepareTrackingSchema();

        $this->authenticate();

        $id = $this->trackingProgramming();

        $valid = $this->trackingPoint($id);

        $this->trackingPoint($id, [
            'recorded_at' => '2026-11-30 15:59:59',
        ]);

        $this->trackingPoint($id, [
            'recorded_at' => '2026-11-30 17:01:00',
        ]);

        $this->getJson($this->trackingUrl($id))
            ->assertOk()
            ->assertJsonPath('data.latest_location.id', $valid)
            ->assertJsonCount(1, 'data.route');
    }

    public function test_finished_tracking_stops_exposing_live_points(): void
    {
        $this->prepareTrackingSchema();

        $this->authenticate();

        $id = $this->trackingProgramming([
            'status' => 'Finalizado',
            'finished_at' => '2026-11-30 12:00:00',
        ]);

        $this->trackingPoint($id);

        $this->getJson($this->trackingUrl($id))
            ->assertOk()
            ->assertJsonPath('data.tracking_state', 'finished')
            ->assertJsonPath('data.is_active', false)
            ->assertJsonPath('data.route_finished', true)
            ->assertJsonPath('data.latest_location', null)
            ->assertJsonCount(0, 'data.route');

        $this->assertDatabaseCount('programming_locations', 1);
    }

    public function test_tracking_limits_route_size(): void
    {
        $this->prepareTrackingSchema();

        $this->authenticate();

        $id = $this->trackingProgramming();

        for ($i = 0; $i < 505; $i++) {
            $this->trackingPoint($id);
        }

        $this->getJson($this->trackingUrl($id))
            ->assertOk()
            ->assertJsonPath('data.route_truncated', true)
            ->assertJsonPath('data.point_count', 500)
            ->assertJsonPath('data.route.0.id', 6)
            ->assertJsonPath('data.latest_location.id', 505)
            ->assertJsonCount(500, 'data.route');
    }

    public function test_tracking_is_rate_limited(): void
    {
        $this->prepareTrackingSchema();

        $this->authenticate();

        $id = $this->trackingProgramming();

        for ($i = 0; $i < 10; $i++) {
            $this->getJson($this->trackingUrl($id))
                ->assertOk();
        }

        $this->getJson($this->trackingUrl($id))
            ->assertStatus(429);
    }

    private function prepareRatingSchema(): void
    {
        $migration = require database_path(
            'migrations/2026_11_20_120000_create_citizen_ratings_table.php'
        );

        $migration->up();
    }

    private function ratingProgramming(
        array $attributes = []
    ): int {
        return $this->programming(array_merge([
            'status' => 'Finalizado',
            'started_at' => '2026-11-30 08:00:00',
            'finished_at' => '2026-11-30 11:00:00',
        ], $attributes));
    }

    private function ratingUrl(int $id): string
    {
        return self::BASE.'/'.$id.'/calificacion';
    }

    public function test_rating_requires_authentication(): void
    {
        $this->prepareRatingSchema();

        $id = $this->ratingProgramming();

        $this->getJson($this->ratingUrl($id))
            ->assertUnauthorized();

        $this->postJson($this->ratingUrl($id), [
            'stars' => 5,
        ])->assertUnauthorized();
    }

    public function test_rating_requires_citizen_ability(): void
    {
        $this->prepareRatingSchema();

        $this->authenticate(['other']);

        $id = $this->ratingProgramming();

        $this->postJson($this->ratingUrl($id), [
            'stars' => 5,
        ])->assertForbidden();
    }

    public function test_rating_requires_assigned_zone(): void
    {
        $this->prepareRatingSchema();

        $this->citizen->forceFill([
            'zone_id' => null,
        ])->save();

        $this->authenticate();

        $id = $this->ratingProgramming();

        $this->postJson($this->ratingUrl($id), [
            'stars' => 5,
        ])->assertConflict()
            ->assertJsonPath('code', 'zone_required');
    }

    public function test_rating_cannot_access_another_zone(): void
    {
        $this->prepareRatingSchema();

        $this->authenticate();

        $id = $this->ratingProgramming([
            'zone_id' => 2,
        ]);

        $this->getJson($this->ratingUrl($id))
            ->assertNotFound();

        $this->postJson($this->ratingUrl($id), [
            'stars' => 5,
        ])->assertNotFound();

        $this->assertDatabaseCount('citizen_ratings', 0);
    }

    public function test_finished_service_is_available_for_rating(): void
    {
        $this->prepareRatingSchema();

        $this->authenticate();

        $id = $this->ratingProgramming();

        $this->getJson($this->ratingUrl($id))
            ->assertOk()
            ->assertJsonPath('data.programming_id', $id)
            ->assertJsonPath('data.zone_id', 1)
            ->assertJsonPath('data.status', 'Finalizado')
            ->assertJsonPath('data.can_rate', true)
            ->assertJsonPath('data.already_rated', false)
            ->assertJsonPath('data.rating', null);
    }

    public function test_citizen_can_rate_finished_service(): void
    {
        $this->prepareRatingSchema();

        $this->authenticate();

        $id = $this->ratingProgramming();

        $this->postJson($this->ratingUrl($id), [
            'stars' => 5,
            'comment' => 'Excelente servicio.',
        ])->assertCreated()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.can_rate', false)
            ->assertJsonPath('data.already_rated', true)
            ->assertJsonPath('data.rating.stars', 5)
            ->assertJsonPath(
                'data.rating.comment',
                'Excelente servicio.'
            );

        $this->assertDatabaseHas('citizen_ratings', [
            'citizen_id' => $this->citizen->id,
            'programming_id' => $id,
            'stars' => 5,
            'comment' => 'Excelente servicio.',
        ]);
    }

    public function test_rating_comment_is_optional(): void
    {
        $this->prepareRatingSchema();

        $this->authenticate();

        $id = $this->ratingProgramming();

        $this->postJson($this->ratingUrl($id), [
            'stars' => 4,
        ])->assertCreated()
            ->assertJsonPath('data.rating.comment', null);

        $this->assertDatabaseHas('citizen_ratings', [
            'programming_id' => $id,
            'stars' => 4,
            'comment' => null,
        ]);
    }

    public function test_rating_accepts_comment_of_500_characters(): void
    {
        $this->prepareRatingSchema();

        $this->authenticate();

        $id = $this->ratingProgramming();

        $comment = str_repeat('a', 500);

        $this->postJson($this->ratingUrl($id), [
            'stars' => 3,
            'comment' => $comment,
        ])->assertCreated()
            ->assertJsonPath('data.rating.comment', $comment);
    }

    public function test_rating_rejects_invalid_stars_and_comment(): void
    {
        $this->prepareRatingSchema();

        $this->authenticate();

        $id = $this->ratingProgramming();

        foreach ([0, 6, -1, 2.5, 'invalid'] as $stars) {
            $this->postJson($this->ratingUrl($id), [
                'stars' => $stars,
            ])->assertUnprocessable()
                ->assertJsonValidationErrors('stars');
        }

        $this->postJson($this->ratingUrl($id), [
            'stars' => 5,
            'comment' => str_repeat('a', 501),
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('comment');

        $this->postJson($this->ratingUrl($id), [
            'comment' => 'Sin estrellas',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('stars');

        $this->assertDatabaseCount('citizen_ratings', 0);
    }

    public function test_unfinished_services_cannot_be_rated(): void
    {
        $this->prepareRatingSchema();

        $this->authenticate();

        foreach (['Programado', 'Reprogramado', 'Iniciado'] as $status) {
            $id = $this->ratingProgramming([
                'status' => $status,
                'started_at' => $status === 'Iniciado'
                    ? '2026-11-30 08:00:00'
                    : null,
                'finished_at' => null,
            ]);

            $this->getJson($this->ratingUrl($id))
                ->assertOk()
                ->assertJsonPath('data.can_rate', false);

            $this->postJson($this->ratingUrl($id), [
                'stars' => 5,
            ])->assertConflict()
                ->assertJsonPath(
                    'code',
                    'programming_not_finished'
                );
        }

        $this->assertDatabaseCount('citizen_ratings', 0);
    }

    public function test_duplicate_rating_cannot_change_original(): void
    {
        $this->prepareRatingSchema();

        $this->authenticate();

        $id = $this->ratingProgramming();

        $this->postJson($this->ratingUrl($id), [
            'stars' => 5,
            'comment' => 'Comentario original',
        ])->assertCreated();

        $this->postJson($this->ratingUrl($id), [
            'stars' => 1,
            'comment' => 'Comentario modificado',
        ])->assertConflict()
            ->assertJsonPath(
                'code',
                'rating_already_exists'
            );

        $this->assertDatabaseCount('citizen_ratings', 1);

        $this->assertDatabaseHas('citizen_ratings', [
            'programming_id' => $id,
            'stars' => 5,
            'comment' => 'Comentario original',
        ]);

        $this->getJson($this->ratingUrl($id))
            ->assertOk()
            ->assertJsonPath('data.already_rated', true)
            ->assertJsonPath('data.can_rate', false)
            ->assertJsonPath('data.rating.stars', 5);
    }

    public function test_rating_is_private_to_each_citizen(): void
    {
        $this->prepareRatingSchema();

        $this->authenticate();

        $otherCitizen = Citizen::create([
            'dni' => '00000002',
            'first_name' => 'Otro',
            'last_name' => 'Ciudadano',
            'email' => 'other@example.com',
            'password' => 'Password123',
        ]);

        $otherCitizen->forceFill([
            'zone_id' => 1,
        ])->save();

        $id = $this->ratingProgramming();

        DB::table('citizen_ratings')->insert([
            'citizen_id' => $otherCitizen->id,
            'programming_id' => $id,
            'stars' => 1,
            'comment' => 'Comentario privado',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->getJson($this->ratingUrl($id))
            ->assertOk()
            ->assertJsonPath('data.rating', null)
            ->assertJsonPath('data.can_rate', true);

        $this->postJson($this->ratingUrl($id), [
            'stars' => 4,
        ])->assertCreated()
            ->assertJsonPath('data.rating.stars', 4);

        $this->assertDatabaseCount('citizen_ratings', 2);
    }

    public function test_rating_does_not_accept_client_ownership(): void
    {
        $this->prepareRatingSchema();

        $this->authenticate();

        $id = $this->ratingProgramming();

        $this->postJson($this->ratingUrl($id), [
            'stars' => 5,
            'citizen_id' => 999,
            'programming_id' => 999,
            'zone_id' => 2,
        ])->assertUnprocessable()
            ->assertJsonValidationErrors([
                'citizen_id',
                'programming_id',
                'zone_id',
            ]);

        $this->assertDatabaseCount('citizen_ratings', 0);
    }

    public function test_hidden_programmings_cannot_be_rated(): void
    {
        $this->prepareRatingSchema();

        $this->authenticate();

        $cancelled = $this->ratingProgramming([
            'status' => 'Anulado',
        ]);

        $deleted = $this->ratingProgramming([
            'deleted_at' => now(),
        ]);

        $parent = $this->ratingProgramming();

        $this->ratingProgramming([
            'parent_programming_id' => $parent,
        ]);

        foreach ([$cancelled, $deleted, $parent, 999999] as $id) {
            $this->postJson($this->ratingUrl($id), [
                'stars' => 5,
            ])->assertNotFound();
        }

        $this->assertDatabaseCount('citizen_ratings', 0);
    }

    public function test_rating_cannot_be_updated_or_deleted(): void
    {
        $this->prepareRatingSchema();

        $this->authenticate();

        $id = $this->ratingProgramming();

        $this->postJson($this->ratingUrl($id), [
            'stars' => 5,
        ])->assertCreated();

        $this->patchJson($this->ratingUrl($id), [
            'stars' => 1,
        ])->assertStatus(405);

        $this->deleteJson($this->ratingUrl($id))
            ->assertStatus(405);

        $this->assertDatabaseHas('citizen_ratings', [
            'programming_id' => $id,
            'stars' => 5,
        ]);

        $this->assertDatabaseCount('citizen_ratings', 1);
    }

    private const HISTORY = '/api/v1/ciudadano/historial';

    private function prepareHistorySchema(): void
    {
        $this->prepareTrackingSchema();
        $this->prepareRatingSchema();
    }

    private function historyProgramming(
        array $attributes = []
    ): int {
        return $this->ratingProgramming(array_merge([
            'driver_id' => 78,
        ], $attributes));
    }

    private function historyPoint(
        int $programmingId,
        array $attributes = []
    ): int {
        return DB::table('programming_locations')
            ->insertGetId(array_merge([
                'programming_id' => $programmingId,
                'employee_id' => 78,
                'latitude' => -6.748,
                'longitude' => -79.842,
                'accuracy' => 8.5,
                'recorded_at' => '2026-11-30 14:00:00',
                'created_at' => '2026-11-30 14:00:00',
                'updated_at' => '2026-11-30 14:00:00',
            ], $attributes));
    }

    private function historyRating(
        int $programmingId,
        int $citizenId,
        int $stars = 5
    ): void {
        DB::table('citizen_ratings')->insert([
            'citizen_id' => $citizenId,
            'programming_id' => $programmingId,
            'stars' => $stars,
            'comment' => 'Comentario de prueba',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function test_history_requires_authentication(): void
    {
        $this->prepareHistorySchema();

        $id = $this->historyProgramming();

        $this->getJson(self::HISTORY)
            ->assertUnauthorized();

        $this->getJson(self::HISTORY.'/'.$id)
            ->assertUnauthorized();
    }

    public function test_history_requires_citizen_ability(): void
    {
        $this->prepareHistorySchema();

        $this->authenticate(['other']);

        $this->getJson(self::HISTORY)
            ->assertForbidden();
    }

    public function test_history_requires_assigned_zone(): void
    {
        $this->prepareHistorySchema();

        $this->citizen->forceFill([
            'zone_id' => null,
        ])->save();

        $this->authenticate();

        $this->getJson(self::HISTORY)
            ->assertConflict()
            ->assertJsonPath('code', 'zone_required');
    }

    public function test_history_only_returns_finished_services_in_zone(): void
    {
        $this->prepareHistorySchema();
        $this->authenticate();

        $finished = $this->historyProgramming();

        $this->historyProgramming([
            'status' => 'Programado',
            'started_at' => null,
            'finished_at' => null,
        ]);

        $this->historyProgramming([
            'status' => 'Iniciado',
            'finished_at' => null,
        ]);

        $this->historyProgramming([
            'zone_id' => 2,
        ]);

        $this->getJson(self::HISTORY)
            ->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $finished)
            ->assertJsonPath('data.0.status', 'Finalizado');
    }

    public function test_history_orders_and_paginates_results(): void
    {
        $this->prepareHistorySchema();
        $this->authenticate();

        $oldest = $this->historyProgramming([
            'date' => '2026-11-27',
        ]);

        $latest = $this->historyProgramming([
            'date' => '2026-11-30',
        ]);

        $this->getJson(self::HISTORY.'?per_page=1&page=1')
            ->assertOk()
            ->assertJsonPath('total', 2)
            ->assertJsonPath('data.0.id', $latest)
            ->assertJsonPath('pagination.has_more_pages', true);

        $this->getJson(self::HISTORY.'?per_page=1&page=2')
            ->assertOk()
            ->assertJsonPath('data.0.id', $oldest)
            ->assertJsonPath('pagination.has_more_pages', false);
    }

    public function test_history_supports_month_and_date_filters(): void
    {
        $this->prepareHistorySchema();
        $this->authenticate();

        $november = $this->historyProgramming([
            'date' => '2026-11-30',
        ]);

        $this->historyProgramming([
            'date' => '2026-10-30',
        ]);

        $this->getJson(self::HISTORY.'?month=2026-11')
            ->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('data.0.id', $november);

        $this->getJson(
            self::HISTORY.'?from=2026-11-29&to=2026-11-30'
        )->assertOk()
            ->assertJsonPath('total', 1);
    }

    public function test_history_rejects_invalid_filters(): void
    {
        $this->prepareHistorySchema();
        $this->authenticate();

        foreach ([
            '?month=2026-13',
            '?from=2026-11-30',
            '?from=2026-11-30&to=2026-11-01',
            '?month=2026-11&from=2026-11-01&to=2026-11-30',
            '?per_page=101',
            '?zone_id=2',
            '?citizen_id=999',
            '?status=Programado',
        ] as $query) {
            $this->getJson(self::HISTORY.$query)
                ->assertUnprocessable();
        }
    }

    public function test_history_hides_cancelled_deleted_and_replaced_services(): void
    {
        $this->prepareHistorySchema();
        $this->authenticate();

        $cancelled = $this->historyProgramming([
            'status' => 'Anulado',
        ]);

        $deleted = $this->historyProgramming([
            'deleted_at' => now(),
        ]);

        $parent = $this->historyProgramming();

        $child = $this->historyProgramming([
            'parent_programming_id' => $parent,
        ]);

        $this->getJson(self::HISTORY)
            ->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('data.0.id', $child);

        foreach ([$cancelled, $deleted, $parent] as $id) {
            $this->getJson(self::HISTORY.'/'.$id)
                ->assertNotFound();
        }
    }

    public function test_history_detail_includes_team_route_and_rating(): void
    {
        $this->prepareHistorySchema();
        $this->authenticate();

        $id = $this->historyProgramming();

        $this->historyPoint($id);

        $this->historyPoint($id, [
            'latitude' => -6.747,
            'recorded_at' => '2026-11-30 14:05:00',
        ]);

        $this->historyRating($id, $this->citizen->id);

        $this->getJson(self::HISTORY.'/'.$id)
            ->assertOk()
            ->assertJsonPath('data.id', $id)
            ->assertJsonPath('data.route_finished', true)
            ->assertJsonPath(
                'data.driver',
                'Conductor de prueba'
            )
            ->assertJsonPath(
                'data.helpers.0',
                'Ayudante de prueba'
            )
            ->assertJsonPath('data.point_count', 2)
            ->assertJsonPath('data.route_total', 2)
            ->assertJsonPath('data.rating.stars', 5)
            ->assertJsonPath('data.already_rated', true)
            ->assertJsonPath('data.can_rate', false)
            ->assertJsonPath(
                'data.route.0.recorded_at',
                '2026-11-30T09:00:00-05:00'
            );
    }

    public function test_history_excludes_unrelated_and_invalid_route_points(): void
    {
        $this->prepareHistorySchema();
        $this->authenticate();

        $id = $this->historyProgramming();

        $valid = $this->historyPoint($id);

        $this->historyPoint($id, [
            'employee_id' => 79,
        ]);

        $this->historyPoint($id, [
            'recorded_at' => '2026-11-30 12:59:59',
        ]);

        $this->historyPoint($id, [
            'recorded_at' => '2026-11-30 16:00:01',
        ]);

        $this->historyPoint($id, [
            'latitude' => 100,
        ]);

        $other = $this->historyProgramming();

        $this->historyPoint($other);

        $this->getJson(self::HISTORY.'/'.$id)
            ->assertOk()
            ->assertJsonPath('data.point_count', 1)
            ->assertJsonPath('data.route.0.id', $valid);
    }

    public function test_history_route_supports_pagination(): void
    {
        $this->prepareHistorySchema();
        $this->authenticate();

        $id = $this->historyProgramming();

        for ($index = 0; $index < 501; $index++) {
            $this->historyPoint($id);
        }

        $this->getJson(self::HISTORY.'/'.$id)
            ->assertOk()
            ->assertJsonPath('data.route_total', 501)
            ->assertJsonPath('data.point_count', 500)
            ->assertJsonPath(
                'data.route_pagination.has_more_pages',
                true
            );

        $this->getJson(self::HISTORY.'/'.$id.'?route_page=2')
            ->assertOk()
            ->assertJsonPath('data.point_count', 1)
            ->assertJsonPath(
                'data.route_pagination.has_more_pages',
                false
            );
    }

    public function test_history_only_exposes_own_rating(): void
    {
        $this->prepareHistorySchema();
        $this->authenticate();

        $other = Citizen::create([
            'dni' => '00000002',
            'first_name' => 'Otro',
            'last_name' => 'Ciudadano',
            'email' => 'other@example.com',
            'password' => 'Password123',
        ]);

        $other->forceFill(['zone_id' => 1])->save();

        $id = $this->historyProgramming();

        $this->historyRating($id, $other->id, 2);

        $this->getJson(self::HISTORY)
            ->assertOk()
            ->assertJsonPath('data.0.rating_stars', null)
            ->assertJsonPath('data.0.can_rate', true);

        $this->getJson(self::HISTORY.'/'.$id)
            ->assertOk()
            ->assertJsonPath('data.rating', null)
            ->assertJsonPath('data.already_rated', false);

        $this->historyRating($id, $this->citizen->id, 5);

        $this->getJson(self::HISTORY)
            ->assertOk()
            ->assertJsonPath('data.0.rating_stars', 5)
            ->assertJsonPath('data.0.can_rate', false);
    }

    public function test_history_detail_cannot_access_other_zones_or_pending_services(): void
    {
        $this->prepareHistorySchema();
        $this->authenticate();

        $other = $this->historyProgramming([
            'zone_id' => 2,
        ]);

        $pending = $this->historyProgramming([
            'status' => 'Programado',
            'started_at' => null,
            'finished_at' => null,
        ]);

        foreach ([$other, $pending, 999999] as $id) {
            $this->getJson(self::HISTORY.'/'.$id)
                ->assertNotFound();
        }
    }

    public function test_history_supports_effective_finished_status(): void
    {
        $this->prepareHistorySchema();
        $this->authenticate();

        $id = $this->historyProgramming([
            'status' => 'Iniciado',
        ]);

        $this->getJson(self::HISTORY)
            ->assertOk()
            ->assertJsonPath('data.0.id', $id)
            ->assertJsonPath('data.0.status', 'Finalizado');
    }

    public function test_history_without_route_timestamps_returns_empty_route(): void
    {
        $this->prepareHistorySchema();
        $this->authenticate();

        $id = $this->historyProgramming([
            'started_at' => null,
            'finished_at' => null,
        ]);

        $this->historyPoint($id);

        $this->getJson(self::HISTORY.'/'.$id)
            ->assertOk()
            ->assertJsonPath('data.route_total', 0)
            ->assertJsonCount(0, 'data.route');
    }
}
