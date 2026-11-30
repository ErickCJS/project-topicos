<?php

namespace Tests\Feature\Citizen;

use App\Models\Citizen;
use App\Models\admin\Zone;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class CitizenPersistenceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Verificar el aislamiento antes de modificar tablas.
        $this->assertSame('testing', app()->environment());

        $connection = DB::connection();

        $this->assertSame(
            'sqlite',
            $connection->getDriverName()
        );

        $this->assertSame(
            ':memory:',
            $connection->getDatabaseName()
        );

        $this->assertSame(
            'sqlite',
            $connection->getPdo()->getAttribute(
                \PDO::ATTR_DRIVER_NAME
            )
        );

        $database = collect(
            $connection->select('PRAGMA database_list')
        )->firstWhere('name', 'main');

        $this->assertNotNull($database);
        $this->assertSame('', $database->file);

        DB::statement('PRAGMA foreign_keys = ON');

        // Tabla minima de zonas, exclusiva para estas pruebas.
        Schema::create('zones', function (Blueprint $table) {
            $table->id();
            $table->string('name');
        });

        $migration = require database_path(
            'migrations/2026_11_20_000000_create_citizens_table.php'
        );

        $migration->up();
    }

    private function citizenData(array $overrides = []): array
    {
        return array_replace([
            'dni' => '12345678',
            'first_name' => 'Ciudadano',
            'last_name' => 'Prueba',
            'email' => 'ciudadano@example.com',
            'password' => 'Password123!',
        ], $overrides);
    }

    public function test_citizen_can_be_created_without_zone(): void
    {
        $citizen = Citizen::create($this->citizenData());

        $this->assertDatabaseHas('citizens', [
            'dni' => '12345678',
            'email' => 'ciudadano@example.com',
            'zone_id' => null,
        ]);

        $this->assertNull($citizen->zone_id);

        $this->assertTrue(
            Hash::check('Password123!', $citizen->password)
        );

        $this->assertNotSame(
            'Password123!',
            $citizen->password
        );

        $this->assertArrayNotHasKey(
            'password',
            $citizen->toArray()
        );
    }

    public function test_citizen_can_be_associated_with_zone(): void
    {
        $zoneId = DB::table('zones')->insertGetId([
            'name' => 'Zona de prueba',
        ]);

        $zone = Zone::findOrFail($zoneId);

        $citizen = Citizen::create($this->citizenData());

        $citizen->zone()->associate($zone);
        $citizen->save();

        $this->assertEquals(
            $zoneId,
            $citizen->fresh()->zone->id
        );

        // Eliminar la zona debe dejar zone_id en null.
        DB::table('zones')->where('id', $zoneId)->delete();

        $this->assertNull($citizen->fresh()->zone_id);
    }

    public function test_duplicate_dni_is_rejected(): void
    {
        Citizen::create($this->citizenData());

        $this->expectException(QueryException::class);

        Citizen::create($this->citizenData([
            'email' => 'otro@example.com',
        ]));
    }

    public function test_duplicate_email_is_rejected(): void
    {
        Citizen::create($this->citizenData());

        $this->expectException(QueryException::class);

        Citizen::create($this->citizenData([
            'dni' => '87654321',
        ]));
    }
}