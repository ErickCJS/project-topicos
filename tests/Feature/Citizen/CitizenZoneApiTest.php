<?php

namespace Tests\Feature\Citizen;

use App\Models\Citizen;
use App\Models\CitizenZoneAssignment;
use App\Models\admin\Zone;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class CitizenZoneApiTest extends TestCase
{
    private const BASE = '/api/v1/ciudadano';

    private Citizen $citizen;
    private Zone $zone1;
    private Zone $zone2;

    protected function setUp(): void
    {
        parent::setUp();

        if (
            ! app()->environment('testing')
            || DB::connection()->getDriverName() !== 'sqlite'
            || DB::connection()->getDatabaseName() !== ':memory:'
        ) {
            throw new \RuntimeException(
                'Tests require an isolated SQLite memory database.'
            );
        }

        Schema::create('districts', function (Blueprint $table) {
            $table->id();
            $table->string('name');
        });

        Schema::create(
            'personal_access_tokens',
            function (Blueprint $table) {
                $table->id();
                $table->morphs('tokenable');
                $table->string('name');
                $table->string('token', 64)->unique();
                $table->text('abilities')->nullable();
                $table->timestamp('last_used_at')->nullable();
                $table->timestamp('expires_at')->nullable();
                $table->timestamps();
            }
        );

        $migrations = [
            '2026_10_23_213000_create_zones_table.php',
            '2026_11_20_000000_create_citizens_table.php',
            '2026_11_20_100000_create_citizen_zone_assignments_table.php',
            '2026_11_20_110000_enforce_active_citizen_zone_assignment.php',
            '2026_12_03_091301_modify_citizen_zone_assignments_for_manual.php',
        ];

        foreach ($migrations as $file) {
            $migration = require database_path('migrations/'.$file);
            $migration->up();
        }

        $district = DB::table('districts')->insertGetId([
            'name' => 'Distrito de prueba',
        ]);

        $this->zone1 = $this->createZone(
            $district, 'Sector 01', -79.85, -79.835
        );

        $this->zone2 = $this->createZone(
            $district, 'Sector 02', -79.835, -79.82
        );

        $this->citizen = Citizen::create([
            'dni' => '00000001',
            'first_name' => 'Ciudadano',
            'last_name' => 'Prueba',
            'email' => 'citizen@example.com',
            'password' => 'Password123',
        ]);
    }

    private function createZone(
        int $district,
        string $name,
        float $west,
        float $east
    ): Zone {
        return Zone::create([
            'name' => $name,
            'district_id' => $district,
            'perimeter' => [
                'type' => 'Polygon',
                'coordinates' => [[
                    [$west, -6.75],
                    [$east, -6.75],
                    [$east, -6.745],
                    [$west, -6.745],
                    [$west, -6.75],
                ]],
            ],
        ]);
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

    private function gps(
        float $longitude = -79.8425,
        float $latitude = -6.7475,
        float $accuracy = 12.5
    ): array {
        return [
            'latitude' => $latitude,
            'longitude' => $longitude,
            'accuracy' => $accuracy,
        ];
    }

    private function confirmation(
        int $zoneId,
        ?int $expectedZoneId = null,
        float $longitude = -79.8425
    ): array {
        return array_merge($this->gps($longitude), [
            'zone_id' => $zoneId,
            'expected_zone_id' => $expectedZoneId,
        ]);
    }

    public function test_all_zone_endpoints_require_authentication(): void
    {
        $this->getJson(self::BASE.'/zonas')
            ->assertUnauthorized();

        $this->getJson(self::BASE.'/zona')
            ->assertUnauthorized();

        $this->postJson(self::BASE.'/zonas/detectar', $this->gps())
            ->assertUnauthorized();

        $this->postJson(
            self::BASE.'/zonas/confirmar',
            $this->confirmation($this->zone1->id)
        )->assertUnauthorized();
    }

    public function test_token_requires_citizen_ability(): void
    {
        $this->authenticate(['other']);

        $this->getJson(self::BASE.'/zonas')
            ->assertForbidden();
    }

    public function test_available_zones_exclude_invalid_perimeters(): void
    {
        $this->authenticate();

        Zone::create([
            'name' => 'Sin perimetro',
            'district_id' => $this->zone1->district_id,
        ]);

        Zone::create([
            'name' => 'Perimetro invalido',
            'district_id' => $this->zone1->district_id,
            'perimeter' => [
                'type' => 'Polygon',
                'coordinates' => [],
            ],
        ]);

        $this->getJson(self::BASE.'/zonas')
            ->assertOk()
            ->assertJsonCount(2, 'zones')
            ->assertJsonPath('zones.0.id', $this->zone1->id)
            ->assertJsonPath('zones.0.perimeter.type', 'Polygon');
    }

    public function test_current_zone_is_null_before_assignment(): void
    {
        $this->authenticate();

        $this->getJson(self::BASE.'/zona')
            ->assertOk()
            ->assertJsonPath('zone', null)
            ->assertJsonPath('assignment', null);
    }

    public function test_gps_detects_a_zone_without_saving(): void
    {
        $this->authenticate();

        $this->postJson(
            self::BASE.'/zonas/detectar',
            $this->gps()
        )->assertOk()
            ->assertJsonPath('status', 'detected')
            ->assertJsonPath('zone.id', $this->zone1->id)
            ->assertJsonPath('can_confirm', true)
            ->assertJsonCount(1, 'matches');

        $this->assertDatabaseCount('citizen_zone_assignments', 0);
        $this->assertNull($this->citizen->refresh()->zone_id);
    }

    public function test_location_outside_coverage(): void
    {
        $this->authenticate();

        $this->postJson(
            self::BASE.'/zonas/detectar',
            $this->gps(-79.90)
        )->assertOk()
            ->assertJsonPath('status', 'outside')
            ->assertJsonPath('can_confirm', false)
            ->assertJsonPath('zone', null)
            ->assertJsonCount(0, 'matches');
    }

    public function test_shared_boundary_is_ambiguous(): void
    {
        $this->authenticate();

        $this->postJson(
            self::BASE.'/zonas/detectar',
            $this->gps(-79.835)
        )->assertOk()
            ->assertJsonPath('status', 'ambiguous')
            ->assertJsonPath('can_confirm', false)
            ->assertJsonCount(2, 'matches');
    }

    public function test_invalid_gps_is_rejected(): void
    {
        $this->authenticate();

        $this->postJson(
            self::BASE.'/zonas/detectar',
            $this->gps(200, 100, 51)
        )->assertUnprocessable()
            ->assertJsonValidationErrors([
                'latitude',
                'longitude',
                'accuracy',
            ]);

        $this->postJson(
            self::BASE.'/zonas/detectar',
            $this->gps(accuracy: 0)
        )->assertUnprocessable()
            ->assertJsonValidationErrors('accuracy');
    }

    public function test_first_assignment_updates_citizen_and_history(): void
    {
        $this->authenticate();

        $this->postJson(
            self::BASE.'/zonas/confirmar',
            $this->confirmation($this->zone1->id)
        )->assertOk()
            ->assertJsonPath('status', 'assigned')
            ->assertJsonPath('zone_id', $this->zone1->id);

        $this->assertDatabaseCount('citizen_zone_assignments', 1);

        $this->assertSame(
            $this->zone1->id,
            $this->citizen->refresh()->zone_id
        );

        $this->assertTrue(
            $this->citizen->activeZoneAssignment->isActive()
        );

        $this->app['auth']->forgetGuards();

        $this->getJson(self::BASE.'/zona')
            ->assertOk()
            ->assertJsonPath('zone.id', $this->zone1->id)
            ->assertJsonPath(
                'assignment.zone_id',
                $this->zone1->id
            );

        $this->app['auth']->forgetGuards();

        $this->getJson(self::BASE.'/perfil')
            ->assertOk()
            ->assertJsonPath(
                'citizen.zone_id',
                $this->zone1->id
            );
    }

    public function test_confirming_same_zone_does_not_duplicate_history(): void
    {
        $this->authenticate();

        $this->postJson(
            self::BASE.'/zonas/confirmar',
            $this->confirmation($this->zone1->id)
        )->assertOk();

        $this->postJson(
            self::BASE.'/zonas/confirmar',
            $this->confirmation(
                $this->zone1->id,
                $this->zone1->id
            )
        )->assertOk()
            ->assertJsonPath('status', 'unchanged');

        $this->assertDatabaseCount('citizen_zone_assignments', 1);
    }

    public function test_zone_change_preserves_previous_assignment(): void
    {
        $this->authenticate();

        $this->postJson(
            self::BASE.'/zonas/confirmar',
            $this->confirmation($this->zone1->id)
        )->assertOk();

        $previous = $this->citizen
            ->activeZoneAssignment()
            ->firstOrFail();

        $this->postJson(
            self::BASE.'/zonas/confirmar',
            $this->confirmation(
                $this->zone2->id,
                $this->zone1->id,
                -79.8275
            )
        )->assertOk()
            ->assertJsonPath('status', 'changed')
            ->assertJsonPath('zone_id', $this->zone2->id);

        $this->assertDatabaseCount('citizen_zone_assignments', 2);

        $this->assertNotNull(
            $previous->refresh()->ended_at
        );

        $this->assertSame(
            1,
            CitizenZoneAssignment::active()->count()
        );

        $this->assertSame(
            $this->zone2->id,
            $this->citizen->refresh()->zone_id
        );
    }

    public function test_stale_confirmation_is_rejected(): void
    {
        $this->authenticate();

        $this->postJson(
            self::BASE.'/zonas/confirmar',
            $this->confirmation($this->zone1->id)
        )->assertOk();

        $this->postJson(
            self::BASE.'/zonas/confirmar',
            $this->confirmation(
                $this->zone2->id,
                null,
                -79.8275
            )
        )->assertConflict()
            ->assertJsonPath('code', 'zone_changed');

        $this->assertDatabaseCount('citizen_zone_assignments', 1);
    }

    public function test_selected_zone_must_match_gps(): void
    {
        $this->authenticate();

        $this->postJson(
            self::BASE.'/zonas/confirmar',
            $this->confirmation($this->zone2->id)
        )->assertConflict()
            ->assertJsonPath('code', 'zone_mismatch');

        $this->assertDatabaseCount('citizen_zone_assignments', 0);
        $this->assertNull($this->citizen->refresh()->zone_id);
    }

    public function test_outside_and_ambiguous_locations_cannot_be_confirmed(): void
    {
        $this->authenticate();

        $this->postJson(
            self::BASE.'/zonas/confirmar',
            $this->confirmation(
                $this->zone1->id,
                null,
                -79.90
            )
        )->assertConflict()
            ->assertJsonPath('code', 'outside');

        $this->postJson(
            self::BASE.'/zonas/confirmar',
            $this->confirmation(
                $this->zone1->id,
                null,
                -79.835
            )
        )->assertConflict()
            ->assertJsonPath('code', 'ambiguous');

        $this->assertDatabaseCount('citizen_zone_assignments', 0);
    }

    public function test_confirmation_requires_expected_zone_and_valid_accuracy(): void
    {
        $this->authenticate();

        $payload = array_merge($this->gps(accuracy: 60), [
            'zone_id' => $this->zone1->id,
        ]);

        $this->postJson(
            self::BASE.'/zonas/confirmar',
            $payload
        )->assertUnprocessable()
            ->assertJsonValidationErrors([
                'expected_zone_id',
                'accuracy',
            ]);

        $this->assertDatabaseCount('citizen_zone_assignments', 0);
    }
    public function test_manual_assignment_works_without_gps_coordinates(): void
    {
        $this->authenticate();

        $this->postJson(self::BASE.'/zonas/asignar-manual', [
            'zone_id' => $this->zone1->id,
            'expected_zone_id' => null,
        ])->assertOk()
            ->assertJsonPath('status', 'assigned')
            ->assertJsonPath('zone_id', $this->zone1->id)
            ->assertJsonPath('assignment.latitude', null)
            ->assertJsonPath('assignment.longitude', null)
            ->assertJsonPath('assignment.accuracy', null)
            ->assertJsonPath('assignment.assignment_method', 'manual');

        $this->assertDatabaseHas('citizen_zone_assignments', [
            'citizen_id' => $this->citizen->id,
            'zone_id' => $this->zone1->id,
            'latitude' => null,
            'longitude' => null,
            'accuracy' => null,
            'assignment_method' => 'manual',
            'ended_at' => null,
        ]);

        $this->assertSame(
            $this->zone1->id,
            $this->citizen->refresh()->zone_id
        );
    }

    public function test_manual_assignment_can_change_zone_and_preserve_history(): void
    {
        $this->authenticate();

        $this->postJson(
            self::BASE.'/zonas/confirmar',
            $this->confirmation($this->zone1->id)
        )->assertOk();

        $previous = $this->citizen
            ->activeZoneAssignment()
            ->firstOrFail();

        $this->postJson(self::BASE.'/zonas/asignar-manual', [
            'zone_id' => $this->zone2->id,
            'expected_zone_id' => $this->zone1->id,
        ])->assertOk()
            ->assertJsonPath('status', 'changed')
            ->assertJsonPath('zone_id', $this->zone2->id)
            ->assertJsonPath('assignment.assignment_method', 'manual');

        $this->assertNotNull($previous->refresh()->ended_at);

        $this->assertDatabaseCount('citizen_zone_assignments', 2);

        $this->assertSame(
            $this->zone2->id,
            $this->citizen->refresh()->zone_id
        );

        $this->assertSame(1, CitizenZoneAssignment::active()->count());
    }

    public function test_manual_assignment_rejects_zone_without_valid_perimeter(): void
    {
        $this->authenticate();

        $invalidZone = Zone::create([
            'name' => 'Zona sin cobertura',
            'district_id' => $this->zone1->district_id,
            'perimeter' => null,
        ]);

        $this->postJson(self::BASE.'/zonas/asignar-manual', [
            'zone_id' => $invalidZone->id,
            'expected_zone_id' => null,
        ])->assertConflict()
            ->assertJsonPath('code', 'zone_unavailable');

        $this->assertDatabaseCount('citizen_zone_assignments', 0);
        $this->assertNull($this->citizen->refresh()->zone_id);
    }

    public function test_manual_assignment_does_not_duplicate_same_zone(): void
    {
        $this->authenticate();

        $payload = [
            'zone_id' => $this->zone1->id,
            'expected_zone_id' => null,
        ];

        $this->postJson(
            self::BASE.'/zonas/asignar-manual',
            $payload
        )->assertOk()->assertJsonPath('status', 'assigned');

        $this->postJson(self::BASE.'/zonas/asignar-manual', [
            'zone_id' => $this->zone1->id,
            'expected_zone_id' => $this->zone1->id,
        ])->assertOk()
            ->assertJsonPath('status', 'unchanged');

        $this->assertDatabaseCount('citizen_zone_assignments', 1);
    }

    public function test_manual_assignment_rejects_stale_expected_zone(): void
    {
        $this->authenticate();

        $this->postJson(self::BASE.'/zonas/asignar-manual', [
            'zone_id' => $this->zone1->id,
            'expected_zone_id' => $this->zone2->id,
        ])->assertConflict()
            ->assertJsonPath('code', 'zone_changed');

        $this->assertDatabaseCount('citizen_zone_assignments', 0);
    }

    public function test_manual_assignment_requires_authentication(): void
    {
        $this->postJson(self::BASE.'/zonas/asignar-manual', [
            'zone_id' => $this->zone1->id,
            'expected_zone_id' => null,
        ])->assertUnauthorized();
    }

}
