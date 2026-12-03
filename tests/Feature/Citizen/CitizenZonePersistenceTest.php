<?php

namespace Tests\Feature\Citizen;

use App\Models\Citizen;
use App\Models\CitizenZoneAssignment;
use App\Models\admin\Zone;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class CitizenZonePersistenceTest extends TestCase
{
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
    }

    private function createCitizen(int $number = 1): Citizen
    {
        return Citizen::create([
            'dni' => str_pad((string) $number, 8, '0', STR_PAD_LEFT),
            'first_name' => 'Ciudadano',
            'last_name' => 'Prueba',
            'email' => "citizen{$number}@example.com",
            'password' => 'Password123',
        ]);
    }

    private function createZone(string $name): Zone
    {
        $districtId = DB::table('districts')->insertGetId([
            'name' => 'Distrito de prueba',
        ]);

        return Zone::create([
            'name' => $name,
            'district_id' => $districtId,
            'perimeter' => [
                'type' => 'Polygon',
                'coordinates' => [[
                    [-79.85, -6.75],
                    [-79.835, -6.75],
                    [-79.835, -6.745],
                    [-79.85, -6.745],
                    [-79.85, -6.75],
                ]],
            ],
        ]);
    }

    private function createAssignment(
        Citizen $citizen,
        Zone $zone
    ): CitizenZoneAssignment {
        return $citizen->zoneAssignments()->create([
            'zone_id' => $zone->id,
            'latitude' => -6.7475,
            'longitude' => -79.8425,
            'accuracy' => 10.25,
            'assigned_at' => now(),
            'ended_at' => null,
        ]);
    }

    public function test_citizen_can_have_an_active_assignment(): void
    {
        $citizen = $this->createCitizen();
        $zone = $this->createZone('Sector 01');

        $assignment = $this->createAssignment($citizen, $zone);

        $citizen->zone()->associate($zone);
        $citizen->save();

        $citizen->refresh();

        $this->assertTrue($assignment->isActive());
        $this->assertSame($citizen->id, $assignment->citizen->id);
        $this->assertSame($zone->id, $assignment->zone->id);
        $this->assertSame($zone->id, $citizen->zone->id);
        $this->assertSame(
            $assignment->id,
            $citizen->activeZoneAssignment->id
        );
        $this->assertCount(1, $citizen->zoneAssignments);
    }

    public function test_citizen_cannot_have_two_active_assignments(): void
    {
        $citizen = $this->createCitizen();

        $zone1 = $this->createZone('Sector 01');
        $zone2 = $this->createZone('Sector 02');

        $this->createAssignment($citizen, $zone1);

        $this->expectException(QueryException::class);

        $this->createAssignment($citizen, $zone2);
    }

    public function test_assignment_history_can_be_preserved(): void
    {
        $citizen = $this->createCitizen();

        $zone1 = $this->createZone('Sector 01');
        $zone2 = $this->createZone('Sector 02');

        $previous = $this->createAssignment($citizen, $zone1);

$previous->update([
    'ended_at' => now(),
]);

$previous->refresh();

// 1. Comprobar que ended_at se guardó realmente.
$endedAt = DB::table('citizen_zone_assignments')
    ->where('id', $previous->id)
    ->value('ended_at');

$this->assertNotNull(
    $endedAt,
    'ERROR: La asignación anterior no se cerró.'
);

// 2. Comprobar que ya no existen asignaciones activas.
$activeCount = DB::table('citizen_zone_assignments')
    ->where('citizen_id', $citizen->id)
    ->whereNull('ended_at')
    ->count();

$this->assertSame(
    0,
    $activeCount,
    'ERROR: Todavía existe una asignación activa.'
);

// 3. Inspeccionar las restricciones UNIQUE de SQLite.
$uniqueIndexes = array_values(array_filter(
    DB::select("PRAGMA index_list('citizen_zone_assignments')"),
    fn ($index) => (int) $index->unique === 1
));

$this->assertCount(
    1,
    $uniqueIndexes,
    'Índices UNIQUE encontrados: '.json_encode($uniqueIndexes)
);

$this->assertSame(
    'citizen_zone_assignments_active_citizen_unique',
    $uniqueIndexes[0]->name
);

$this->assertSame(
    1,
    (int) $uniqueIndexes[0]->partial,
    'El indice UNIQUE debe ser parcial.'
);
// 4. Intentar crear la nueva asignación.
$current = $this->createAssignment($citizen, $zone2);

$previous->refresh();

$citizen->zone()->associate($zone2);
        $citizen->save();
        $citizen->refresh();

        $this->assertFalse($previous->refresh()->isActive());
        $this->assertTrue($current->isActive());

        $this->assertCount(2, $citizen->zoneAssignments);
        $this->assertSame($zone2->id, $citizen->zone_id);

        $this->assertSame(
            $current->id,
            $citizen->activeZoneAssignment->id
        );

        $this->assertSame(
            1,
            $citizen->zoneAssignments()->active()->count()
        );
    }

    public function test_different_citizens_can_have_active_assignments(): void
    {
        $citizen1 = $this->createCitizen(1);
        $citizen2 = $this->createCitizen(2);

        $zone = $this->createZone('Sector 01');

        $this->createAssignment($citizen1, $zone);
        $this->createAssignment($citizen2, $zone);

        $this->assertSame(
            2,
            CitizenZoneAssignment::active()->count()
        );
    }

    public function test_assignment_migrations_can_be_rolled_back(): void
    {
        $constraint = require database_path(
            'migrations/2026_11_20_110000_enforce_active_citizen_zone_assignment.php'
        );

        $table = require database_path(
            'migrations/2026_11_20_100000_create_citizen_zone_assignments_table.php'
        );

        $constraint->down();
        $table->down();

        $this->assertFalse(
            Schema::hasTable('citizen_zone_assignments')
        );

        $this->assertTrue(Schema::hasTable('citizens'));
        $this->assertTrue(Schema::hasTable('zones'));
    }
}
