<?php

namespace Tests\Feature;

use App\Models\admin\Contract;
use App\Models\admin\Attendance;
use App\Models\admin\Employee;
use App\Models\admin\Holiday;
use App\Models\admin\Programming;
use App\Models\admin\Reason;
use App\Models\admin\Shift;
use App\Models\admin\StaffGroup;
use App\Models\admin\Vacation;
use App\Models\admin\Vehicle;
use App\Services\ProgrammingService;
use App\Models\admin\Zone;
use App\Models\User;
use Database\Seeders\ReasonSeeder;
use Database\Seeders\OperationalStaffSeeder;
use Database\Seeders\StaffGroupsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ProgrammingBackendTest extends TestCase
{
    use RefreshDatabase;

    private StaffGroup $group;

    private Employee $driver;

    private Employee $helper;

    protected function beforeRefreshingDatabase(): void
    {
        if (config('database.default') !== 'sqlite' || config('database.connections.sqlite.database') !== ':memory:') {
            throw new \RuntimeException('Las pruebas de Programaciones requieren SQLite en memoria.');
        }
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(\Carbon\CarbonImmutable::parse('2026-10-30 12:00:00', 'America/Lima'));
        $this->actingAs(User::factory()->create());
        DB::table('employee_types')->insert([['id' => 1, 'name' => 'Conductor'], ['id' => 2, 'name' => 'Ayudante']]);
        $this->driver = $this->employee(1);
        $this->helper = $this->employee(2);
        $department = DB::table('departments')->insertGetId(['code' => '14', 'name' => 'Lambayeque']);
        $province = DB::table('provinces')->insertGetId(['department_id' => $department, 'code' => '1401', 'name' => 'Chiclayo']);
        $district = DB::table('districts')->insertGetId(['province_id' => $province, 'code' => '140105', 'name' => 'José Leonardo Ortiz']);
        $zone = Zone::create(['name' => 'Zona registrada', 'district_id' => $district]);
        $shift = Shift::create(['name' => 'Turno registrado', 'start_time' => '06:00', 'end_time' => '14:00']);
        $brand = DB::table('brands')->insertGetId(['name' => 'Marca']);
        $model = DB::table('brandmodels')->insertGetId(['name' => 'Modelo', 'brand_id' => $brand]);
        $type = DB::table('vehicletypes')->insertGetId(['name' => 'Recolector']);
        $color = DB::table('color')->insertGetId(['name' => 'Verde', 'code' => '#176542']);
        $vehicle = Vehicle::create(['name' => 'Recolector registrado', 'code' => 'RSU-1', 'plate' => 'ABC-123', 'year' => 2026, 'load_capacity' => 5, 'occupats_capacity' => 3, 'fuel_capacity' => 10, 'compact_capacity' => 5, 'brand_id' => $brand, 'model_id' => $model, 'type_id' => $type, 'color_id' => $color]);
        $this->group = StaffGroup::create(['name' => 'Equipo registrado', 'zone_id' => $zone->id, 'shift_id' => $shift->id, 'vehicle_id' => $vehicle->id, 'driver_id' => $this->driver->id, 'state' => true]);
        foreach ([1, 3, 5, 7] as $day) {
            $this->group->days()->create(['day' => $day]);
        }
        $this->group->helpers()->attach($this->helper);
    }

    private function employee(int $role): Employee
    {
        $number = Employee::count() + 1;
        $person = Employee::create(['employee_type_id' => $role, 'dni' => str_pad((string) $number, 8, '0', STR_PAD_LEFT), 'first_name' => 'Persona '.$number, 'last_name' => 'Registrada', 'birthdate' => '1990-01-01', 'email' => 'person'.$number.'@example.test', 'password' => 'not-used', 'status' => 'Activo']);
        Contract::create(['employee_id' => $person->id, 'type' => 'Permanente', 'start_date' => '2026-01-01', 'salary' => 1500, 'is_active' => true]);

        return $person;
    }

    private function alternativeVehicle(string $name, string $code, string $plate, int $capacity = 3): Vehicle
    {
        $template = $this->group->vehicle;

        return Vehicle::create([
            'name' => $name, 'code' => $code, 'plate' => $plate, 'year' => 2026,
            'load_capacity' => 5, 'occupats_capacity' => $capacity, 'fuel_capacity' => 10, 'compact_capacity' => 5,
            'brand_id' => $template->brand_id, 'model_id' => $template->model_id,
            'type_id' => $template->type_id, 'color_id' => $template->color_id,
        ]);
    }

    private function data(array $changes = []): array
    {
        return array_replace(['staff_group_id' => $this->group->id, 'shift_id' => $this->group->shift_id, 'driver_id' => $this->driver->id, 'helpers' => [$this->helper->id],
            'start_date' => '2026-11-02', 'end_date' => '2026-11-08', 'days' => [1, 3, 5, 7], 'notes' => 'Recorrido real', 'programming_id' => null], $changes);
    }

    private function copyWorkingDaysTo(StaffGroup $group): void
    {
        $group->days()->createMany($this->group->days()->get()->map(fn ($day) => ['day' => $day->day])->all());
    }

    private function groupData(array $changes = []): array
    {
        return array_replace(['name' => 'Nuevo equipo', 'shift_id' => $this->group->shift_id,
            'zone_id' => $this->group->zone_id, 'vehicle_id' => $this->group->vehicle_id,
            'driver_id' => $this->driver->id, 'helpers' => [$this->helper->id], 'days' => [2], 'state' => true], $changes);
    }

    public function test_staff_groups_require_active_driver_and_valid_roles_on_create_and_edit(): void
    {
        foreach ([['driver_id' => null], ['driver_id' => $this->helper->id], ['helpers' => [$this->driver->id]]] as $changes) {
            $this->postJson(route('staffgroups.store'), $this->groupData($changes))->assertUnprocessable();
            $this->putJson(route('staffgroups.update', $this->group), $this->groupData($changes))->assertUnprocessable();
        }
        $this->driver->update(['status' => 'Inactivo']);
        $this->postJson(route('staffgroups.store'), $this->groupData())->assertUnprocessable()->assertJsonValidationErrors('driver_id');
        $this->driver->update(['status' => 'Activo']);
        $this->helper->update(['status' => 'Inactivo']);
        $this->postJson(route('staffgroups.store'), $this->groupData())->assertUnprocessable()->assertJsonValidationErrors('helpers.0');
        $this->assertDatabaseCount('staff_groups', 1);
    }

    public function test_staff_groups_allow_optional_helpers_on_create_and_edit(): void
    {
        $this->group->vehicle->update(['occupats_capacity' => 1]);
        $this->postJson(route('staffgroups.store'), $this->groupData([
            'name' => 'Equipo solo conductor', 'vehicle_id' => $this->group->vehicle_id, 'helpers' => [], 'state' => false,
        ]))->assertCreated();
        $this->assertDatabaseHas('staff_groups', ['name' => 'Equipo solo conductor']);
        $this->postJson(route('staffgroups.store'), $this->groupData([
            'name' => 'Equipo helper nulo', 'vehicle_id' => $this->group->vehicle_id, 'helpers' => null, 'state' => false,
        ]))->assertCreated();
        $this->assertDatabaseCount('staff_group_helpers', 1);

        $this->putJson(route('staffgroups.update', $this->group), $this->groupData(['helpers' => []]))->assertOk();
        $this->assertSame(0, $this->group->fresh()->helpers()->count());
    }

    public function test_staff_groups_allow_zero_one_or_two_helpers_without_filling_capacity(): void
    {
        $secondHelper = $this->employee(2);
        foreach ([[], [$this->helper->id], [$this->helper->id, $secondHelper->id]] as $index => $helpers) {
            $this->postJson(route('staffgroups.store'), $this->groupData([
                'name' => 'Equipo capacidad '.$index,
                'helpers' => $helpers,
                'state' => false,
            ]))->assertCreated();
        }
        $this->assertDatabaseCount('staff_groups', 4);
    }

    public function test_staff_groups_reject_repeated_days_helpers_and_excess_capacity(): void
    {
        $this->postJson(route('staffgroups.store'), $this->groupData(['days' => [2, 2]]))->assertUnprocessable()->assertJsonValidationErrors('days.0');
        $this->postJson(route('staffgroups.store'), $this->groupData(['helpers' => [$this->helper->id, $this->helper->id]]))->assertUnprocessable()->assertJsonValidationErrors('helpers.0');
        $this->group->vehicle->update(['occupats_capacity' => 1]);
        $this->postJson(route('staffgroups.store'), $this->groupData())->assertUnprocessable()->assertJsonValidationErrors('helpers');
        $this->putJson(route('staffgroups.update', $this->group), $this->groupData())->assertUnprocessable()->assertJsonValidationErrors('helpers');
        $this->assertDatabaseCount('staff_groups', 1);
    }

    public function test_staff_groups_block_vehicle_conflicts_across_zones_and_personnel_conflicts(): void
    {
        $zone = $this->group->zone->replicate(); $zone->name = 'Otra zona'; $zone->save();
        $this->postJson(route('staffgroups.store'), $this->groupData(['zone_id' => $zone->id, 'days' => [1]]))
            ->assertUnprocessable()->assertJsonValidationErrors('vehicle_id');
        $vehicle = $this->group->vehicle->replicate(); $vehicle->plate = 'XYZ-999'; $vehicle->code = 'OTRO'; $vehicle->save();
        $this->postJson(route('staffgroups.store'), $this->groupData(['vehicle_id' => $vehicle->id, 'days' => [1]]))
            ->assertUnprocessable()->assertJsonValidationErrors('driver_id');
        $driver = $this->employee(1);
        $this->postJson(route('staffgroups.store'), $this->groupData(['vehicle_id' => $vehicle->id, 'driver_id' => $driver->id, 'days' => [1]]))
            ->assertUnprocessable()->assertJsonValidationErrors('helpers');
    }

    public function test_staff_groups_allow_other_days_and_own_edit_but_block_conflicting_update(): void
    {
        $this->postJson(route('staffgroups.store'), $this->groupData())->assertCreated();
        $other = StaffGroup::where('name', 'Nuevo equipo')->firstOrFail();
        $this->putJson(route('staffgroups.update', $other), $this->groupData())->assertOk();
        $this->putJson(route('staffgroups.update', $other), $this->groupData(['days' => [1]]))->assertUnprocessable();
        $this->assertSame([2], $other->days()->pluck('day')->all());
        $shift = Shift::create(['name' => 'Tarde', 'start_time' => '14:00', 'end_time' => '22:00']);
        $this->postJson(route('staffgroups.store'), $this->groupData(['name' => 'Otro turno', 'shift_id' => $shift->id, 'days' => [1]]))->assertCreated();
        $this->postJson(route('staffgroups.store'), $this->groupData(['name' => 'Otro turno']))->assertUnprocessable()->assertJsonValidationErrors('name');
    }

    public function test_staff_groups_ignore_inactive_reservations_and_revalidate_activation(): void
    {
        $this->postJson(route('staffgroups.store'), $this->groupData(['days' => [1], 'state' => false]))->assertCreated();
        $other = StaffGroup::where('name', 'Nuevo equipo')->firstOrFail();
        $this->assertFalse((bool) $other->state);
        $this->putJson(route('staffgroups.update', $other), $this->groupData(['days' => [1], 'state' => true]))->assertUnprocessable();
        $this->group->update(['state' => false]);
        $this->putJson(route('staffgroups.update', $other), $this->groupData(['days' => [1], 'state' => true]))->assertOk();
    }

    public function test_staff_group_selector_uses_active_people_and_active_reservations(): void
    {
        $query = ['turnos' => $this->group->shift_id, 'zona' => $this->group->zone_id, 'vehiculo' => null, 'dias' => [1]];
        $response = $this->getJson(route('staffgroups.helpers', $query))->assertOk();
        $this->assertArrayNotHasKey($this->driver->id, $response->json('conductores'));
        $this->assertArrayNotHasKey($this->group->vehicle_id, $response->json('vehiculos'));
        $this->group->update(['state' => false]);
        $response = $this->getJson(route('staffgroups.helpers', $query))->assertOk();
        $this->assertArrayHasKey($this->driver->id, $response->json('conductores'));
        $this->assertArrayHasKey($this->group->vehicle_id, $response->json('vehiculos'));
        $this->helper->update(['status' => 'Inactivo']);
        $response = $this->getJson(route('staffgroups.helpers', $query))->assertOk();
        $this->assertArrayNotHasKey($this->helper->id, $response->json('ayudantes'));
    }

    public function test_staff_group_selector_excludes_drivers_and_helpers_on_approved_vacation(): void
    {
        $vacationedDriver = $this->employee(1);
        $vacationedHelper = $this->employee(2);
        foreach ([$vacationedDriver, $vacationedHelper] as $employee) {
            Vacation::create([
                'employee_id' => $employee->id,
                'year' => 2026,
                'start_date' => today()->toDateString(),
                'end_date' => today()->toDateString(),
                'scheduled_days' => 1,
                'pending_days' => 29,
                'status' => 'Aprobada',
            ]);
        }

        $options = $this->getJson(route('staffgroups.helpers', [
            'turnos' => $this->group->shift_id,
            'zona' => $this->group->zone_id,
            'vehiculo' => null,
            'dias' => [1],
            'id_staff' => $this->group->id,
        ]))->assertOk();

        $options->assertJsonMissingPath('conductores.'.$vacationedDriver->id)
            ->assertJsonMissingPath('ayudantes.'.$vacationedHelper->id)
            ->assertJsonPath('conductores.'.$this->driver->id, $this->driver->dni.' — '.$this->driver->first_name.' '.$this->driver->last_name)
            ->assertJsonPath('ayudantes.'.$this->helper->id, $this->helper->dni.' — '.$this->helper->first_name.' '.$this->helper->last_name);
    }

    public function test_staff_group_list_warns_for_personnel_without_current_availability(): void
    {
        $this->group->vehicle()->update(['occupats_capacity' => 6]);
        $this->driver->contracts()->update(['end_date' => '2026-10-29']);
        Vacation::create([
            'employee_id' => $this->helper->id,
            'year' => 2026,
            'start_date' => '2026-10-30',
            'end_date' => '2026-11-02',
            'scheduled_days' => 4,
            'pending_days' => 26,
            'status' => 'Aprobada',
        ]);

        $row = $this->withHeader('X-Requested-With', 'XMLHttpRequest')
            ->getJson(route('staffgroups.index'))->assertOk()->json('data.0');

        $this->assertStringContainsString('Reasignar conductor', $row['driver']);
        $this->assertStringContainsString('bi-exclamation-triangle-fill text-warning', $row['driver']);
        $this->assertStringContainsString('Reasignar ayudante', $row['helpers']);
        $this->assertStringContainsString('bi-exclamation-triangle-fill text-warning', $row['helpers']);
        $this->assertSame(4, substr_count($row['helpers'], 'Asignar ayudante'));
    }

    public static function staffGroupSearchTerms(): array
    {
        return [
            'group name' => ['Equipo', 1],
            'shift' => ['Turno', 1],
            'zone' => ['Zona', 1],
            'vehicle' => ['Recolector', 1],
            'driver surname' => ['Salazar', 1],
            'driver full name' => ['Diego Salazar', 1],
            'helper name' => ['Valentina', 1],
            'helper full name' => ['Valentina Torres', 1],
            'no match' => ['Sin coincidencia', 0],
        ];
    }

    #[DataProvider('staffGroupSearchTerms')]
    public function test_staff_group_list_searches_group_details_and_assigned_personnel(string $term, int $expectedCount): void
    {
        $this->driver->update(['first_name' => 'Diego', 'last_name' => 'Salazar']);
        $this->helper->update(['first_name' => 'Valentina', 'last_name' => 'Torres']);

        $page = $this->withoutVite()->get(route('staffgroups.index'))->assertOk();
        $columns = [['data' => 'name', 'searchable' => 'true']];

        foreach (['shift_name' => 'shifts.name', 'zone_name' => 'zones.name', 'vehicle_name' => 'vehicles.name'] as $field => $column) {
            $page->assertSee("{ data: '$field', name: '$column' }", false);
            $columns[] = ['data' => $field, 'name' => $column, 'searchable' => 'true'];
        }

        foreach (['driver', 'helpers'] as $field) {
            $page->assertSee("{ data: '$field' }", false);
            $columns[] = ['data' => $field, 'searchable' => 'true'];
        }

        $response = $this->withHeader('X-Requested-With', 'XMLHttpRequest')
            ->getJson(route('staffgroups.index', [
                'draw' => 1,
                'start' => 0,
                'length' => 10,
                'columns' => $columns,
                'search' => ['value' => $term, 'regex' => 'false'],
            ]))
            ->assertOk()
            ->assertJsonMissingPath('error')
            ->assertJsonPath('recordsFiltered', $expectedCount)
            ->assertJsonCount($expectedCount, 'data');

        if ($expectedCount === 1) {
            $response->assertJsonPath('data.0.id', $this->group->id);
        }
    }

    public function test_staff_groups_seeder_respects_turn_day_conflicts_and_vehicle_capacity(): void
    {
        $this->seed(OperationalStaffSeeder::class);
        $this->group->days()->delete();
        $this->group->days()->create(['day' => 1]);
        $this->seed(StaffGroupsSeeder::class);
        $generatedCount = StaffGroup::query()->where('name', 'like', 'SEED-GRUPO-PERSONAL-%')->count();
        $this->assertGreaterThan(0, $generatedCount);

        $this->seed(StaffGroupsSeeder::class);
        $this->assertSame($generatedCount, StaffGroup::query()->where('name', 'like', 'SEED-GRUPO-PERSONAL-%')->count());

        $groups = StaffGroup::query()->with(['days', 'helpers', 'vehicle'])->where('state', true)->get();
        $occupied = [];
        foreach ($groups as $group) {
            $this->assertLessThanOrEqual((int) $group->vehicle->occupats_capacity, 1 + $group->helpers->count());
            if (str_starts_with($group->name, 'SEED-GRUPO-PERSONAL-')) {
                $this->assertGreaterThan(1, $group->days->count());
            }
            foreach ($group->days as $groupDay) {
                $slot = $group->shift_id.':'.$groupDay->day;
                $this->assertArrayNotHasKey('vehicle:'.$group->vehicle_id, $occupied[$slot] ?? []);
                $this->assertArrayNotHasKey('driver:'.$group->driver_id, $occupied[$slot] ?? []);
                $occupied[$slot]['vehicle:'.$group->vehicle_id] = true;
                $occupied[$slot]['driver:'.$group->driver_id] = true;

                foreach ($group->helpers as $helper) {
                    $this->assertArrayNotHasKey('helper:'.$helper->id, $occupied[$slot]);
                    $occupied[$slot]['helper:'.$helper->id] = true;
                }
            }
        }
    }

    private function checked(array $data): array
    {
        $check = $this->postJson(route('programming.check'), $data)->assertOk()->assertJsonPath('valid', true);

        return [...$data, 'validation_token' => $check->json('validation_token')];
    }

    private function generate(array $changes = [])
    {
        return $this->postJson(route('programming.store'), $this->checked($this->data($changes)))->assertCreated();
    }

    public function test_programming_index_loads_child_programming_ids_without_n_plus_one_queries(): void
    {
        $this->generate([
            'start_date' => '2026-11-02',
            'end_date' => '2026-11-08',
            'days' => [1, 3, 5, 7],
        ]);

        $origin = Programming::orderBy('date')->firstOrFail();
        $child = $origin->replicate();
        $child->parent_programming_id = $origin->id;
        $child->date = '2026-11-09';
        $child->group_date_key = null;
        $child->vehicle_date_key = null;
        $child->save();

        $programmingSelects = 0;
        DB::listen(function ($query) use (&$programmingSelects): void {
            if (preg_match('/from\s+"?programmings"?/i', $query->sql) === 1) {
                $programmingSelects++;
            }
        });

        $response = $this->getJson(route('programming.index', [
            'start_date' => '2026-11-02',
            'end_date' => '2026-11-09',
        ]))->assertOk();

        $response->assertJsonPath('data.0.child_programming_id', $child->id);
        $this->assertSame(2, $programmingSelects, 'One query loads the filtered rows and one eager-load query loads all child IDs.');
    }

    public function test_holiday_dashboard_summary_uses_one_aggregate_query(): void
    {
        Holiday::create(['name' => 'Año nuevo', 'date' => '2026-01-01', 'state' => true]);
        Holiday::create(['name' => 'Feriado de hoy', 'date' => '2026-10-30', 'state' => true]);
        Holiday::create(['name' => 'Navidad inactiva', 'date' => '2026-12-25', 'state' => false]);
        Holiday::create(['name' => 'Año anterior', 'date' => '2025-12-31', 'state' => true]);

        $holidaySelects = 0;
        DB::listen(function ($query) use (&$holidaySelects): void {
            if (preg_match('/from\s+"?holidays"?/i', $query->sql) === 1) {
                $holidaySelects++;
            }
        });

        $this->getJson(route('holidays.resumen'))
            ->assertOk()
            ->assertJsonPath('totalFeriados', 3)
            ->assertJsonPath('feriadosActivos', 2)
            ->assertJsonPath('proximosFeriados', 1);

        $this->assertSame(1, $holidaySelects, 'All three dashboard counters must be returned by one aggregate query.');
    }

    public function test_staff_group_listing_keeps_related_data_after_selective_eager_loading(): void
    {
        $response = $this->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])
            ->getJson(route('staffgroups.index'))
            ->assertOk()
            ->assertJsonPath('data.0.name', $this->group->name)
            ->assertJsonPath('data.0.shift_name', $this->group->shift->name)
            ->assertJsonPath('data.0.zone_name', $this->group->zone->name)
            ->assertJsonPath('data.0.vehicle_name', $this->group->vehicle->name);

        $this->assertStringContainsString('Persona', (string) $response->json('data.0.driver'));
        $this->assertNotEmpty($response->json('data.0.days'));
    }

    public function test_real_catalogs_and_daily_default_are_served(): void
    {
        $this->get(route('programming.index'))->assertOk()->assertSee('Equipo registrado')->assertSee('Zona registrada')->assertDontSee('Vista de demostración');
        $this->getJson(route('programming.group', $this->group))->assertOk()->assertJsonPath('capacity', 3)->assertJsonPath('days.3', 7);
        $this->generate();
        $this->travelTo(now()->setDate(2026, 11, 2));
        $this->getJson(route('programming.index'))->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.zone', 'Zona registrada');
        $this->getJson(route('programming.index', ['start_date' => '2026-11-01', 'end_date' => '2026-11-30']))->assertOk()->assertJsonCount(4, 'data');
    }

    public function test_same_group_and_team_can_be_scheduled_in_a_different_non_overlapping_shift(): void
    {
        $this->generate(['start_date' => '2026-11-02', 'end_date' => '2026-11-02', 'days' => [1]]);
        $evening = Shift::create(['name' => 'Turno tarde', 'start_time' => '15:00', 'end_time' => '22:00']);
        $payload = $this->data(['shift_id' => $evening->id, 'start_date' => '2026-11-02', 'end_date' => '2026-11-02', 'days' => [1]]);
        $this->postJson(route('programming.store'), $this->checked($payload))->assertCreated();
        $this->assertDatabaseCount('programmings', 2);
        $this->assertSame(2, Programming::where('staff_group_id', $this->group->id)->whereDate('date', '2026-11-02')->count());
        $this->assertSame(2, DB::table('programming_employees')->where('employee_id', $this->driver->id)->where('date', '2026-11-02')->count());
        $this->assertSame(2, DB::table('programming_employees')->where('employee_id', $this->helper->id)->where('date', '2026-11-02')->count());
    }

    public function test_same_group_cannot_be_scheduled_twice_in_the_same_shift_or_overlapping_hours(): void
    {
        $this->generate(['start_date' => '2026-11-02', 'end_date' => '2026-11-02', 'days' => [1]]);
        $sameShift = $this->data(['start_date' => '2026-11-02', 'end_date' => '2026-11-02', 'days' => [1]]);
        $this->postJson(route('programming.check'), $sameShift)->assertOk()->assertJsonPath('valid', false);
        $overlap = Shift::create(['name' => 'Turno solapado', 'start_time' => '13:00', 'end_time' => '20:00']);
        $this->postJson(route('programming.check'), $this->data(['shift_id' => $overlap->id, 'start_date' => '2026-11-02', 'end_date' => '2026-11-02', 'days' => [1]]))
            ->assertOk()->assertJsonPath('valid', false);
    }

    public function test_past_dates_are_rejected_but_today_is_allowed(): void
    {
        $past = $this->data(['start_date' => '2026-10-29', 'end_date' => '2026-10-30', 'days' => [4, 5]]);
        $this->postJson(route('programming.check'), $past)->assertUnprocessable()->assertJsonValidationErrors('start_date');
        $this->postJson(route('programming.store'), $past)->assertUnprocessable()->assertJsonValidationErrors('start_date');
        $this->generate(['start_date' => '2026-10-30', 'end_date' => '2026-10-30', 'days' => [5]])->assertJsonPath('created', 1);
        $this->assertDatabaseCount('programmings', 1);
    }

    public function test_save_rejects_a_validated_date_that_has_become_past_in_lima(): void
    {
        $this->travelTo(\Carbon\CarbonImmutable::parse('2026-11-02 23:59:00', 'America/Lima'));
        $checked = $this->checked($this->data(['end_date' => '2026-11-02']));
        $this->travel(2)->minutes();
        $this->postJson(route('programming.store'), $checked)->assertUnprocessable()->assertJsonValidationErrors('start_date');
        $this->assertDatabaseCount('programmings', 0);
    }

    public function test_past_programmings_remain_searchable_but_cannot_be_resaved_with_past_dates(): void
    {
        $this->generate(['end_date' => '2026-11-02']);
        $row = Programming::firstOrFail();
        $this->travelTo(\Carbon\CarbonImmutable::parse('2026-11-03 12:00:00', 'America/Lima'));
        $this->getJson(route('programming.index', ['start_date' => '2026-11-02', 'end_date' => '2026-11-02']))
            ->assertOk()->assertJsonCount(1, 'data');
        $past = $this->data(['programming_id' => $row->id, 'end_date' => '2026-11-02']);
        $this->putJson(route('programming.update', $row), $past)->assertUnprocessable()->assertJsonValidationErrors('start_date');
        $this->assertSame('2026-11-02', $row->fresh()->date->toDateString());
    }

    public function test_staff_group_personnel_options_and_saving_require_active_current_contracts(): void
    {
        $expiredDriver = $this->employee(1);
        $expiredDriver->contracts()->update(['end_date' => today()->subDay()]);
        $futureHelper = $this->employee(2);
        $futureHelper->contracts()->update(['start_date' => today()->addDay()]);
        $cancelledHelper = $this->employee(2);
        $cancelledHelper->contracts()->update(['cancelled_at' => now()]);
        $inactiveHelper = $this->employee(2);
        $inactiveHelper->update(['status' => 'Inactivo']);
        $noContractHelper = $this->employee(2);
        $noContractHelper->contracts()->delete();

        $options = $this->getJson(route('staffgroups.helpers', [
            'turnos' => $this->group->shift_id,
            'zona' => $this->group->zone_id,
            'vehiculo' => $this->group->vehicle_id,
            'dias' => [1],
            'id_staff' => $this->group->id,
        ]))->assertOk();

        $options->assertJsonPath('conductores.'.$this->driver->id, $this->driver->dni.' — '.$this->driver->first_name.' '.$this->driver->last_name)
            ->assertJsonPath('ayudantes.'.$this->helper->id, $this->helper->dni.' — '.$this->helper->first_name.' '.$this->helper->last_name)
            ->assertJsonPath('vehiculos.'.$this->group->vehicle_id.'.label', $this->group->vehicle->code.' — '.$this->group->vehicle->name.' (Capacidad: '.$this->group->vehicle->occupats_capacity.')');

        foreach ([$expiredDriver->id] as $id) {
            $options->assertJsonMissingPath('conductores.'.$id);
        }
        foreach ([$futureHelper->id, $cancelledHelper->id, $inactiveHelper->id, $noContractHelper->id] as $id) {
            $options->assertJsonMissingPath('ayudantes.'.$id);
        }

        $this->postJson(route('staffgroups.store'), [
            'name' => 'Grupo con conductor sin contrato',
            'shift_id' => $this->group->shift_id,
            'zone_id' => $this->group->zone_id,
            'vehicle_id' => $this->group->vehicle_id,
            'days' => [2],
            'driver_id' => $expiredDriver->id,
            'helpers' => [$this->helper->id],
        ])->assertUnprocessable()->assertJsonValidationErrors('driver_id');

        $this->putJson(route('staffgroups.update', $this->group), $this->groupData(['driver_id' => $expiredDriver->id]))
            ->assertUnprocessable()->assertJsonValidationErrors('driver_id');
        foreach ([$futureHelper, $cancelledHelper, $noContractHelper] as $helper) {
            $data = $this->groupData(['helpers' => [$helper->id]]);
            $this->postJson(route('staffgroups.store'), $data)->assertUnprocessable()->assertJsonValidationErrors('helpers');
            $this->putJson(route('staffgroups.update', $this->group), $data)->assertUnprocessable()->assertJsonValidationErrors('helpers');
        }
        $this->assertDatabaseCount('staff_groups', 1);
        $this->assertSame($this->driver->id, $this->group->fresh()->driver_id);
        $this->assertSame([$this->helper->id], $this->group->helpers()->pluck('employees.id')->all());
    }

    public function test_people_options_require_contracts_for_every_scheduled_date_and_both_roles(): void
    {
        $expired = $this->employee(1);
        $expired->contracts()->update(['end_date' => '2026-11-01']);
        $partial = $this->employee(2);
        $partial->contracts()->update(['end_date' => '2026-11-07']);
        $future = $this->employee(1);
        $future->contracts()->update(['start_date' => '2026-11-03']);
        $cancelled = $this->employee(2);
        $cancelled->contracts()->update(['cancelled_at' => now()]);
        $missing = $this->employee(2);
        $missing->contracts()->delete();
        $inactive = $this->employee(1);
        $inactive->update(['status' => 'Inactivo']);
        $query = $this->data();
        unset($query['driver_id'], $query['helpers']);
        $result = $this->getJson(route('programming.people', $query))->assertOk()
            ->assertJsonCount(1, 'drivers')->assertJsonCount(1, 'helpers')->assertJsonCount(4, 'dates');
        $result->assertJsonPath('drivers.0.id', $this->driver->id)->assertJsonPath('helpers.0.id', $this->helper->id);
        $this->getJson(route('programming.people', array_replace($query, ['end_date' => '2026-11-06'])))
            ->assertOk()->assertJsonCount(2, 'helpers');
        $this->assertDatabaseCount('programmings', 0);
    }

    public function test_people_options_exclude_approved_vacations_only_on_scheduled_days(): void
    {
        foreach ([$this->driver, $this->helper] as $person) {
            $vacation = Vacation::create(['employee_id' => $person->id, 'year' => 2026, 'start_date' => '2026-11-04', 'end_date' => '2026-11-04', 'scheduled_days' => 1, 'pending_days' => 29, 'status' => 'Aprobada']);
            $role = $person->id === $this->driver->id ? 'drivers' : 'helpers';
            $this->getJson(route('programming.people', $this->data()))->assertOk()->assertJsonCount(0, $role);
            $vacation->update(['status' => 'Pendiente']);
            $this->getJson(route('programming.people', $this->data()))->assertOk()->assertJsonCount(1, $role);
            $vacation->update(['status' => 'Aprobada', 'start_date' => '2026-11-03', 'end_date' => '2026-11-03']);
            $this->getJson(route('programming.people', $this->data()))->assertOk()->assertJsonCount(1, $role);
            $vacation->delete();
        }
    }

    public function test_people_options_follow_holiday_choices_and_return_empty_for_no_new_dates(): void
    {
        Holiday::create(['name' => 'Feriado', 'date' => '2026-11-04', 'state' => true]);
        Vacation::create(['employee_id' => $this->driver->id, 'year' => 2026, 'start_date' => '2026-11-04', 'end_date' => '2026-11-04', 'scheduled_days' => 1, 'pending_days' => 29, 'status' => 'Aprobada']);
        $this->getJson(route('programming.people', $this->data()))->assertOk()->assertJsonCount(1, 'drivers')->assertJsonCount(3, 'dates');
        $this->getJson(route('programming.people', $this->data(['work_holidays' => ['2026-11-04']])))
            ->assertOk()->assertJsonCount(0, 'drivers')->assertJsonCount(4, 'dates');
        $this->getJson(route('programming.people', $this->data(['start_date' => '2026-11-04', 'end_date' => '2026-11-04', 'days' => [3]])))
            ->assertOk()->assertJsonCount(0, 'dates')->assertJsonCount(0, 'drivers')->assertJsonCount(0, 'helpers');
    }

    public function test_people_options_check_same_shift_and_exclude_the_edited_assignment(): void
    {
        $this->generate(['end_date' => '2026-11-02']);
        $row = Programming::firstOrFail();
        $other = $this->group->replicate(); $other->name = 'Otro grupo'; $other->save(); $this->copyWorkingDaysTo($other);
        $query = $this->data(['staff_group_id' => $other->id, 'end_date' => '2026-11-02']);
        $this->getJson(route('programming.people', $query))->assertOk()->assertJsonCount(0, 'drivers')->assertJsonCount(0, 'helpers');
        $edit = $this->data(['programming_id' => $row->id, 'end_date' => '2026-11-02']);
        $this->getJson(route('programming.people', $edit))->assertOk()->assertJsonPath('drivers.0.id', $this->driver->id)
            ->assertJsonPath('helpers.0.id', $this->helper->id);
        $this->getJson(route('programming.people', $this->data(['end_date' => '2026-11-02'])))
            ->assertOk()->assertJsonCount(0, 'dates')->assertJsonCount(0, 'drivers');
        $shift = Shift::create(['name' => 'Otro turno', 'start_time' => '14:00', 'end_time' => '22:00']);
        $other->update(['shift_id' => $shift->id]);
        $this->getJson(route('programming.people', $query))->assertOk()->assertJsonCount(1, 'drivers')->assertJsonCount(1, 'helpers');
    }

    public function test_new_programming_options_use_real_overlapping_overnight_intervals(): void
    {
        $overnight = Shift::create(['name' => 'Turno madrugada', 'start_time' => '22:00', 'end_time' => '02:00']);
        $this->group->update(['shift_id' => $overnight->id]);
        $this->generate(['start_date' => '2026-11-01', 'end_date' => '2026-11-01', 'days' => [7]]);

        $early = Shift::create(['name' => 'Turno temprano', 'start_time' => '01:00', 'end_time' => '03:00']);
        $vehicle = $this->alternativeVehicle('Vehiculo temprano', 'RSU-9', 'EAR-123');
        $targetGroup = $this->group->replicate();
        $targetGroup->name = 'Equipo temprano';
        $targetGroup->shift_id = $early->id;
        $targetGroup->vehicle_id = $vehicle->id;
        $targetGroup->save();
        $this->copyWorkingDaysTo($targetGroup);

        $query = ['staff_group_id' => $targetGroup->id, 'start_date' => '2026-11-02', 'end_date' => '2026-11-02', 'days' => [1]];
        $options = $this->getJson(route('programming.people', $query))->assertOk()
            ->assertJsonCount(0, 'drivers')->assertJsonCount(0, 'helpers');
        $vehicleIds = collect($options->json('vehicles'))->pluck('id')->all();
        $this->assertNotContains($this->group->vehicle_id, $vehicleIds);
        $this->assertContains($vehicle->id, $vehicleIds);

        $this->postJson(route('programming.check'), $this->data([
            'staff_group_id' => $targetGroup->id,
            'vehicle_id' => $vehicle->id,
            'start_date' => '2026-11-02',
            'end_date' => '2026-11-02',
            'days' => [1],
        ]))->assertOk()->assertJsonPath('valid', false);

        $futureShift = Shift::create(['name' => 'Turno despues de medianoche', 'start_time' => '01:00', 'end_time' => '05:00']);
        $futureRoute = Programming::firstOrFail()->replicate();
        $futureRoute->date = '2026-11-03';
        $futureRoute->shift_id = $futureShift->id;
        $futureRoute->group_date_key = $this->group->id.':2026-11-03';
        $futureRoute->vehicle_date_key = '2026-11-03:'.$futureShift->id.':'.$this->group->vehicle_id;
        $futureRoute->save();
        $futureRoute->employees()->attach([
            $this->driver->id => ['date' => '2026-11-03', 'shift_id' => $futureShift->id, 'role' => 'driver'],
            $this->helper->id => ['date' => '2026-11-03', 'shift_id' => $futureShift->id, 'role' => 'helper'],
        ]);
        $lateShift = Shift::create(['name' => 'Turno nocturno', 'start_time' => '22:00', 'end_time' => '02:00']);
        $targetGroup->update(['shift_id' => $lateShift->id]);
        $targetGroup->days()->delete();
        $targetGroup->days()->create(['day' => 2]);
        $query = ['staff_group_id' => $targetGroup->id, 'start_date' => '2026-11-02', 'end_date' => '2026-11-02', 'days' => [2]];
        $options = $this->getJson(route('programming.people', $query))->assertOk()
            ->assertJsonCount(0, 'drivers')->assertJsonCount(0, 'helpers');
        $vehicleIds = collect($options->json('vehicles'))->pluck('id')->all();
        $this->assertNotContains($this->group->vehicle_id, $vehicleIds);
        $this->assertContains($vehicle->id, $vehicleIds);
        $this->postJson(route('programming.check'), $this->data([
            'staff_group_id' => $targetGroup->id,
            'vehicle_id' => $vehicle->id,
            'start_date' => '2026-11-02',
            'end_date' => '2026-11-02',
            'days' => [2],
        ]))->assertOk()->assertJsonPath('valid', false);
    }

    public function test_people_options_validate_period_group_and_authentication(): void
    {
        foreach ([['start_date' => '2026-10-29'], ['end_date' => '2026-11-01'], ['days' => []], ['days' => [8]], ['end_date' => '2028-01-01']] as $changes) {
            $this->getJson(route('programming.people', $this->data($changes)))->assertUnprocessable();
        }
        $this->group->update(['state' => false]);
        $this->getJson(route('programming.people', $this->data()))->assertUnprocessable();
        auth()->logout();
        $this->getJson(route('programming.people', $this->data()))->assertUnauthorized();
    }

    public function test_guests_cannot_read_or_write(): void
    {
        auth()->logout();
        $this->get(route('programming.index'))->assertRedirect(route('login'));
        $this->postJson(route('programming.check'), $this->data())->assertUnauthorized();
        $this->postJson(route('programming.store'), $this->data())->assertUnauthorized();
    }

    public function test_a_shift_used_by_a_staff_group_cannot_be_deleted(): void
    {
        $this->deleteJson(route('shifts.destroy', $this->group->shift_id))
            ->assertUnprocessable()->assertJsonValidationErrors('shift');
        $this->assertDatabaseHas('shifts', ['id' => $this->group->shift_id]);
    }

    public function test_programming_days_can_extend_the_group_defaults_without_changing_the_group(): void
    {
        $this->group->days()->delete();
        $this->group->days()->createMany([['day' => 1], ['day' => 2]]);
        $data = $this->data(['start_date' => '2026-11-07', 'end_date' => '2026-11-14', 'days' => [1, 2]]);
        $this->postJson(route('programming.store'), $this->checked($data))->assertCreated()->assertJsonPath('created', 2);
        $this->assertSame(['2026-11-09', '2026-11-10'], Programming::orderBy('date')->get()->map(fn ($row) => $row->date->toDateString())->all());
        $custom = array_replace($data, ['days' => [1, 2, 3, 4, 5, 6, 7]]);
        $this->getJson(route('programming.people', $custom))->assertOk()->assertJsonCount(6, 'dates')
            ->assertJsonPath('drivers.0.id', $this->driver->id)->assertJsonPath('helpers.0.id', $this->helper->id);
        $this->postJson(route('programming.store'), $this->checked($custom))->assertCreated()->assertJsonPath('created', 6);
        $this->assertDatabaseCount('programmings', 8);
        $this->assertSame([1, 2], $this->group->days()->orderBy('day')->pluck('day')->map(fn ($day) => (int) $day)->all());
    }

    public function test_edit_can_move_outside_group_days_including_authorized_holidays(): void
    {
        $this->group->days()->delete();
        $this->group->days()->createMany([['day' => 1], ['day' => 2]]);
        $this->generate(['end_date' => '2026-11-02', 'days' => [1]]);
        $row = Programming::firstOrFail();
        Holiday::create(['name' => 'Feriado domingo', 'date' => '2026-11-01', 'state' => true]);
        $edit = $this->data(['programming_id' => $row->id, 'start_date' => '2026-11-01', 'end_date' => '2026-11-01', 'days' => [7], 'work_holidays' => ['2026-11-01']]);
        $this->getJson(route('programming.people', $edit))->assertOk()->assertJsonPath('dates', ['2026-11-01']);
        $this->putJson(route('programming.update', $row), $this->checked($edit))->assertOk();
        $this->assertSame('2026-11-01', $row->fresh()->date->toDateString());
        $this->assertSame('2026-11-01', $row->fresh()->snapshot['holiday_work']['date']);
        $direct = array_replace($edit, ['start_date' => '2026-11-04', 'end_date' => '2026-11-04', 'days' => [3], 'work_holidays' => []]);
        app(\App\Services\ProgrammingService::class)->save($direct, auth()->id(), $row);
        $this->assertSame('2026-11-04', $row->fresh()->date->toDateString());
        $this->assertSame([1, 2], $this->group->days()->orderBy('day')->pluck('day')->map(fn ($day) => (int) $day)->all());
        $this->assertDatabaseCount('programmings', 1);
    }

    public function test_group_days_are_rechecked_when_saving_after_validation(): void
    {
        $checked = $this->checked($this->data());
        $this->group->days()->where('day', 7)->delete();
        $this->postJson(route('programming.store'), $checked)->assertUnprocessable()->assertJsonValidationErrors('programming');
        $this->assertDatabaseCount('programmings', 0);
    }

    public function test_calendar_holidays_duplicates_and_extra_weekdays(): void
    {
        Holiday::create(['name' => 'Feriado local', 'date' => '2026-11-04', 'state' => true]);
        Holiday::create(['name' => 'Inactivo', 'date' => '2026-11-06', 'state' => false]);
        $this->generate()->assertJsonPath('created', 3)->assertJsonPath('omitted_holidays.0', '2026-11-04');
        $this->assertDatabaseCount('programmings', 3);
        $this->postJson(route('programming.check'), $this->data())->assertOk()->assertJsonPath('valid', false)
            ->assertJsonPath('count', 0)->assertJsonPath('validation_token', null)->assertJsonCount(3, 'omitted_duplicates');
        $this->postJson(route('programming.store'), $this->data())->assertUnprocessable();
        $this->generate(['days' => [1, 2, 3, 5, 7]])->assertJsonPath('created', 1);
        $this->assertDatabaseCount('programmings', 4);
        $this->assertDatabaseHas('programmings', ['date' => '2026-11-03']);
    }

    public function test_repeated_generation_is_blocked_even_when_calling_save_directly(): void
    {
        $this->generate();
        try {
            app(\App\Services\ProgrammingService::class)->save($this->data(), auth()->id());
            $this->fail('No debe aceptar guardar una operación sin fechas nuevas.');
        } catch (\Illuminate\Validation\ValidationException $exception) {
            $this->assertStringContainsString('No hay fechas nuevas', $exception->errors()['programming'][0]);
        }
        $this->assertDatabaseCount('programmings', 4);
        $this->assertDatabaseCount('programming_employees', 8);
        $this->assertDatabaseCount('programming_changes', 4);
    }

    public function test_empty_generation_revokes_previous_validation_and_cannot_be_saved(): void
    {
        $checked = $this->checked($this->data());
        app(\App\Services\ProgrammingService::class)->save($this->data(), auth()->id());
        $this->postJson(route('programming.check'), $this->data())->assertOk()->assertJsonPath('valid', false)
            ->assertJsonPath('count', 0)->assertJsonPath('validation_token', null);
        $this->postJson(route('programming.store'), $checked)->assertUnprocessable();
        $this->assertDatabaseCount('programmings', 4);
    }

    public function test_all_holidays_omitted_does_not_authorize_an_empty_generation(): void
    {
        Holiday::create(['name' => 'Feriado local', 'date' => '2026-11-04', 'state' => true]);
        $data = $this->data(['start_date' => '2026-11-04', 'end_date' => '2026-11-04', 'days' => [3]]);
        $this->postJson(route('programming.check'), $data)->assertOk()->assertJsonPath('valid', false)
            ->assertJsonPath('count', 0)->assertJsonPath('validation_token', null)->assertJsonPath('omitted_holidays.0', '2026-11-04');
        $this->postJson(route('programming.store'), $data)->assertUnprocessable();
        $this->assertDatabaseCount('programmings', 0);
    }

    public function test_holiday_catalog_only_returns_active_dates_matching_period_and_weekdays(): void
    {
        Holiday::create(['name' => 'Feriado elegido', 'date' => '2026-11-04', 'state' => true]);
        Holiday::create(['name' => 'Otro día semanal', 'date' => '2026-11-03', 'state' => true]);
        Holiday::create(['name' => 'Feriado inactivo', 'date' => '2026-11-06', 'state' => false]);
        Holiday::create(['name' => 'Fuera del período', 'date' => '2026-12-02', 'state' => true]);
        $query = ['start_date' => '2026-11-02', 'end_date' => '2026-11-08', 'days' => [1, 3, 5, 7]];
        $this->getJson(route('programming.holidays', $query))->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.date', '2026-11-04')->assertJsonPath('data.0.names.0', 'Feriado elegido');
        $this->getJson(route('programming.holidays', array_replace($query, ['end_date' => '2026-11-01'])))->assertUnprocessable();
        auth()->logout();
        $this->getJson(route('programming.holidays', $query))->assertUnauthorized();
    }

    public function test_selected_holiday_is_generated_and_authorization_is_preserved_without_changing_calendar(): void
    {
        $holiday = Holiday::create(['name' => 'Feriado local', 'date' => '2026-11-04', 'state' => true]);
        $this->generate(['work_holidays' => ['2026-11-04']])->assertJsonPath('created', 4)->assertJsonPath('included_holidays.0', '2026-11-04');
        $row = Programming::whereDate('date', '2026-11-04')->firstOrFail();
        $this->assertSame('Feriado local', $row->snapshot['holiday_work']['names'][0]);
        $this->assertSame(auth()->id(), $row->snapshot['holiday_work']['authorized_by']);
        $this->assertNotEmpty($row->snapshot['holiday_work']['authorized_at']);
        $this->assertTrue($holiday->fresh()->state);
        $this->getJson(route('programming.show', $row))->assertOk()->assertJsonPath('work_holidays', ['2026-11-04']);
        $this->getJson(route('programming.history', $row->id))->assertOk()
            ->assertJsonPath('data.0.after.snapshot.holiday_work.date', '2026-11-04');
        $this->postJson(route('programming.check'), $this->data(['work_holidays' => ['2026-11-04']]))
            ->assertOk()->assertJsonPath('valid', false)->assertJsonPath('count', 0)->assertJsonPath('validation_token', null);
        $this->assertDatabaseCount('programmings', 4);
    }

    public function test_omitted_holiday_can_be_added_later_without_duplicating_other_dates(): void
    {
        Holiday::create(['name' => 'Feriado local', 'date' => '2026-11-04', 'state' => true]);
        $this->generate()->assertJsonPath('created', 3)->assertJsonPath('omitted_holidays.0', '2026-11-04');
        $this->generate(['work_holidays' => ['2026-11-04']])->assertJsonPath('created', 1)->assertJsonCount(3, 'omitted_duplicates');
        $this->assertDatabaseCount('programmings', 4);
    }

    public function test_holiday_exceptions_reject_invalid_inactive_outside_or_unselected_dates(): void
    {
        Holiday::create(['name' => 'Activo', 'date' => '2026-11-04', 'state' => true]);
        Holiday::create(['name' => 'Inactivo', 'date' => '2026-11-06', 'state' => false]);
        Holiday::create(['name' => 'Otro día semanal', 'date' => '2026-11-03', 'state' => true]);
        Holiday::create(['name' => 'Fuera del período', 'date' => '2026-11-09', 'state' => true]);
        foreach ([['2026-11-02'], ['2026-11-03'], ['2026-11-06'], ['2026-11-09'], ['2026-11-04', '2026-11-04'], ['malformado']] as $dates) {
            $this->postJson(route('programming.check'), $this->data(['work_holidays' => $dates]))->assertUnprocessable();
        }
        $this->assertDatabaseCount('programmings', 0);
    }

    public function test_working_a_holiday_still_checks_vacations_contracts_and_occupied_staff(): void
    {
        Holiday::create(['name' => 'Feriado local', 'date' => '2026-11-04', 'state' => true]);
        $data = $this->data(['start_date' => '2026-11-04', 'end_date' => '2026-11-04', 'days' => [3], 'work_holidays' => ['2026-11-04']]);
        foreach ([$this->driver, $this->helper] as $person) {
            $vacation = Vacation::create(['employee_id' => $person->id, 'year' => 2026, 'start_date' => '2026-11-04', 'end_date' => '2026-11-04', 'scheduled_days' => 1, 'pending_days' => 29, 'status' => 'Aprobada']);
            $this->postJson(route('programming.check'), $data)->assertOk()->assertJsonPath('valid', false)
                ->assertJsonPath('issues.0.reason', 'Vacaciones aprobadas');
            $vacation->delete();
        }
        $this->helper->contracts()->update(['end_date' => '2026-11-03']);
        $this->postJson(route('programming.check'), $data)->assertOk()->assertJsonPath('valid', false)->assertJsonPath('issues.0.reason', 'Sin contrato vigente');
        $this->helper->contracts()->update(['end_date' => null]);
        $this->postJson(route('programming.store'), $this->checked($data))->assertCreated();
        $other = $this->group->replicate(); $other->name = 'Otro grupo'; $other->save(); $this->copyWorkingDaysTo($other);
        $this->postJson(route('programming.check'), array_replace($data, ['staff_group_id' => $other->id]))->assertOk()->assertJsonPath('valid', false);
    }

    public function test_changing_holiday_choices_requires_revalidation_and_calendar_is_rechecked_on_save(): void
    {
        $holiday = Holiday::create(['name' => 'Feriado local', 'date' => '2026-11-04', 'state' => true]);
        $checked = $this->checked($this->data());
        $this->postJson(route('programming.store'), array_replace($checked, ['work_holidays' => ['2026-11-04']]))->assertUnprocessable();
        $checked = $this->checked($this->data(['work_holidays' => ['2026-11-04']]));
        $holiday->update(['state' => false]);
        $this->postJson(route('programming.store'), $checked)->assertUnprocessable();
        $this->assertDatabaseCount('programmings', 0);
    }

    public function test_holiday_programming_can_be_edited_with_its_exception_and_audited(): void
    {
        Holiday::create(['name' => 'Feriado local', 'date' => '2026-11-04', 'state' => true]);
        $data = $this->data(['start_date' => '2026-11-04', 'end_date' => '2026-11-04', 'days' => [3], 'work_holidays' => ['2026-11-04']]);
        $this->postJson(route('programming.store'), $this->checked($data))->assertCreated();
        $row = Programming::firstOrFail();
        $edit = array_replace($data, ['programming_id' => $row->id, 'notes' => 'Servicio autorizado']);
        $this->putJson(route('programming.update', $row), $this->checked($edit))->assertOk();
        $this->assertSame('Servicio autorizado', $row->fresh()->notes);
        $this->assertSame('2026-11-04', $row->fresh()->snapshot['holiday_work']['date']);
        $this->assertDatabaseCount('programming_changes', 2);
    }

    public function test_moving_a_route_to_a_holiday_requires_explicit_selection_and_updates_its_reservations(): void
    {
        Holiday::create(['name' => 'Todos los Santos', 'date' => '2026-11-01', 'state' => true]);
        $this->generate(['end_date' => '2026-11-02']);
        $row = Programming::firstOrFail();
        $edit = $this->data(['programming_id' => $row->id, 'start_date' => '2026-11-01', 'end_date' => '2026-11-01', 'days' => [7]]);
        $this->getJson(route('programming.holidays', ['start_date' => '2026-11-01', 'end_date' => '2026-11-01', 'days' => [7]]))
            ->assertOk()->assertJsonPath('data.0.date', '2026-11-01');
        $this->postJson(route('programming.check'), $edit)->assertOk()->assertJsonPath('valid', false)
            ->assertJsonPath('validation_token', null)->assertJsonPath('omitted_holidays', ['2026-11-01']);
        $this->putJson(route('programming.update', $row), $edit)->assertUnprocessable();
        $this->assertSame('2026-11-02', $row->fresh()->date->toDateString());
        $this->putJson(route('programming.update', $row), $this->checked(array_replace($edit, ['work_holidays' => ['2026-11-01']])))->assertOk();
        $this->assertSame('2026-11-01', $row->fresh()->date->toDateString());
        $this->assertSame('2026-11-01', $row->fresh()->snapshot['holiday_work']['date']);
        $this->assertDatabaseMissing('programming_employees', ['date' => '2026-11-02']);
        $this->assertDatabaseCount('programmings', 1);
        $this->assertDatabaseCount('programming_changes', 2);
        $this->assertDatabaseHas('programming_employees', ['programming_id' => $row->id, 'employee_id' => $this->driver->id, 'date' => '2026-11-01']);
    }

    public function test_editing_a_holiday_rejects_existing_group_date_and_keeps_original_route(): void
    {
        Holiday::create(['name' => 'Todos los Santos', 'date' => '2026-11-01', 'state' => true]);
        $this->generate(['start_date' => '2026-11-01', 'end_date' => '2026-11-02', 'days' => [7, 1], 'work_holidays' => ['2026-11-01']]);
        $row = Programming::whereDate('date', '2026-11-02')->firstOrFail();
        $edit = $this->data(['programming_id' => $row->id, 'start_date' => '2026-11-01', 'end_date' => '2026-11-01', 'days' => [7], 'work_holidays' => ['2026-11-01']]);
        $this->postJson(route('programming.check'), $edit)->assertOk()->assertJsonPath('valid', false)
            ->assertJsonPath('omitted_duplicates', ['2026-11-01'])->assertJsonPath('validation_token', null);
        $this->putJson(route('programming.update', $row), $edit)->assertUnprocessable();
        $this->assertSame('2026-11-02', $row->fresh()->date->toDateString());
        $this->assertDatabaseCount('programmings', 2);
    }

    public function test_moving_to_a_holiday_checks_personnel_and_vehicle_conflicts_and_rechecks_on_save(): void
    {
        Holiday::create(['name' => 'Todos los Santos', 'date' => '2026-11-01', 'state' => true]);
        $this->generate(['end_date' => '2026-11-02']);
        $row = Programming::firstOrFail();
        $edit = $this->data(['programming_id' => $row->id, 'start_date' => '2026-11-01', 'end_date' => '2026-11-01', 'days' => [7], 'work_holidays' => ['2026-11-01']]);
        $checked = $this->checked($edit);
        $other = $this->group->replicate(); $other->name = 'Otro recorrido feriado'; $other->save(); $this->copyWorkingDaysTo($other);
        app(\App\Services\ProgrammingService::class)->save(array_replace($edit, ['programming_id' => null, 'staff_group_id' => $other->id]), auth()->id());
        $this->putJson(route('programming.update', $row), $checked)->assertUnprocessable();
        $check = $this->postJson(route('programming.check'), $edit)->assertOk()->assertJsonPath('valid', false);
        $issues = collect($check->json('issues'));
        $this->assertTrue($issues->contains('employee_id', $this->driver->id));
        $this->assertTrue($issues->contains('employee_id', $this->helper->id));
        $this->assertTrue($issues->contains('reason', 'Vehículo asignado en la misma fecha y turno'));
        $this->assertSame('2026-11-02', $row->fresh()->date->toDateString());
        $this->assertDatabaseCount('programmings', 2);
    }

    public function test_edit_detects_already_authorized_holiday_before_checkbox_is_selected(): void
    {
        Holiday::create(['name' => 'Todos los Santos', 'date' => '2026-11-01', 'state' => true]);
        $this->generate(['start_date' => '2026-11-01', 'end_date' => '2026-11-02', 'days' => [7, 1], 'work_holidays' => ['2026-11-01']]);
        $row = Programming::whereDate('date', '2026-11-02')->firstOrFail();
        $existing = Programming::whereDate('date', '2026-11-01')->firstOrFail();
        $edit = $this->data(['programming_id' => $row->id, 'start_date' => '2026-11-01', 'end_date' => '2026-11-01', 'days' => [7]]);
        foreach ([[], ['2026-11-01']] as $selection) {
            $this->postJson(route('programming.check'), array_replace($edit, ['work_holidays' => $selection]))
                ->assertOk()->assertJsonPath('valid', false)->assertJsonPath('validation_token', null)
                ->assertJsonPath('omitted_duplicates', ['2026-11-01'])
                ->assertJsonPath('issues.0.routes.0.id', $existing->id)
                ->assertJsonPath('issues.0.routes.0.holiday_authorized', true)
                ->assertJsonPath('issues.0.routes.0.authorized_by', auth()->user()->name);
        }
        $this->assertSame('2026-11-02', $row->fresh()->date->toDateString());
        $this->assertDatabaseCount('programmings', 2);
    }

    public function test_edit_detects_another_routes_resources_even_when_holiday_is_unchecked(): void
    {
        Holiday::create(['name' => 'Todos los Santos', 'date' => '2026-11-01', 'state' => true]);
        $this->generate(['end_date' => '2026-11-02']);
        $row = Programming::firstOrFail();
        $other = $this->group->replicate(); $other->name = 'Otro recorrido autorizado'; $other->save(); $this->copyWorkingDaysTo($other);
        $this->generate(['staff_group_id' => $other->id, 'start_date' => '2026-11-01', 'end_date' => '2026-11-01', 'days' => [7], 'work_holidays' => ['2026-11-01']]);
        $edit = $this->data(['programming_id' => $row->id, 'start_date' => '2026-11-01', 'end_date' => '2026-11-01', 'days' => [7]]);
        $check = $this->postJson(route('programming.check'), $edit)->assertOk()->assertJsonPath('valid', false)
            ->assertJsonPath('issues.0.routes.0.group', 'Otro recorrido autorizado')
            ->assertJsonPath('issues.0.routes.0.holiday_authorized', true);
        $issues = collect($check->json('issues'));
        $this->assertTrue($issues->contains('employee_id', $this->driver->id));
        $this->assertTrue($issues->contains('employee_id', $this->helper->id));
        $this->assertTrue($issues->contains('reason', 'Vehículo asignado en la misma fecha y turno'));
    }

    public function test_another_holiday_route_with_different_resources_does_not_enable_or_block_this_route(): void
    {
        Holiday::create(['name' => 'Todos los Santos', 'date' => '2026-11-01', 'state' => true]);
        $this->generate(['end_date' => '2026-11-02']);
        $row = Programming::firstOrFail();
        $driver = $this->employee(1); $helper = $this->employee(2);
        $vehicle = $this->group->vehicle->replicate(); $vehicle->plate = 'HOL-001'; $vehicle->code = 'HOL-1'; $vehicle->save();
        $other = $this->group->replicate(); $other->name = 'Recursos diferentes'; $other->vehicle_id = $vehicle->id; $other->driver_id = $driver->id; $other->save(); $this->copyWorkingDaysTo($other);
        $this->generate(['staff_group_id' => $other->id, 'driver_id' => $driver->id, 'helpers' => [$helper->id], 'start_date' => '2026-11-01', 'end_date' => '2026-11-01', 'days' => [7], 'work_holidays' => ['2026-11-01']]);
        $edit = $this->data(['programming_id' => $row->id, 'start_date' => '2026-11-01', 'end_date' => '2026-11-01', 'days' => [7]]);
        $this->postJson(route('programming.check'), $edit)->assertOk()->assertJsonPath('valid', false)
            ->assertJsonCount(0, 'issues')->assertJsonPath('omitted_holidays', ['2026-11-01']);
        $this->putJson(route('programming.update', $row), $this->checked(array_replace($edit, ['work_holidays' => ['2026-11-01']])))->assertOk();
        $this->assertSame('2026-11-01', $row->fresh()->date->toDateString());
    }

    public function test_editing_rejects_a_weekday_that_does_not_match_the_new_date(): void
    {
        $this->generate(['end_date' => '2026-11-02']);
        $row = Programming::firstOrFail();
        $this->postJson(route('programming.check'), $this->data(['programming_id' => $row->id, 'start_date' => '2026-11-01', 'end_date' => '2026-11-01', 'days' => [1]]))
            ->assertUnprocessable()->assertJsonValidationErrors('programming');
        $this->assertSame('2026-11-02', $row->fresh()->date->toDateString());
    }

    public function test_availability_checks_both_roles_and_suggests_real_available_people(): void
    {
        $replacement = $this->employee(1);
        $helperReplacement = $this->employee(2);
        Vacation::create(['employee_id' => $this->driver->id, 'year' => 2026, 'start_date' => '2026-11-02', 'end_date' => '2026-11-04', 'scheduled_days' => 3, 'pending_days' => 27, 'status' => 'Aprobada']);
        $this->helper->contracts()->update(['end_date' => '2026-11-05']);
        $check = $this->postJson(route('programming.check'), $this->data())->assertOk()->assertJsonPath('valid', false);
        $this->assertStringContainsString('Vacaciones aprobadas', json_encode($check->json('issues'), JSON_UNESCAPED_UNICODE));
        $this->assertStringContainsString('Sin contrato vigente', json_encode($check->json('issues')));
        $this->assertSame($replacement->id, $check->json('suggestions.'.$this->driver->id.'.0.id'));
        $this->assertSame($helperReplacement->id, $check->json('suggestions.'.$this->helper->id.'.0.id'));
        $this->assertDatabaseCount('programmings', 0);
    }

    public function test_approved_vacations_block_both_roles_including_start_and_end_dates(): void
    {
        foreach ([$this->driver, $this->helper] as $person) {
            $vacation = Vacation::create(['employee_id' => $person->id, 'year' => 2026, 'start_date' => '2026-11-02', 'end_date' => '2026-11-04', 'scheduled_days' => 3, 'pending_days' => 27, 'status' => 'Aprobada']);
            $check = $this->postJson(route('programming.check'), $this->data())
                ->assertOk()->assertJsonPath('valid', false)->assertJsonPath('validation_token', null)
                ->assertJsonPath('issues.0.employee_id', $person->id)
                ->assertJsonPath('issues.0.reason', 'Vacaciones aprobadas')
                ->assertJsonPath('issues.0.dates', ['2026-11-02', '2026-11-04']);
            $this->assertNotEmpty($check->json('issues.0.person'));
            $this->postJson(route('programming.store'), $this->data())->assertUnprocessable();
            $vacation->delete();
        }
        $this->assertDatabaseCount('programmings', 0);
        $this->assertDatabaseCount('programming_employees', 0);
    }

    public function test_unapproved_or_outside_vacations_do_not_block_programming(): void
    {
        foreach ([['Pendiente', '2026-11-02', '2026-11-08'], ['Rechazada', '2026-11-02', '2026-11-08'], ['Aprobada', '2026-11-09', '2026-11-15'], ['Aprobada', '2026-10-26', '2026-11-01']] as [$status, $start, $end]) {
            $vacation = Vacation::create(['employee_id' => $this->driver->id, 'year' => 2026, 'start_date' => $start, 'end_date' => $end, 'scheduled_days' => 7, 'pending_days' => 23, 'status' => $status]);
            $this->postJson(route('programming.check'), $this->data())->assertOk()->assertJsonPath('valid', true)->assertJsonCount(0, 'issues');
            $vacation->delete();
        }
    }

    public function test_edit_save_rechecks_vacations_and_preserves_existing_assignments(): void
    {
        $this->generate(['end_date' => '2026-11-02']);
        $row = Programming::firstOrFail();
        foreach ([$this->driver, $this->helper] as $person) {
            $checked = $this->checked($this->data(['programming_id' => $row->id, 'end_date' => '2026-11-02', 'notes' => 'No debe guardarse']));
            $vacation = Vacation::create(['employee_id' => $person->id, 'year' => 2026, 'start_date' => '2026-11-02', 'end_date' => '2026-11-02', 'scheduled_days' => 1, 'pending_days' => 29, 'status' => 'Aprobada']);
            $this->putJson(route('programming.update', $row), $checked)->assertUnprocessable();
            $this->assertSame('Recorrido real', $row->fresh()->notes);
            $this->assertSame(2, $row->employees()->count());
            $this->postJson(route('programming.check'), $this->data(['programming_id' => $row->id, 'end_date' => '2026-11-02']))
                ->assertOk()->assertJsonPath('valid', false)->assertJsonPath('issues.0.employee_id', $person->id);
            $vacation->delete();
        }
        $this->assertDatabaseCount('programmings', 1);
        $this->assertDatabaseCount('programming_changes', 1);
    }

    public function test_validation_token_cannot_be_bypassed_or_reused_after_edits(): void
    {
        $this->postJson(route('programming.store'), $this->data())->assertUnprocessable();
        $checked = $this->checked($this->data());
        $this->postJson(route('programming.store'), [...$checked, 'notes' => 'Changed'])->assertUnprocessable();
        $this->assertDatabaseCount('programmings', 0);
        $this->postJson(route('programming.store'), $checked)->assertCreated();
        $this->postJson(route('programming.store'), $checked)->assertUnprocessable();
    }

    public function test_save_rechecks_database_when_availability_changes_after_validation(): void
    {
        $checked = $this->checked($this->data());
        Vacation::create(['employee_id' => $this->helper->id, 'year' => 2026, 'start_date' => '2026-11-02', 'end_date' => '2026-11-08', 'scheduled_days' => 7, 'pending_days' => 23, 'status' => 'Aprobada']);
        $this->postJson(route('programming.store'), $checked)->assertUnprocessable();
        $this->assertDatabaseCount('programmings', 0);
        $this->assertDatabaseCount('programming_employees', 0);
    }

    public function test_staff_and_vehicle_conflicts_but_different_shifts_are_allowed(): void
    {
        $this->generate();
        $other = $this->group->replicate();
        $other->name = 'Otro equipo';
        $other->save(); $this->copyWorkingDaysTo($other);
        $this->postJson(route('programming.check'), $this->data(['staff_group_id' => $other->id]))->assertOk()->assertJsonPath('valid', false);
        $shift = Shift::create(['name' => 'Otro turno', 'start_time' => '14:00', 'end_time' => '22:00']);
        $other->update(['shift_id' => $shift->id]);
        $this->generate(['staff_group_id' => $other->id])->assertJsonPath('created', 4);
        $this->assertDatabaseCount('programmings', 8);
    }

    public function test_capacity_roles_and_inactive_groups_are_rejected(): void
    {
        $this->group->vehicle->update(['occupats_capacity' => 1]);
        $this->postJson(route('programming.check'), $this->data())->assertUnprocessable();
        $checked = $this->checked($this->data(['helpers' => []]));
        $this->postJson(route('programming.store'), $checked)->assertCreated();
        $this->assertDatabaseCount('programming_employees', 4);
        $this->assertDatabaseHas('programming_employees', ['employee_id' => $this->driver->id, 'role' => 'driver']);
        $this->postJson(route('programming.check'), $this->data(['driver_id' => $this->helper->id, 'helpers' => []]))->assertUnprocessable();
        $this->group->update(['state' => false]);
        $this->postJson(route('programming.check'), $this->data(['helpers' => []]))->assertUnprocessable();
    }

    public function test_bulk_generation_accepts_zero_and_partial_helper_assignments(): void
    {
        $secondShift = Shift::create(['name' => 'Turno parcial', 'start_time' => '14:00', 'end_time' => '22:00']);
        $secondDriver = $this->employee(1);
        $secondHelper = $this->employee(2);
        $secondVehicle = $this->alternativeVehicle('Recolector parcial', 'RSU-PART', 'PAR-001', 3);
        $secondGroup = StaffGroup::create([
            'name' => 'Equipo parcial', 'zone_id' => $this->group->zone_id, 'shift_id' => $secondShift->id,
            'vehicle_id' => $secondVehicle->id, 'driver_id' => $secondDriver->id, 'state' => true,
        ]);
        $this->copyWorkingDaysTo($secondGroup);
        $payload = [
            'start_date' => '2026-11-02', 'end_date' => '2026-11-08', 'excluded_holidays' => [],
            'selected_shift_ids' => [$this->group->shift_id, $secondShift->id],
            'groups' => [
                ['staff_group_id' => $this->group->id, 'vehicle_id' => $this->group->vehicle_id, 'driver_id' => $this->driver->id, 'helpers' => []],
                ['staff_group_id' => $secondGroup->id, 'vehicle_id' => $secondVehicle->id, 'driver_id' => $secondDriver->id, 'helpers' => [$secondHelper->id]],
            ],
        ];

        $check = $this->postJson(route('programming.bulk.check'), $payload)->assertOk()->assertJsonPath('valid', true);
        $generated = $this->postJson(route('programming.bulk.generate'), [...$payload, 'validation_token' => $check->json('validation_token')])
            ->assertOk()->assertJsonPath('ids.0', 1)->assertJsonPath('created_count', 8);
        $this->assertCount(8, $generated->json('ids'));

        $this->assertSame(4, DB::table('programming_employees')->where('employee_id', $this->driver->id)->count());
        $this->assertSame(4, DB::table('programming_employees')->where('employee_id', $secondDriver->id)->count());
        $this->assertSame(4, DB::table('programming_employees')->where('employee_id', $secondHelper->id)->count());
    }

    public function test_bulk_check_reports_invalid_group_without_aborting_other_groups(): void
    {
        $secondVehicle = $this->alternativeVehicle('Recolector segundo', 'RSU-SECOND', 'SEC-001');
        $invalidGroup = StaffGroup::create([
            'name' => 'Equipo con rol incorrecto',
            'zone_id' => $this->group->zone_id,
            'shift_id' => $this->group->shift_id,
            'vehicle_id' => $secondVehicle->id,
            // El ayudante no puede ocupar el puesto de conductor.
            'driver_id' => $this->helper->id,
            'state' => true,
        ]);
        $this->copyWorkingDaysTo($invalidGroup);

        $response = $this->postJson(route('programming.bulk.check'), [
            'start_date' => '2026-11-02',
            'end_date' => '2026-11-02',
            'selected_shift_ids' => [$this->group->shift_id],
            'excluded_holidays' => [],
            'groups' => [
                [
                    'staff_group_id' => $invalidGroup->id,
                    'vehicle_id' => $secondVehicle->id,
                    'driver_id' => $this->helper->id,
                    'helpers' => [],
                ],
                [
                    'staff_group_id' => $this->group->id,
                    'vehicle_id' => $this->group->vehicle_id,
                    'driver_id' => $this->driver->id,
                    'helpers' => [],
                ],
            ],
        ])->assertOk()->assertJsonPath('valid', false)
            ->assertJsonPath('reports.0.group_id', $invalidGroup->id)
            ->assertJsonPath('reports.1.group_id', $this->group->id);

        $this->assertNotEmpty($response->json('reports.0.errors'));
        $this->assertSame([], $response->json('reports.1.errors'));
        $this->assertSame(0, Programming::count(), 'La consulta de disponibilidad no debe registrar programaciones.');
    }

    public function test_bulk_check_reuses_employees_contracts_vacations_and_holidays_for_all_groups(): void
    {
        $secondDriver = $this->employee(1);
        $secondVehicle = $this->alternativeVehicle('Segundo recolector', 'RSU-2', 'ABC-456');
        $secondGroup = StaffGroup::create([
            'name' => 'Segundo equipo',
            'zone_id' => $this->group->zone_id,
            'shift_id' => $this->group->shift_id,
            'vehicle_id' => $secondVehicle->id,
            'driver_id' => $secondDriver->id,
            'state' => true,
        ]);
        foreach ([1, 3, 5, 7] as $day) {
            $secondGroup->days()->create(['day' => $day]);
        }

        $queries = [];
        DB::listen(function ($query) use (&$queries): void {
            $queries[] = strtolower($query->sql);
        });

        $response = $this->postJson(route('programming.bulk.check'), [
            'start_date' => '2026-11-02',
            'end_date' => '2026-11-02',
            'selected_shift_ids' => [$this->group->shift_id],
            'excluded_holidays' => [],
            'groups' => [
                [
                    'staff_group_id' => $this->group->id,
                    'vehicle_id' => $this->group->vehicle_id,
                    'driver_id' => $this->driver->id,
                    'helpers' => [$this->helper->id],
                ],
                [
                    'staff_group_id' => $secondGroup->id,
                    'vehicle_id' => $secondVehicle->id,
                    'driver_id' => $secondDriver->id,
                    'helpers' => [],
                ],
            ],
        ])->assertOk()
            ->assertJsonPath('valid', true);

        $this->assertCount(2, $response->json('reports'));
        $this->assertSame(0, Programming::count(), 'La validación compartida no debe registrar programaciones.');

        $countQueriesForTable = static function (array $queries, string $table): int {
            return count(array_filter($queries, static function (string $sql) use ($table): bool {
                return str_contains($sql, 'from "'.$table.'"')
                    || str_contains($sql, 'from '.$table.' ')
                    || str_contains($sql, 'from '.$table.PHP_EOL);
            }));
        };

        // Each relation table is read once for the whole batch, not once per group.
        $this->assertSame(1, $countQueriesForTable($queries, 'contracts'));
        $this->assertSame(1, $countQueriesForTable($queries, 'vacations'));
        $this->assertSame(1, $countQueriesForTable($queries, 'holidays'));
    }

    public function test_bulk_check_validates_all_selected_references_with_batched_lookups(): void
    {
        $response = $this->postJson(route('programming.bulk.check'), [
            'start_date' => '2026-11-02',
            'end_date' => '2026-11-02',
            'selected_shift_ids' => [$this->group->shift_id],
            'excluded_holidays' => [],
            'groups' => [[
                'staff_group_id' => 999999,
                'vehicle_id' => 999998,
                'driver_id' => 999997,
                'helpers' => [999996],
            ]],
        ])->assertUnprocessable()
            ->assertJsonValidationErrors([
                'groups.0.staff_group_id',
                'groups.0.vehicle_id',
                'groups.0.driver_id',
                'groups.0.helpers.0',
            ]);

        $this->assertSame(0, Programming::count(), 'La validación de referencias no debe registrar programaciones.');
        $this->assertNull($response->json('validation_token'));
    }

    public function test_bulk_check_rejects_repeated_people_and_vehicle_capacity_overflow(): void
    {
        $repeatedHelperPayload = [
            'start_date' => '2026-11-02',
            'end_date' => '2026-11-02',
            'selected_shift_ids' => [$this->group->shift_id],
            'excluded_holidays' => [],
            'groups' => [[
                'staff_group_id' => $this->group->id,
                'vehicle_id' => $this->group->vehicle_id,
                'driver_id' => $this->driver->id,
                'helpers' => [$this->helper->id, $this->helper->id],
            ]],
        ];

        $repeatedResponse = $this->postJson(route('programming.bulk.check'), $repeatedHelperPayload)->assertUnprocessable();
        $this->assertStringContainsString('repetido dentro del mismo grupo', $repeatedResponse->json('errors.programming.0'));

        $secondHelper = $this->employee(2);
        $thirdHelper = $this->employee(2);
        $overflowPayload = $repeatedHelperPayload;
        $overflowPayload['groups'][0]['helpers'] = [$this->helper->id, $secondHelper->id, $thirdHelper->id];

        $overflowResponse = $this->postJson(route('programming.bulk.check'), $overflowPayload)->assertUnprocessable();
        $this->assertStringContainsString('supera la capacidad del vehículo', $overflowResponse->json('errors.programming.0'));
    }

    public function test_bulk_context_returns_turns_from_database_and_reports_incomplete_group_relations(): void
    {
        $newShift = Shift::create(['name' => 'Turno dinámico de prueba', 'start_time' => '14:00', 'end_time' => '22:00']);
        $incompleteGroup = StaffGroup::create([
            'name' => 'Equipo sin conductor',
            'zone_id' => $this->group->zone_id,
            'shift_id' => $this->group->shift_id,
            'vehicle_id' => $this->group->vehicle_id,
            'driver_id' => null,
            'state' => true,
        ]);
        $incompleteGroup->days()->create(['day' => 1]);

        $response = $this->postJson(route('programming.bulk.context'), [
            'start_date' => '2026-11-02',
            'end_date' => '2026-11-03',
        ])->assertOk()
            ->assertJsonFragment([
                'id' => $newShift->id,
                'name' => 'Turno dinámico de prueba',
                'start_time' => '14:00',
                'end_time' => '22:00',
                'state' => null,
            ])
            ->assertJsonPath('groups.0.shift_id', $this->group->shift_id)
            ->assertJsonPath('groups.0.capacity', 3)
            ->assertJsonPath('groups.0.configuration_issues', []);

        $reportedGroup = collect($response->json('groups'))->firstWhere('id', $incompleteGroup->id);
        $this->assertNull($reportedGroup['driver_id']);
        $this->assertContains('Falta el conductor asociado.', $reportedGroup['configuration_issues']);
    }

    public function test_bulk_check_detects_existing_resource_reservations_from_the_shared_period_snapshot(): void
    {
        $this->generate([
            'start_date' => '2026-11-02',
            'end_date' => '2026-11-02',
            'days' => [1],
            'helpers' => [],
        ]);

        $secondVehicle = $this->alternativeVehicle('Recolector de prueba masiva', 'RSU-MASS', 'MAS-001');
        $secondGroup = StaffGroup::create([
            'name' => 'Equipo de validación masiva',
            'zone_id' => $this->group->zone_id,
            'shift_id' => $this->group->shift_id,
            'vehicle_id' => $secondVehicle->id,
            'driver_id' => $this->driver->id,
            'state' => true,
        ]);
        $this->copyWorkingDaysTo($secondGroup);

        $response = $this->postJson(route('programming.bulk.check'), [
            'start_date' => '2026-11-02',
            'end_date' => '2026-11-02',
            'selected_shift_ids' => [$this->group->shift_id],
            'excluded_holidays' => [],
            'groups' => [[
                'staff_group_id' => $secondGroup->id,
                'vehicle_id' => $secondVehicle->id,
                'driver_id' => $this->driver->id,
                'helpers' => [],
            ]],
        ])->assertOk()->assertJsonPath('valid', false);

        $issues = collect($response->json('reports.0.errors'));
        $this->assertTrue($issues->contains(
            fn (array $issue) => str_contains($issue['reason'], 'Asignación en la misma fecha y turno')
        ));
        $this->assertDatabaseCount('programmings', 1);
    }

    public function test_bulk_check_requires_each_group_turn_to_be_selected(): void
    {
        $otherShift = Shift::create(['name' => 'Turno no seleccionado', 'start_time' => '14:00', 'end_time' => '22:00']);
        $payload = [
            'start_date' => '2026-11-02',
            'end_date' => '2026-11-02',
            'selected_shift_ids' => [$otherShift->id],
            'excluded_holidays' => [],
            'groups' => [[
                'staff_group_id' => $this->group->id,
                'vehicle_id' => $this->group->vehicle_id,
                'driver_id' => $this->driver->id,
                'helpers' => [],
            ]],
        ];

        $this->postJson(route('programming.bulk.check'), $payload)
            ->assertUnprocessable()
            ->assertJsonFragment(['El grupo Equipo registrado no pertenece a ninguno de los turnos seleccionados. Actualice la selección.']);
    }

    public function test_bulk_check_detects_resource_conflicts_between_overlapping_shift_intervals(): void
    {
        $overlappingShift = Shift::create(['name' => 'Turno traslapado masivo', 'start_time' => '13:00', 'end_time' => '20:00']);
        $secondDriver = $this->employee(1);
        $secondGroup = StaffGroup::create([
            'name' => 'Equipo turno traslapado',
            'zone_id' => $this->group->zone_id,
            'shift_id' => $overlappingShift->id,
            'vehicle_id' => $this->group->vehicle_id,
            'driver_id' => $secondDriver->id,
            'state' => true,
        ]);
        $this->copyWorkingDaysTo($secondGroup);
        $payload = [
            'start_date' => '2026-11-02',
            'end_date' => '2026-11-02',
            'selected_shift_ids' => [$this->group->shift_id, $overlappingShift->id],
            'excluded_holidays' => [],
            'groups' => [
                ['staff_group_id' => $this->group->id, 'vehicle_id' => $this->group->vehicle_id, 'driver_id' => $this->driver->id, 'helpers' => []],
                ['staff_group_id' => $secondGroup->id, 'vehicle_id' => $this->group->vehicle_id, 'driver_id' => $this->driver->id, 'helpers' => []],
            ],
        ];

        $response = $this->postJson(route('programming.bulk.check'), $payload)
            ->assertOk()
            ->assertJsonPath('valid', false);

        $this->assertNotEmpty($response->json('reports.0.errors'));
        $this->assertNotEmpty($response->json('reports.1.errors'));
        $this->assertStringContainsString('también está asignado', $response->json('reports.1.errors.0.reason'));
        $this->assertTrue(collect($response->json('reports.1.errors'))->contains(fn ($issue) => str_contains(strtolower($issue['reason']), 'persona')));
    }

    public function test_bulk_check_allows_adjacent_shift_intervals_to_share_resources(): void
    {
        $adjacentShift = Shift::create(['name' => 'Turno contiguo masivo', 'start_time' => '14:00', 'end_time' => '20:00']);
        $secondDriver = $this->employee(1);
        $secondGroup = StaffGroup::create([
            'name' => 'Equipo turno contiguo',
            'zone_id' => $this->group->zone_id,
            'shift_id' => $adjacentShift->id,
            'vehicle_id' => $this->group->vehicle_id,
            'driver_id' => $secondDriver->id,
            'state' => true,
        ]);
        $this->copyWorkingDaysTo($secondGroup);
        $payload = [
            'start_date' => '2026-11-02',
            'end_date' => '2026-11-02',
            'selected_shift_ids' => [$this->group->shift_id, $adjacentShift->id],
            'excluded_holidays' => [],
            'groups' => [
                ['staff_group_id' => $this->group->id, 'vehicle_id' => $this->group->vehicle_id, 'driver_id' => $this->driver->id, 'helpers' => []],
                ['staff_group_id' => $secondGroup->id, 'vehicle_id' => $this->group->vehicle_id, 'driver_id' => $secondDriver->id, 'helpers' => []],
            ],
        ];

        $this->postJson(route('programming.bulk.check'), $payload)
            ->assertOk()
            ->assertJsonPath('valid', true);
    }

    public function test_bulk_check_detects_overnight_resource_conflicts_on_the_next_calendar_date(): void
    {
        $overnightShift = Shift::create(['name' => 'Turno nocturno masivo', 'start_time' => '22:00', 'end_time' => '02:00']);
        $earlyShift = Shift::create(['name' => 'Turno temprano masivo', 'start_time' => '01:00', 'end_time' => '04:00']);
        $this->group->update(['shift_id' => $overnightShift->id]);
        $this->group->days()->delete();
        $this->group->days()->create(['day' => 1]);
        $secondDriver = $this->employee(1);
        $secondGroup = StaffGroup::create([
            'name' => 'Equipo temprano masivo',
            'zone_id' => $this->group->zone_id,
            'shift_id' => $earlyShift->id,
            'vehicle_id' => $this->group->vehicle_id,
            'driver_id' => $secondDriver->id,
            'state' => true,
        ]);
        $secondGroup->days()->create(['day' => 2]);
        $payload = [
            'start_date' => '2026-11-02',
            'end_date' => '2026-11-03',
            'selected_shift_ids' => [$overnightShift->id, $earlyShift->id],
            'excluded_holidays' => [],
            'groups' => [
                ['staff_group_id' => $this->group->id, 'vehicle_id' => $this->group->vehicle_id, 'driver_id' => $this->driver->id, 'helpers' => []],
                ['staff_group_id' => $secondGroup->id, 'vehicle_id' => $this->group->vehicle_id, 'driver_id' => $secondDriver->id, 'helpers' => []],
            ],
        ];

        $response = $this->postJson(route('programming.bulk.check'), $payload)
            ->assertOk()
            ->assertJsonPath('valid', false);

        $this->assertNotEmpty($response->json('reports.0.errors'));
        $this->assertNotEmpty($response->json('reports.1.errors'));
    }

    public function test_group_changes_after_validation_require_a_new_check(): void
    {
        $checked = $this->checked($this->data());
        $this->group->update(['name' => 'Configuración actualizada']);
        $this->postJson(route('programming.store'), $checked)->assertUnprocessable();
        $this->assertDatabaseCount('programmings', 0);
    }

    public function test_helpers_cannot_be_assigned_to_another_vehicle_in_the_same_shift(): void
    {
        $this->generate();
        $otherDriver = $this->employee(1);
        $vehicle = $this->group->vehicle->replicate();
        $vehicle->plate = 'XYZ-456';
        $vehicle->code = 'RSU-2';
        $vehicle->save();
        $other = $this->group->replicate();
        $other->name = 'Otro vehículo';
        $other->vehicle_id = $vehicle->id;
        $other->driver_id = $otherDriver->id;
        $other->save(); $this->copyWorkingDaysTo($other);
        $response = $this->postJson(route('programming.check'), $this->data(['staff_group_id' => $other->id, 'driver_id' => $otherDriver->id]))
            ->assertOk()->assertJsonPath('valid', false);
        $this->assertSame($this->helper->id, $response->json('issues.0.employee_id'));
        $this->assertSame('Asignación en la misma fecha y turno', $response->json('issues.0.reason'));
    }

    public function test_vehicle_cannot_be_reserved_by_different_people_in_the_same_shift(): void
    {
        $this->generate();
        $otherDriver = $this->employee(1);
        $otherHelper = $this->employee(2);
        $other = $this->group->replicate();
        $other->name = 'Otro personal';
        $other->save(); $this->copyWorkingDaysTo($other);
        $response = $this->postJson(route('programming.check'), $this->data(['staff_group_id' => $other->id, 'driver_id' => $otherDriver->id, 'helpers' => [$otherHelper->id]]))
            ->assertOk()->assertJsonPath('valid', false);
        $this->assertSame('Vehículo asignado en la misma fecha y turno', $response->json('issues.0.reason'));
    }

    public function test_expired_validation_and_cancelled_contracts_are_rejected(): void
    {
        $checked = $this->checked($this->data());
        $this->travel(16)->minutes();
        $this->postJson(route('programming.store'), $checked)->assertUnprocessable();
        $this->driver->contracts()->update(['cancelled_at' => now()]);
        $this->postJson(route('programming.check'), $this->data())->assertOk()->assertJsonPath('valid', false);
        $this->assertDatabaseCount('programmings', 0);
    }

    public function test_snapshots_edit_finish_and_history_are_persisted(): void
    {
        $this->generate(['end_date' => '2026-11-02']);
        $row = Programming::firstOrFail();
        $this->group->update(['name' => 'Plantilla renombrada']);
        $this->group->zone->update(['name' => 'Zona renombrada']);
        $this->getJson(route('programming.show', $row))->assertOk()->assertJsonPath('zone', 'Zona registrada')->assertJsonPath('group', 'Equipo registrado')->assertJsonPath('helper_ids.0', $this->helper->id);
        $data = $this->checked($this->data(['programming_id' => $row->id, 'end_date' => '2026-11-02', 'notes' => 'Cambio registrado']));
        $this->putJson(route('programming.update', $row), $data)->assertOk();
        $this->assertSame('Cambio registrado', $row->fresh()->notes);
        $this->assertSame(Programming::STATUS_PROGRAMMED, $row->fresh()->status);
        $this->postJson(route('programming.finish', $row))->assertOk();
        $this->assertSame('Finalizado', $row->fresh()->status);
        $this->assertNotNull($row->fresh()->finished_at);
        $this->getJson(route('programming.history', $row->id))->assertOk()->assertJsonCount(3, 'data')->assertJsonPath('data.1.before.notes', 'Recorrido real')->assertJsonPath('data.1.after.notes', 'Cambio registrado');
        $this->deleteJson(route('programming.destroy', $row))->assertUnprocessable();
    }

    public function test_real_resource_edits_set_rescheduled_status_and_note_only_edits_preserve_it(): void
    {
        $this->generate(['end_date' => '2026-11-02']);
        $row = Programming::firstOrFail();
        $vehicle = $this->alternativeVehicle('Vehiculo alternativo', 'RSU-10', 'ALT-123');
        $data = $this->checked($this->data([
            'programming_id' => $row->id,
            'end_date' => '2026-11-02',
            'vehicle_id' => $vehicle->id,
        ]));

        $this->putJson(route('programming.update', $row), $data)->assertOk();
        $this->assertSame(Programming::STATUS_RESCHEDULED, $row->fresh()->status);
        $options = $this->getJson(route('programming.people', $this->data([
            'programming_id' => $row->id,
            'end_date' => '2026-11-02',
        ])))->assertOk();
        $options->assertJsonPath('drivers.0.id', $this->driver->id)->assertJsonPath('helpers.0.id', $this->helper->id);
        $this->assertContains($vehicle->id, collect($options->json('vehicles'))->pluck('id')->all());

        $noteOnly = $this->checked($this->data([
            'programming_id' => $row->id,
            'end_date' => '2026-11-02',
            'vehicle_id' => $vehicle->id,
            'notes' => 'Observacion actualizada',
        ]));
        $this->putJson(route('programming.update', $row), $noteOnly)->assertOk();
        $this->assertSame(Programming::STATUS_RESCHEDULED, $row->fresh()->status);
        $this->assertSame(3, $row->changes()->count());
    }

    public function test_deletion_preserves_history_and_releases_reservations(): void
    {
        $this->generate(['end_date' => '2026-11-02']);
        $row = Programming::firstOrFail();
        $this->deleteJson(route('programming.destroy', $row))->assertOk();
        $this->assertSoftDeleted($row);
        $this->assertDatabaseCount('programming_employees', 0);
        $this->getJson(route('programming.history', $row->id))->assertOk()->assertJsonPath('data.1.action', 'Eliminación');
        $this->generate(['end_date' => '2026-11-02'])->assertJsonPath('created', 1);
        $this->assertSame(1, Programming::count());
    }

    public function test_programming_change_history_prevents_permanent_programming_deletion(): void
    {
        $this->generate(['end_date' => '2026-11-02']);
        $row = Programming::firstOrFail();

        try {
            $row->forceDelete();
            $this->fail('Una programación con historial no debe eliminarse permanentemente.');
        } catch (QueryException) {
            $this->assertDatabaseHas('programmings', ['id' => $row->id]);
            $this->assertDatabaseCount('programming_changes', 1);
        }
    }

    public function test_annulment_preserves_history_and_releases_reservations(): void
    {
        $this->generate(['end_date' => '2026-11-02']);
        $row = Programming::firstOrFail();

        $this->patchJson(route('programming.annul', $row))->assertOk();

        $this->assertSame('Anulado', $row->fresh()->status);
        $this->assertNull($row->fresh()->group_date_key);
        $this->assertNull($row->fresh()->vehicle_date_key);
        $this->assertDatabaseCount('programming_employees', 0);
        $this->getJson(route('programming.history', $row->id))->assertOk()->assertJsonPath('data.1.action', 'Anulación');
        $this->generate(['end_date' => '2026-11-02'])->assertJsonPath('created', 1);
        $this->assertSame(2, Programming::count());
    }

    public function test_programming_modifications_are_applied_individually_and_audited(): void
    {
        $this->seed(ReasonSeeder::class);
        $this->generate(['end_date' => '2026-11-02']);
        $row = Programming::firstOrFail();
        $newShift = Shift::create(['name' => 'Turno alternativo', 'start_time' => '14:00', 'end_time' => '22:00']);
        $vehicleTemplate = $this->group->vehicle;
        $newVehicle = Vehicle::create([
            'name' => 'Vehículo alternativo', 'code' => 'RSU-2', 'plate' => 'XYZ-987', 'year' => 2026,
            'load_capacity' => 5, 'occupats_capacity' => 3, 'fuel_capacity' => 10, 'compact_capacity' => 5,
            'brand_id' => $vehicleTemplate->brand_id, 'model_id' => $vehicleTemplate->model_id,
            'type_id' => $vehicleTemplate->type_id, 'color_id' => $vehicleTemplate->color_id,
        ]);
        $newDriver = $this->employee(1);
        $newHelper = $this->employee(2);
        $options = $this->getJson(route('programming.modifications', $row))->assertOk()
            ->assertJsonPath('current.shift_id', $row->shift_id);
        $this->assertContains('Turno alternativo', array_column($options->json('options.shifts'), 'name'));
        $this->assertNotEmpty($options->json('options.drivers'));

        $changes = [
            ['type' => 'shift', 'new_id' => $newShift->id, 'reason' => 'Necesidad operativa', 'description' => 'Se requiere cubrir el turno tarde.'],
            ['type' => 'vehicle', 'new_id' => $newVehicle->id, 'reason' => 'Mantenimiento preventivo', 'description' => 'La unidad habitual entrará a mantenimiento.'],
            ['type' => 'driver', 'new_id' => $newDriver->id, 'reason' => 'Cambio de disponibilidad', 'description' => 'Se reasigna el conductor disponible.'],
            ['type' => 'helper', 'old_id' => $this->helper->id, 'new_id' => $newHelper->id, 'reason' => 'Inasistencia', 'description' => 'Se cubre la ausencia del ayudante.'],
        ];

        $this->patchJson(route('programming.update-modifications', $row), ['changes' => $changes])
            ->assertOk()->assertJsonPath('count', 4);

        $row->refresh();
        $this->assertSame(Programming::STATUS_RESCHEDULED, $row->status);
        $this->assertSame($newShift->id, $row->shift_id);
        $this->assertSame($newVehicle->id, $row->vehicle_id);
        $this->assertSame($newDriver->id, $row->driver_id);
        $this->assertSame('Turno alternativo', $row->snapshot['shift']);
        $this->assertSame('Vehículo alternativo', $row->snapshot['vehicle']);
        $this->assertDatabaseCount('programming_changes', 5);
        $this->getJson(route('programming.modifications', $row))->assertOk()
            ->assertJsonCount(4, 'history')
            ->assertJsonPath('history.0.after.reason', 'Inasistencia')
            ->assertJsonPath('history.0.after.description', 'Se cubre la ausencia del ayudante.')
            ->assertJsonPath('history.0.before.value', 'Persona 2 Registrada');
    }

    public function test_programming_modifications_require_actual_changes_and_valid_roles_atomically(): void
    {
        $this->seed(ReasonSeeder::class);
        $this->generate(['end_date' => '2026-11-02']);
        $row = Programming::firstOrFail();
        $newShift = Shift::create(['name' => 'Turno alternativo', 'start_time' => '14:00', 'end_time' => '22:00']);

        $this->patchJson(route('programming.update-modifications', $row), ['changes' => [[
            'type' => 'shift', 'new_id' => $row->shift_id, 'reason' => 'Necesidad operativa', 'description' => 'No debe guardar el mismo turno.',
        ]]])->assertUnprocessable();
        $this->patchJson(route('programming.update-modifications', $row), ['changes' => [[
            'type' => 'shift', 'new_id' => $newShift->id, 'reason' => 'Otro', 'description' => 'Cambio temporal.',
        ]]])->assertUnprocessable();
        $this->patchJson(route('programming.update-modifications', $row), ['changes' => [
            ['type' => 'shift', 'new_id' => $newShift->id, 'reason' => 'Necesidad operativa', 'description' => 'Cambio temporal.'],
            ['type' => 'vehicle', 'new_id' => $this->alternativeVehicle('Vehículo de validación', 'RSU-8', 'UIO-321')->id, 'reason' => 'Reasignación operativa'],
            ['type' => 'driver', 'new_id' => $this->helper->id, 'reason' => 'Inasistencia', 'description' => 'Cargo incorrecto.'],
        ]])->assertUnprocessable();

        $this->assertSame('Programado', $row->fresh()->status);
        $this->assertSame($this->group->shift_id, $row->fresh()->shift_id);
        $this->assertDatabaseCount('programming_changes', 1);
    }

    public function test_modification_reasons_come_from_reason_catalog_and_are_required_to_exist(): void
    {
        $this->seed(ReasonSeeder::class);
        $this->generate(['end_date' => '2026-11-02']);
        $row = Programming::firstOrFail();
        Reason::query()->where('name', 'Necesidad operativa')->delete();

        $this->getJson(route('programming.modifications', $row))->assertOk()
            ->assertJsonMissing(['name' => 'Necesidad operativa'])
            ->assertJsonFragment(['name' => 'Avería mecánica'])
            ->assertJsonFragment(['name' => 'Ajuste de capacidad del vehículo']);
        $this->patchJson(route('programming.update-modifications', $row), ['changes' => [[
            'type' => 'shift', 'new_id' => Shift::create(['name' => 'Turno alternativo', 'start_time' => '14:00', 'end_time' => '22:00'])->id,
            'reason' => 'Necesidad operativa', 'description' => 'Motivo removido del catálogo.',
        ]]])->assertUnprocessable();
        $this->assertDatabaseCount('programming_changes', 1);
    }

    public function test_modification_description_is_optional_but_reason_remains_required(): void
    {
        $this->seed(ReasonSeeder::class);
        $this->generate(['end_date' => '2026-11-02']);
        $row = Programming::firstOrFail();
        $newShift = Shift::create(['name' => 'Turno alternativo', 'start_time' => '14:00', 'end_time' => '22:00']);

        $this->patchJson(route('programming.update-modifications', $row), ['changes' => [[
            'type' => 'shift', 'new_id' => $newShift->id, 'reason' => 'Necesidad operativa',
        ]]])->assertOk()->assertJsonPath('count', 1);
        $this->getJson(route('programming.modifications', $row))->assertOk()
            ->assertJsonPath('history.0.after.description', null);

        $anotherShift = Shift::create(['name' => 'Turno noche', 'start_time' => '22:00', 'end_time' => '06:00']);
        $this->patchJson(route('programming.update-modifications', $row), ['changes' => [[
            'type' => 'shift', 'new_id' => $anotherShift->id,
        ]]])->assertUnprocessable()->assertJsonValidationErrors('changes.0.reason');
    }

    public function test_modification_rejects_resources_reserved_in_overlapping_shifts(): void
    {
        $this->seed(ReasonSeeder::class);
        $this->generate(['end_date' => '2026-11-02']);
        $row = Programming::firstOrFail();
        $overlapShift = Shift::create(['name' => 'Turno traslapado', 'start_time' => '12:00', 'end_time' => '20:00']);
        $otherDriver = $this->employee(1);
        $vehicleTemplate = $this->group->vehicle;
        $otherVehicle = Vehicle::create([
            'name' => 'Vehículo de otro turno', 'code' => 'RSU-3', 'plate' => 'QWE-654', 'year' => 2026,
            'load_capacity' => 5, 'occupats_capacity' => 3, 'fuel_capacity' => 10, 'compact_capacity' => 5,
            'brand_id' => $vehicleTemplate->brand_id, 'model_id' => $vehicleTemplate->model_id,
            'type_id' => $vehicleTemplate->type_id, 'color_id' => $vehicleTemplate->color_id,
        ]);
        $otherRoute = $row->replicate();
        $otherRoute->shift_id = $overlapShift->id;
        $otherRoute->vehicle_id = $otherVehicle->id;
        $otherRoute->driver_id = $otherDriver->id;
        $otherRoute->group_date_key = null;
        $otherRoute->vehicle_date_key = null;
        $otherRoute->save();
        $otherRoute->employees()->attach([
            $otherDriver->id => ['date' => $row->date->toDateString(), 'shift_id' => $overlapShift->id, 'role' => 'driver'],
            $this->helper->id => ['date' => $row->date->toDateString(), 'shift_id' => $overlapShift->id, 'role' => 'helper'],
        ]);

        $options = $this->getJson(route('programming.modification-options', [
            'programming' => $row->id, 'shift_id' => $overlapShift->id,
        ]))->assertOk();
        $helperOption = collect($options->json('helpers'))->firstWhere('id', $this->helper->id);
        $this->assertNull($helperOption);
        $vehicleOption = collect($options->json('vehicles'))->firstWhere('id', $otherVehicle->id);
        $this->assertNull($vehicleOption);

        $this->patchJson(route('programming.update-modifications', $row), ['changes' => [[
            'type' => 'shift', 'new_id' => $overlapShift->id, 'reason' => 'Necesidad operativa',
            'description' => 'El ayudante ya tiene otro servicio traslapado.',
        ]]])->assertUnprocessable()->assertJsonValidationErrors('modifications');

        $this->patchJson(route('programming.update-modifications', $row), ['changes' => [[
            'type' => 'vehicle', 'new_id' => $otherVehicle->id, 'reason' => 'Reasignación operativa',
            'description' => 'El vehículo está asignado en un horario traslapado.',
        ]]])->assertUnprocessable()->assertJsonValidationErrors('modifications');

        $this->assertSame($this->group->shift_id, $row->fresh()->shift_id);
        $this->assertSame($this->group->vehicle_id, $row->fresh()->vehicle_id);
        $this->assertDatabaseCount('programming_changes', 1);
    }

    public function test_modification_rejects_staff_without_contract_or_on_approved_vacation(): void
    {
        $this->seed(ReasonSeeder::class);
        $this->generate(['end_date' => '2026-11-02']);
        $row = Programming::firstOrFail();
        $withoutContract = $this->employee(1);
        $withoutContract->contracts()->update(['cancelled_at' => now()]);
        $onVacation = $this->employee(1);
        Vacation::create([
            'employee_id' => $onVacation->id, 'year' => 2026, 'start_date' => '2026-11-02', 'end_date' => '2026-11-02',
            'scheduled_days' => 1, 'pending_days' => 29, 'status' => 'Aprobada',
        ]);
        foreach ([$withoutContract, $onVacation] as $employee) {
            $this->patchJson(route('programming.update-modifications', $row), ['changes' => [[
                'type' => 'driver', 'new_id' => $employee->id, 'reason' => 'Reasignación de personal',
                'description' => 'La persona no está disponible.',
            ]]])->assertUnprocessable()->assertJsonValidationErrors('modifications');
            $this->assertSame($this->driver->id, $row->fresh()->driver_id);
            $this->assertSame('Programado', $row->fresh()->status);
        }

        $this->assertSame($this->group->shift_id, $row->fresh()->shift_id);
        $this->assertDatabaseCount('programming_changes', 1);
    }

    public function test_personnel_changes_are_independent_and_vehicle_changes_require_equal_capacity(): void
    {
        $this->seed(ReasonSeeder::class);
        $this->generate(['end_date' => '2026-11-02']);
        $row = Programming::firstOrFail();

        $newHelper = $this->employee(2);
        $this->patchJson(route('programming.update-modifications', $row), ['changes' => [[
            'type' => 'helper', 'old_id' => $this->helper->id, 'new_id' => $newHelper->id,
            'reason' => 'Reasignación de personal',
        ]]])->assertOk()->assertJsonPath('count', 1);
        $this->patchJson(route('programming.update-modifications', $row), ['changes' => [[
            'type' => 'remove_helper', 'old_id' => $newHelper->id, 'reason' => 'Reasignación de personal',
        ]]])->assertUnprocessable();

        $smallerVehicle = $this->alternativeVehicle('Vehículo de menor capacidad', 'RSU-10', 'UIO-323', 2);
        $this->patchJson(route('programming.update-modifications', $row), ['changes' => [[
            'type' => 'vehicle', 'new_id' => $smallerVehicle->id, 'reason' => 'Reasignación operativa',
        ]]])->assertUnprocessable()->assertJsonValidationErrors('modifications');
        $this->assertSame($this->group->vehicle_id, $row->fresh()->vehicle_id);

        $vehicle = $this->alternativeVehicle('Vehículo alternativo', 'RSU-11', 'UIO-324');
        $this->patchJson(route('programming.update-modifications', $row), ['changes' => [[
            'type' => 'vehicle', 'new_id' => $vehicle->id, 'reason' => 'Reasignación operativa',
        ]]])->assertOk()->assertJsonPath('count', 1);

        $anotherVehicle = $this->alternativeVehicle('Otro vehículo', 'RSU-12', 'UIO-325');
        $this->patchJson(route('programming.update-modifications', $row), ['changes' => [[
            'type' => 'vehicle', 'new_id' => $anotherVehicle->id, 'reason' => 'Reasignación operativa',
        ]]])->assertOk()->assertJsonPath('count', 1);
        $this->assertSame($anotherVehicle->id, $row->fresh()->vehicle_id);
        $this->assertDatabaseCount('programming_changes', 4);
    }

    public function test_retainer_driver_is_listed_once_and_replacement_preserves_group_and_history(): void
    {
        $this->seed(ReasonSeeder::class);
        $this->generate(['start_date' => '2026-11-02', 'end_date' => '2026-11-02', 'days' => [1]]);
        $row = Programming::firstOrFail();
        $retainer = $this->employee(1);
        Attendance::create([
            'employee_id' => $retainer->id, 'shift_id' => $row->shift_id, 'date' => $row->date,
            'time' => '05:45:00', 'type' => 'Entrada', 'status' => 'Presente', 'origin' => 'Retén',
        ]);

        $options = $this->getJson(route('programming.modification-options', [
            'programming' => $row->id, 'shift_id' => $row->shift_id,
        ]))->assertOk()->json();
        $this->assertCount(0, collect($options['drivers'])->where('id', $retainer->id));
        $this->assertCount(1, collect($options['retainers'])->where('id', $retainer->id));

        $this->patchJson(route('programming.update-modifications', $row), ['changes' => [[
            'type' => 'driver', 'new_id' => $retainer->id, 'is_retainer' => true,
            'reason' => 'Reasignación de personal',
        ]]])->assertOk();

        $fresh = $row->fresh();
        $this->assertSame($this->group->id, $fresh->staff_group_id);
        $this->assertSame($retainer->id, $fresh->driver_id);
        $change = DB::table('programming_changes')->latest('id')->first();
        $this->assertSame($this->driver->id, json_decode($change->before, true)['id']);
        $this->assertSame($retainer->id, json_decode($change->after, true)['id']);
        $this->assertDatabaseHas('attendances', [
            'employee_id' => $retainer->id, 'origin' => 'Retén', 'type' => 'Entrada',
        ]);
        $this->assertSame(1, Attendance::where('employee_id', $retainer->id)->where('type', 'Entrada')->count());
    }

    public function test_retainer_helper_replacement_requires_explicit_valid_attendance(): void
    {
        $this->seed(ReasonSeeder::class);
        $this->generate(['start_date' => '2026-11-02', 'end_date' => '2026-11-02', 'days' => [1]]);
        $row = Programming::firstOrFail();
        $retainer = $this->employee(2);
        Attendance::create([
            'employee_id' => $retainer->id, 'shift_id' => $row->shift_id, 'date' => $row->date,
            'time' => '05:45:00', 'type' => 'Entrada', 'status' => 'Presente', 'origin' => 'Retén',
        ]);

        $this->patchJson(route('programming.update-modifications', $row), ['changes' => [[
            'type' => 'helper', 'old_id' => $this->helper->id, 'new_id' => $retainer->id,
            'is_retainer' => true, 'reason' => 'Reasignación de personal',
        ]]])->assertOk();

        $this->assertDatabaseHas('programming_employees', [
            'programming_id' => $row->id, 'employee_id' => $retainer->id, 'role' => 'helper',
        ]);
        $this->assertSame(1, Attendance::where('employee_id', $retainer->id)->where('type', 'Entrada')->count());
    }

    public function test_retainer_selection_rejects_missing_or_completed_attendance_and_unmarked_selection(): void
    {
        $this->seed(ReasonSeeder::class);
        $this->generate(['start_date' => '2026-11-02', 'end_date' => '2026-11-02', 'days' => [1]]);
        $row = Programming::firstOrFail();
        $retainer = $this->employee(1);
        $base = ['type' => 'driver', 'new_id' => $retainer->id, 'reason' => 'Reasignación de personal'];

        $this->patchJson(route('programming.update-modifications', $row), ['changes' => [$base + ['is_retainer' => true]]])
            ->assertUnprocessable();

        Attendance::create([
            'employee_id' => $retainer->id, 'shift_id' => $row->shift_id, 'date' => $row->date,
            'time' => '05:45:00', 'type' => 'Entrada', 'status' => 'Presente', 'origin' => 'Retén',
        ]);
        Attendance::create([
            'employee_id' => $retainer->id, 'shift_id' => $row->shift_id, 'date' => $row->date,
            'time' => '14:00:00', 'type' => 'Salida', 'status' => 'Presente', 'origin' => 'Retén',
        ]);
        $this->patchJson(route('programming.update-modifications', $row), ['changes' => [$base + ['is_retainer' => true]]])
            ->assertUnprocessable();

        $unmarked = $this->employee(1);
        $this->patchJson(route('programming.update-modifications', $row), ['changes' => [[
            'type' => 'driver', 'new_id' => $unmarked->id, 'reason' => 'Reasignación de personal',
        ]]])->assertOk();
    }

    public function test_retainer_replacement_rejects_an_incompatible_existing_route(): void
    {
        $this->seed(ReasonSeeder::class);
        $this->generate(['start_date' => '2026-11-02', 'end_date' => '2026-11-02', 'days' => [1]]);
        $row = Programming::firstOrFail();
        $retainer = $this->employee(1);
        Attendance::create([
            'employee_id' => $retainer->id, 'shift_id' => $row->shift_id, 'date' => $row->date,
            'time' => '05:45:00', 'type' => 'Entrada', 'status' => 'Presente', 'origin' => 'Retén',
        ]);
        $conflict = Shift::create(['name' => 'Turno incompatible', 'start_time' => '10:00', 'end_time' => '18:00']);
        $otherRoute = $row->replicate();
        $otherRoute->shift_id = $conflict->id;
        $otherRoute->driver_id = $retainer->id;
        $otherRoute->group_date_key = null;
        $otherRoute->vehicle_date_key = null;
        $otherRoute->save();
        $otherRoute->employees()->attach([
            $retainer->id => ['date' => $row->date->toDateString(), 'shift_id' => $conflict->id, 'role' => 'driver'],
        ]);

        $this->patchJson(route('programming.update-modifications', $row), ['changes' => [[
            'type' => 'driver', 'new_id' => $retainer->id, 'is_retainer' => true,
            'reason' => 'Reasignación de personal',
        ]]])->assertUnprocessable();

        $this->assertSame($this->driver->id, $row->fresh()->driver_id);
        $this->assertSame('Programado', $row->fresh()->status);
    }

    public function test_modification_checks_overnight_shift_conflicts_from_the_previous_date(): void
    {
        $this->seed(ReasonSeeder::class);
        $this->generate(['end_date' => '2026-11-02']);
        $row = Programming::firstOrFail();
        $overnightShift = Shift::create(['name' => 'Turno de madrugada', 'start_time' => '20:00', 'end_time' => '02:00']);
        $earlyShift = Shift::create(['name' => 'Turno madrugada temprano', 'start_time' => '01:00', 'end_time' => '04:00']);
        $otherDriver = $this->employee(1);
        $otherVehicle = $this->group->vehicle;
        $previousRoute = $row->replicate();
        $previousRoute->date = '2026-11-01';
        $previousRoute->shift_id = $overnightShift->id;
        $previousRoute->driver_id = $otherDriver->id;
        $previousRoute->group_date_key = null;
        $previousRoute->vehicle_date_key = null;
        $previousRoute->save();
        $previousRoute->employees()->attach([
            $otherDriver->id => ['date' => '2026-11-01', 'shift_id' => $overnightShift->id, 'role' => 'driver'],
            $this->helper->id => ['date' => '2026-11-01', 'shift_id' => $overnightShift->id, 'role' => 'helper'],
        ]);

        $options = $this->getJson(route('programming.modification-options', [
            'programming' => $row->id, 'shift_id' => $earlyShift->id,
        ]))->assertOk();
        $helperOption = collect($options->json('helpers'))->firstWhere('id', $this->helper->id);
        $this->assertNull($helperOption);
        $this->assertNull(collect($options->json('vehicles'))->firstWhere('id', $otherVehicle->id));

        $this->patchJson(route('programming.update-modifications', $row), ['changes' => [[
            'type' => 'shift', 'new_id' => $earlyShift->id, 'reason' => 'Necesidad operativa',
            'description' => 'El ayudante tiene un turno nocturno que termina a las 02:00.',
        ]]])->assertUnprocessable()->assertJsonValidationErrors('modifications');

        $this->assertSame($this->group->shift_id, $row->fresh()->shift_id);
        $this->assertDatabaseCount('programming_changes', 1);
    }

    public function test_vehicle_change_rejects_a_different_occupant_capacity(): void
    {
        $this->seed(ReasonSeeder::class);
        $this->generate(['end_date' => '2026-11-02']);
        $row = Programming::firstOrFail();
        $additionalHelper = $this->employee(2);
        $row->employees()->attach($additionalHelper->id, [
            'date' => $row->date->toDateString(), 'shift_id' => $row->shift_id, 'role' => 'helper',
        ]);
        $row->refresh();
        $vehicleTemplate = $this->group->vehicle;
        $smallerVehicle = Vehicle::create([
            'name' => 'Vehículo de capacidad reducida', 'code' => 'RSU-4', 'plate' => 'RTY-432', 'year' => 2026,
            'load_capacity' => 5, 'occupats_capacity' => 2, 'fuel_capacity' => 10, 'compact_capacity' => 5,
            'brand_id' => $vehicleTemplate->brand_id, 'model_id' => $vehicleTemplate->model_id,
            'type_id' => $vehicleTemplate->type_id, 'color_id' => $vehicleTemplate->color_id,
        ]);
        $largerVehicle = $this->alternativeVehicle('Vehículo de mayor capacidad', 'RSU-5', 'RTY-433', 4);
        $availableVehicles = $this->getJson(route('programming.modifications', $row))->assertOk()->json('options.vehicles');
        $this->assertNotContains($smallerVehicle->id, array_column($availableVehicles, 'id'));
        $this->assertNotContains($largerVehicle->id, array_column($availableVehicles, 'id'));
        $this->assertContains($this->group->vehicle_id, array_column($availableVehicles, 'id'));
        $this->patchJson(route('programming.update-modifications', $row), ['changes' => [[
            'type' => 'vehicle', 'new_id' => $smallerVehicle->id,
            'reason' => 'Reasignación operativa', 'description' => 'La unidad disponible tiene menor capacidad.',
        ]]])
            ->assertUnprocessable()->assertJsonValidationErrors('modifications');
        $this->assertSame($this->group->vehicle_id, $row->fresh()->vehicle_id);
        $this->assertCount(3, $row->fresh()->employees);
        $this->assertDatabaseCount('programming_changes', 1);
    }

    public function test_bulk_shift_change_updates_all_selected_rows_pivots_snapshots_and_history(): void
    {
        $this->seed(ReasonSeeder::class);
        $this->generate();
        $newShift = Shift::create(['name' => 'Turno masivo', 'start_time' => '14:00', 'end_time' => '22:00']);
        $ids = Programming::pluck('id')->all();

        $preview = $this->postJson(route('programming.bulk-modifications.check'), [
            'start_date' => '2026-11-02', 'end_date' => '2026-11-08', 'zone_id' => $this->group->zone_id,
            'type' => 'shift', 'new_shift_id' => $newShift->id, 'ids' => $ids,
            'reason' => 'Necesidad operativa', 'description' => 'Cambio de jornada.',
        ])->assertOk()->assertJsonPath('valid', true);

        $this->postJson(route('programming.bulk-modifications.apply'), [
            'start_date' => '2026-11-02', 'end_date' => '2026-11-08', 'zone_id' => $this->group->zone_id,
            'type' => 'shift', 'new_shift_id' => $newShift->id, 'ids' => $ids,
            'reason' => 'Necesidad operativa', 'description' => 'Cambio de jornada.',
            'validation_token' => $preview->json('validation_token'),
        ])->assertOk()->assertJsonPath('count', 4);

        $this->assertDatabaseCount('programming_changes', 8);
        $this->assertSame(4, Programming::where('shift_id', $newShift->id)->count());
        $this->assertSame(8, DB::table('programming_employees')->where('shift_id', $newShift->id)->count());
        $bulkChanges = DB::table('programming_changes')->where('action', 'Cambio masivo de turno')->get();
        $this->assertCount(4, $bulkChanges);
        $this->assertCount(1, $bulkChanges->map(fn ($change) => json_decode($change->after, true)['bulk_operation_id'])->unique());
    }

    public function test_bulk_preview_discovers_rows_without_applying_or_requiring_ids(): void
    {
        $this->seed(ReasonSeeder::class);
        $this->generate(['start_date' => '2026-11-02', 'end_date' => '2026-11-02', 'days' => [1]]);
        $newShift = Shift::create(['name' => 'Turno vista previa', 'start_time' => '14:00', 'end_time' => '22:00']);
        $row = Programming::firstOrFail();
        $payload = [
            'start_date' => '2026-11-02', 'end_date' => '2026-11-02', 'zone_id' => $this->group->zone_id,
            'type' => 'shift', 'new_shift_id' => $newShift->id, 'reason' => 'Necesidad operativa',
        ];

        $this->postJson(route('programming.bulk-modifications.check'), $payload)
            ->assertOk()
            ->assertJsonPath('valid', true)
            ->assertJsonCount(1, 'ids');

        $this->assertSame($this->group->shift_id, $row->fresh()->shift_id);
        $this->assertDatabaseCount('programming_changes', 1);
    }

    public function test_bulk_helper_change_replaces_only_the_selected_helper(): void
    {
        $this->seed(ReasonSeeder::class);
        $this->generate();
        $newHelper = $this->employee(2);
        $ids = Programming::pluck('id')->all();

        $preview = $this->postJson(route('programming.bulk-modifications.check'), [
            'start_date' => '2026-11-02', 'end_date' => '2026-11-08', 'zone_id' => $this->group->zone_id,
            'type' => 'helper', 'old_employee_id' => $this->helper->id, 'new_employee_id' => $newHelper->id,
            'ids' => $ids, 'reason' => 'Inasistencia',
        ])->assertOk()->assertJsonPath('valid', true);

        $this->postJson(route('programming.bulk-modifications.apply'), [
            'start_date' => '2026-11-02', 'end_date' => '2026-11-08', 'zone_id' => $this->group->zone_id,
            'type' => 'helper', 'old_employee_id' => $this->helper->id, 'new_employee_id' => $newHelper->id,
            'ids' => $ids, 'reason' => 'Inasistencia', 'validation_token' => $preview->json('validation_token'),
        ])->assertOk()->assertJsonPath('count', 4);

        $this->assertSame(0, DB::table('programming_employees')->where('employee_id', $this->helper->id)->count());
        $this->assertSame(4, DB::table('programming_employees')->where('employee_id', $newHelper->id)->where('role', 'helper')->count());
        $this->assertDatabaseCount('programming_changes', 8);
    }

    public function test_bulk_change_revalidates_and_rolls_back_the_whole_batch(): void
    {
        $this->seed(ReasonSeeder::class);
        $this->generate();
        $newDriver = $this->employee(1);
        $ids = Programming::pluck('id')->all();
        $payload = [
            'start_date' => '2026-11-02', 'end_date' => '2026-11-08', 'zone_id' => $this->group->zone_id,
            'type' => 'driver', 'new_driver_id' => $newDriver->id, 'ids' => $ids,
            'reason' => 'Cambio de disponibilidad', 'description' => 'Prueba de atomicidad.',
        ];
        $preview = $this->postJson(route('programming.bulk-modifications.check'), $payload)->assertOk()->assertJsonPath('valid', true);
        Vacation::create(['employee_id' => $newDriver->id, 'year' => 2026, 'start_date' => '2026-11-04', 'end_date' => '2026-11-04', 'scheduled_days' => 1, 'pending_days' => 29, 'status' => 'Aprobada']);

        $this->postJson(route('programming.bulk-modifications.apply'), [...$payload, 'validation_token' => $preview->json('validation_token')])->assertUnprocessable();
        $this->assertSame(0, Programming::where('driver_id', $newDriver->id)->count());
        $this->assertSame(4, DB::table('programming_employees')->where('employee_id', $this->driver->id)->count());
        $this->assertDatabaseCount('programming_changes', 4);
    }

    public function test_bulk_selection_excludes_finalized_annulled_and_soft_deleted_rows(): void
    {
        $this->generate();
        $rows = Programming::orderBy('id')->get();
        $rows[0]->update(['status' => 'Finalizado']);
        $rows[1]->update(['status' => 'Anulado']);
        $rows[2]->delete();

        $this->postJson(route('programming.bulk-modifications.options'), [
            'start_date' => '2026-11-02', 'end_date' => '2026-11-08', 'zone_id' => $this->group->zone_id, 'type' => 'vehicle',
        ])->assertOk()->assertJsonPath('count', 1);
    }

    public function test_bulk_driver_and_vehicle_changes_use_the_existing_role_and_capacity_rules(): void
    {
        $this->seed(ReasonSeeder::class);
        $this->generate();
        $newDriver = $this->employee(1);
        $newVehicle = $this->alternativeVehicle('Vehículo masivo', 'RSU-BULK', 'BUL-001');
        $ids = Programming::pluck('id')->all();
        $driverPayload = [
            'start_date' => '2026-11-02', 'end_date' => '2026-11-08', 'zone_id' => $this->group->zone_id,
            'type' => 'driver', 'new_driver_id' => $newDriver->id, 'ids' => $ids, 'reason' => 'Cambio de disponibilidad',
        ];
        $driverPreview = $this->postJson(route('programming.bulk-modifications.check'), $driverPayload)->assertOk()->assertJsonPath('valid', true);
        $this->postJson(route('programming.bulk-modifications.apply'), [...$driverPayload, 'validation_token' => $driverPreview->json('validation_token')])->assertOk();

        $vehiclePayload = [...$driverPayload, 'type' => 'vehicle', 'new_driver_id' => null, 'new_vehicle_id' => $newVehicle->id, 'reason' => 'Mantenimiento preventivo'];
        $vehiclePreview = $this->postJson(route('programming.bulk-modifications.check'), $vehiclePayload)->assertOk()->assertJsonPath('valid', true);
        $this->postJson(route('programming.bulk-modifications.apply'), [...$vehiclePayload, 'validation_token' => $vehiclePreview->json('validation_token')])->assertOk();

        $this->assertSame(4, Programming::where('driver_id', $newDriver->id)->where('vehicle_id', $newVehicle->id)->count());
        $this->assertSame(4, DB::table('programming_employees')->where('employee_id', $newDriver->id)->where('role', 'driver')->count());
    }

    public function test_bulk_modification_dates_are_inclusive_and_reject_reversed_ranges(): void
    {
        $this->seed(ReasonSeeder::class);
        $this->generate(['start_date' => '2026-11-02', 'end_date' => '2026-11-02', 'days' => [1]]);
        $newShift = Shift::create(['name' => 'Turno fechas', 'start_time' => '14:00', 'end_time' => '22:00']);
        $base = ['zone_id' => $this->group->zone_id, 'type' => 'shift', 'new_shift_id' => $newShift->id, 'ids' => Programming::pluck('id')->all(), 'reason' => 'Necesidad operativa'];

        $this->postJson(route('programming.bulk-modifications.check'), [...$base, 'start_date' => '2026-11-03', 'end_date' => '2026-11-02'])
            ->assertUnprocessable()->assertJsonValidationErrors(['end_date'])->assertJsonFragment(['La fecha final no puede ser anterior a la fecha inicial.']);
        $this->postJson(route('programming.bulk-modifications.check'), [...$base, 'start_date' => '2026-11-02', 'end_date' => '2026-11-02'])
            ->assertOk()->assertJsonPath('valid', true);
        $this->postJson(route('programming.bulk-modifications.check'), [...$base, 'start_date' => '2026-11-02', 'end_date' => '2026-11-03'])
            ->assertOk()->assertJsonPath('valid', true);
    }

    public function test_bulk_driver_selection_uses_employee_id_and_requires_active_existing_employee(): void
    {
        $this->seed(ReasonSeeder::class);
        $this->generate(['start_date' => '2026-11-02', 'end_date' => '2026-11-02', 'days' => [1]]);
        $newDriver = $this->employee(1);
        $payload = ['start_date' => '2026-11-02', 'end_date' => '2026-11-02', 'zone_id' => $this->group->zone_id, 'type' => 'driver', 'new_driver_id' => $newDriver->id, 'ids' => Programming::pluck('id')->all(), 'reason' => 'Cambio de disponibilidad'];

        $options = $this->postJson(route('programming.bulk-modifications.options'), ['start_date' => $payload['start_date'], 'end_date' => $payload['end_date'], 'zone_id' => $payload['zone_id'], 'type' => 'driver'])->assertOk();
        $this->assertSame($newDriver->id, collect($options->json('people'))->firstWhere('id', $newDriver->id)['id']);
        $this->postJson(route('programming.bulk-modifications.check'), $payload)->assertOk()->assertJsonPath('valid', true);

        $newDriver->update(['status' => 'Inactivo']);
        $this->postJson(route('programming.bulk-modifications.check'), $payload)->assertOk()->assertJsonPath('valid', false)->assertJsonFragment(['Seleccione personal activo con el cargo correspondiente.']);
        $this->postJson(route('programming.bulk-modifications.check'), [...$payload, 'new_driver_id' => 999999])
            ->assertUnprocessable()->assertJsonFragment(['El conductor seleccionado no existe.']);
    }

    public function test_bulk_apply_requires_preview_and_date_changes_invalidate_the_token(): void
    {
        $this->seed(ReasonSeeder::class);
        $this->generate(['start_date' => '2026-11-02', 'end_date' => '2026-11-02', 'days' => [1]]);
        $newShift = Shift::create(['name' => 'Turno token', 'start_time' => '14:00', 'end_time' => '22:00']);
        $payload = ['start_date' => '2026-11-02', 'end_date' => '2026-11-02', 'zone_id' => $this->group->zone_id, 'type' => 'shift', 'new_shift_id' => $newShift->id, 'ids' => Programming::pluck('id')->all(), 'reason' => 'Necesidad operativa'];

        $this->postJson(route('programming.bulk-modifications.apply'), $payload)->assertUnprocessable()->assertJsonFragment(['La vista previa expiró o los datos cambiaron. Consulte nuevamente antes de confirmar.']);
        $preview = $this->postJson(route('programming.bulk-modifications.check'), $payload)->assertOk()->assertJsonPath('valid', true);
        $this->postJson(route('programming.bulk-modifications.apply'), [...$payload, 'end_date' => '2026-11-03', 'validation_token' => $preview->json('validation_token')])->assertUnprocessable();
        $this->assertSame($this->group->shift_id, Programming::firstOrFail()->shift_id);
    }

    public function test_rescheduling_creates_a_child_releases_the_origin_and_preserves_its_snapshot(): void
    {
        $this->seed(ReasonSeeder::class);
        $this->generate(['start_date' => '2026-11-02', 'end_date' => '2026-11-02', 'days' => [1]]);
        $origin = Programming::firstOrFail();
        $snapshot = $origin->snapshot;
        $payload = ['destination_date' => '2026-11-04', 'shift_id' => $origin->shift_id, 'vehicle_id' => $origin->vehicle_id,
            'driver_id' => $this->driver->id, 'helpers' => [$this->helper->id], 'reason_id' => Reason::first()->id, 'description' => 'Cambio operativo.'];
        $check = $this->postJson(route('programming.rescheduling.check', $origin), $payload)->assertOk()->assertJsonPath('valid', true);
        $response = $this->postJson(route('programming.rescheduling.store', $origin), [...$payload, 'validation_token' => $check->json('validation_token')])->assertCreated();
        $destination = Programming::findOrFail($response->json('destination_id'));
        $this->assertSame(Programming::STATUS_RESCHEDULED, $origin->fresh()->status);
        $this->assertSame($origin->id, $destination->parent_programming_id);
        $this->assertSame(Programming::STATUS_PROGRAMMED, $destination->status);
        $this->assertSame($snapshot, $origin->fresh()->snapshot);
        $this->assertDatabaseCount('programming_employees', 2);
        $this->assertDatabaseHas('programming_changes', ['programming_id' => $origin->id, 'destination_programming_id' => $destination->id]);
    }

    public function test_rescheduling_supports_a_chain_but_rejects_a_second_direct_child(): void
    {
        $this->seed(ReasonSeeder::class);
        $this->generate(['start_date' => '2026-11-02', 'end_date' => '2026-11-02', 'days' => [1]]);
        $origin = Programming::firstOrFail();
        $payload = ['shift_id' => $origin->shift_id, 'vehicle_id' => $origin->vehicle_id, 'driver_id' => $this->driver->id, 'helpers' => [$this->helper->id], 'reason_id' => Reason::first()->id];
        $check = $this->postJson(route('programming.rescheduling.check', $origin), $payload + ['destination_date' => '2026-11-04'])->assertOk();
        $child = Programming::findOrFail($this->postJson(route('programming.rescheduling.store', $origin), $payload + ['destination_date' => '2026-11-04', 'validation_token' => $check->json('validation_token')])->json('destination_id'));
        $check = $this->postJson(route('programming.rescheduling.check', $child), $payload + ['destination_date' => '2026-11-06'])->assertOk()->assertJsonPath('valid', true);
        $grandchild = Programming::findOrFail($this->postJson(route('programming.rescheduling.store', $child), $payload + ['destination_date' => '2026-11-06', 'validation_token' => $check->json('validation_token')])->json('destination_id'));
        $this->assertSame($child->id, $grandchild->parent_programming_id);
        $this->postJson(route('programming.rescheduling.check', $origin), $payload + ['destination_date' => '2026-11-08'])->assertUnprocessable();
        $this->assertCount(3, $this->getJson(route('programming.related', $grandchild))->json('data'));
    }

    public function test_rescheduling_is_blocked_when_the_origin_has_attendance(): void
    {
        $this->seed(ReasonSeeder::class);
        $this->generate(['start_date' => '2026-11-02', 'end_date' => '2026-11-02', 'days' => [1]]);
        $origin = Programming::firstOrFail();
        Attendance::create(['employee_id' => $this->driver->id, 'shift_id' => $origin->shift_id, 'date' => $origin->date, 'time' => '06:00:00', 'type' => 'Entrada', 'status' => 'Presente', 'origin' => 'Programado']);
        $this->postJson(route('programming.rescheduling.check', $origin), ['destination_date' => '2026-11-04', 'shift_id' => $origin->shift_id, 'vehicle_id' => $origin->vehicle_id, 'driver_id' => $this->driver->id, 'helpers' => [$this->helper->id], 'reason_id' => Reason::first()->id])->assertOk()->assertJsonPath('valid', false);
    }

    public function test_rescheduling_validates_lima_dates_and_catalog_reasons(): void
    {
        $this->seed(ReasonSeeder::class);
        $this->generate(['start_date' => '2026-11-02', 'end_date' => '2026-11-02', 'days' => [1]]);
        $origin = Programming::firstOrFail();
        $base = ['shift_id' => $origin->shift_id, 'vehicle_id' => $origin->vehicle_id, 'driver_id' => $this->driver->id, 'helpers' => [$this->helper->id]];
        foreach (['2026-11-02', '2026-10-29'] as $date) {
            $this->postJson(route('programming.rescheduling.check', $origin), $base + ['destination_date' => $date, 'reason_id' => Reason::first()->id])->assertUnprocessable();
        }
        $this->postJson(route('programming.rescheduling.check', $origin), $base + ['destination_date' => '2026-11-04', 'reason_id' => 999999])
            ->assertUnprocessable()->assertJsonFragment(['El motivo seleccionado no existe.']);
        $this->postJson(route('programming.rescheduling.check', $origin), $base + ['destination_date' => '2026-11-04', 'reason' => Reason::first()->name])
            ->assertOk()->assertJsonPath('valid', true);
    }

    public function test_rescheduling_excludes_only_the_origin_but_rejects_real_employee_conflicts(): void
    {
        $this->seed(ReasonSeeder::class);
        $this->generate(['start_date' => '2026-11-02', 'end_date' => '2026-11-02', 'days' => [1]]);
        $origin = Programming::firstOrFail();
        $conflict = $origin->replicate();
        $conflict->date = '2026-11-04';
        $conflict->group_date_key = null;
        $conflict->vehicle_date_key = null;
        $conflict->save();
        $conflict->employees()->attach($this->driver->id, ['date' => '2026-11-04', 'shift_id' => $origin->shift_id, 'role' => 'driver']);
        $payload = ['destination_date' => '2026-11-04', 'shift_id' => $origin->shift_id, 'vehicle_id' => $origin->vehicle_id, 'driver_id' => $this->driver->id, 'helpers' => [$this->helper->id], 'reason_id' => Reason::first()->id];
        $this->postJson(route('programming.rescheduling.check', $origin), $payload)->assertOk()->assertJsonPath('valid', false)->assertJsonFragment(['resource' => 'employee']);
    }

    public function test_rescheduling_detects_a_real_overnight_conflict_on_the_previous_date(): void
    {
        $this->seed(ReasonSeeder::class);
        $this->generate(['start_date' => '2026-11-02', 'end_date' => '2026-11-02', 'days' => [1]]);
        $origin = Programming::firstOrFail();
        $overnight = Shift::create(['name' => 'Turno nocturno reprogramación', 'start_time' => '22:00', 'end_time' => '02:00']);
        $conflict = $origin->replicate();
        $conflict->date = '2026-11-03';
        $conflict->shift_id = $overnight->id;
        $conflict->group_date_key = null;
        $conflict->vehicle_date_key = null;
        $conflict->save();
        $conflict->employees()->attach($this->helper->id, ['date' => '2026-11-03', 'shift_id' => $overnight->id, 'role' => 'helper']);
        $early = Shift::create(['name' => 'Turno temprano reprogramación', 'start_time' => '01:00', 'end_time' => '04:00']);
        $payload = ['destination_date' => '2026-11-04', 'shift_id' => $early->id, 'vehicle_id' => $origin->vehicle_id, 'driver_id' => $this->driver->id, 'helpers' => [$this->helper->id], 'reason_id' => Reason::first()->id];
        $this->postJson(route('programming.rescheduling.check', $origin), $payload)->assertOk()->assertJsonPath('valid', false)->assertJsonFragment(['resource' => 'employee']);
    }

    public function test_rescheduling_revalidates_a_new_reservation_and_keeps_origin_on_failure(): void
    {
        $this->seed(ReasonSeeder::class);
        $this->generate(['start_date' => '2026-11-02', 'end_date' => '2026-11-02', 'days' => [1]]);
        $origin = Programming::firstOrFail();
        $payload = ['destination_date' => '2026-11-04', 'shift_id' => $origin->shift_id, 'vehicle_id' => $origin->vehicle_id, 'driver_id' => $this->driver->id, 'helpers' => [$this->helper->id], 'reason_id' => Reason::first()->id];
        $check = $this->postJson(route('programming.rescheduling.check', $origin), $payload)->assertOk()->assertJsonPath('valid', true);
        $other = $origin->replicate();
        $other->date = '2026-11-04';
        $other->group_date_key = null;
        $other->vehicle_date_key = null;
        $other->save();
        $this->postJson(route('programming.rescheduling.store', $origin), [...$payload, 'validation_token' => $check->json('validation_token')])->assertUnprocessable();
        $this->assertSame(Programming::STATUS_PROGRAMMED, $origin->fresh()->status);
        $this->assertSame(0, $origin->childProgrammings()->count());
    }

    public function test_dashboard_shows_reprogram_action_only_for_programmed_routes_and_uses_rescheduling_flow(): void
    {
        $this->seed(ReasonSeeder::class);
        $this->generate(['start_date' => '2026-11-02', 'end_date' => '2026-11-02', 'days' => [1]]);
        $origin = Programming::firstOrFail();
        $this->get(route('admin.dashboard', ['fecha' => '2026-11-02']))
            ->assertOk()->assertSee('rsu-btn-reschedule')->assertSee('dashboardReschedulingModal');
        $payload = ['destination_date' => '2026-11-04', 'shift_id' => $origin->shift_id, 'vehicle_id' => $origin->vehicle_id, 'driver_id' => $this->driver->id, 'helpers' => [$this->helper->id], 'reason_id' => Reason::first()->id];
        $check = $this->postJson(route('programming.rescheduling.check', $origin), $payload)->assertOk()->assertJsonPath('valid', true);
        $this->postJson(route('programming.rescheduling.store', $origin), [...$payload, 'validation_token' => $check->json('validation_token')])->assertCreated();
        $this->get(route('admin.dashboard', ['fecha' => '2026-11-02']))->assertOk()->assertSee('Reprogramado');
    }

    public function test_driver_location_discards_only_exact_consecutive_coordinates_and_saves_final_location(): void
    {
        $this->generate(['end_date' => '2026-11-02']);
        $programming = Programming::firstOrFail();
        $programming->forceFill([
            'status' => Programming::STATUS_STARTED,
            'started_at' => now()->subMinute(),
            'started_by' => $this->driver->id,
        ])->save();

        Sanctum::actingAs($this->driver);

        $endpoint = '/api/conductor/programaciones/'.$programming->id.'/ubicacion';
        $origin = ['latitude' => -6.7800000, 'longitude' => -79.8300000, 'accuracy' => 4];

        $this->postJson($endpoint, $origin)
            ->assertCreated()
            ->assertJsonPath('stored', true)
            ->assertJsonPath('duplicate', false);

        // Solo una repetición exacta consecutiva se descarta.
        $this->postJson($endpoint, $origin)
            ->assertOk()
            ->assertJsonPath('stored', false)
            ->assertJsonPath('duplicate', true);

        // Cualquier cambio de coordenadas se guarda, incluso desplazamientos pequeños.
        $this->postJson($endpoint, [
            ...$origin,
            'latitude' => -6.7799900,
        ])->assertCreated()
            ->assertJsonPath('stored', true)
            ->assertJsonPath('duplicate', false);

        $this->postJson($endpoint, [
            ...$origin,
            'latitude' => -6.7799800,
        ])->assertCreated()
            ->assertJsonPath('stored', true)
            ->assertJsonPath('duplicate', false);

        $storedLatitudes = DB::table('programming_locations')
            ->where('programming_id', $programming->id)
            ->orderBy('id')
            ->pluck('latitude')
            ->map(fn ($latitude) => (float) $latitude)
            ->all();

        $this->assertCount(3, $storedLatitudes);
        $this->assertEqualsWithDelta(-6.7800000, $storedLatitudes[0], 0.0000001);
        $this->assertEqualsWithDelta(-6.7799900, $storedLatitudes[1], 0.0000001);
        $this->assertEqualsWithDelta(-6.7799800, $storedLatitudes[2], 0.0000001);

        // Una fila histórica exactamente repetida se oculta en la consulta del recorrido.
        $timestamp = now()->utc()->toDateTimeString();
        DB::table('programming_locations')->insert([
            'programming_id' => $programming->id,
            'employee_id' => $this->driver->id,
            'latitude' => -6.7799800,
            'longitude' => -79.8300000,
            'accuracy' => 4,
            'recorded_at' => $timestamp,
            'created_at' => $timestamp,
            'updated_at' => $timestamp,
        ]);

        $this->getJson('/api/conductor/programaciones/'.$programming->id.'/ubicaciones')
            ->assertOk()
            ->assertJsonPath('data.total_points', 3)
            ->assertJsonCount(3, 'data.locations');

        // El punto final se guarda dentro de la transacción que cierra el recorrido.
        $finalLatitude = -6.7799700;
        $finalLongitude = -79.8300000;
        $this->postJson('/api/conductor/programaciones/'.$programming->id.'/finalizar', [
            'latitude' => $finalLatitude,
            'longitude' => $finalLongitude,
            'accuracy' => 4,
        ])->assertOk()
            ->assertJsonPath('data.route_finished', true)
            ->assertJsonPath('data.final_location_saved', true);

        $this->assertDatabaseHas('programming_locations', [
            'programming_id' => $programming->id,
            'employee_id' => $this->driver->id,
            'latitude' => $finalLatitude,
            'longitude' => $finalLongitude,
        ]);
    }

    public function test_unexpected_bulk_check_error_returns_a_request_id_and_logs_the_exception(): void
    {
        Log::spy();
        $this->mock(ProgrammingService::class, function ($mock) {
            $mock->shouldReceive('routesForBulkPeriod')->once()->andReturn(collect());
            $mock->shouldReceive('inspect')->once()->andThrow(new \RuntimeException('private exception details'));
        });

        $response = $this->postJson(route('programming.bulk.check'), [
            'start_date' => '2026-11-02',
            'end_date' => '2026-11-02',
            'selected_shift_ids' => [$this->group->shift_id],
            'excluded_holidays' => [],
            'groups' => [[
                'staff_group_id' => $this->group->id,
                'vehicle_id' => $this->group->vehicle_id,
                'driver_id' => $this->driver->id,
                'helpers' => [],
            ]],
        ])->assertStatus(500)
            ->assertJsonPath('message', 'Ocurrió un error interno al validar la disponibilidad.')
            ->assertJsonMissing(['message' => 'private exception details']);

        $requestId = $response->json('request_id');
        $this->assertMatchesRegularExpression('/^[0-9a-f-]{36}$/i', $requestId);
        $response->assertHeader('X-Request-ID', $requestId);
        Log::shouldHaveReceived('error')->once()->withArgs(fn ($message, $context) =>
            $message === 'Unexpected exception in programming JSON endpoint'
            && $context['request_id'] === $requestId
            && $context['operation'] === 'programming.bulk.check'
            && $context['endpoint'] === '/admin/programming/bulk/check'
            && $context['exception'] instanceof \RuntimeException
        );
    }

}
