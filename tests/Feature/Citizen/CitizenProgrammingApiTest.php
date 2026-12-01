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
}
