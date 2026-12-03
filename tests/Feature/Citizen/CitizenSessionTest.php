<?php

namespace Tests\Feature\Citizen;

use App\Models\Citizen;
use App\Models\User;
use App\Models\admin\Employee;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\PersonalAccessToken;
use Tests\TestCase;

class CitizenSessionTest extends TestCase
{
    private const PROFILE = '/api/v1/ciudadano/perfil';
    private const LOGOUT = '/api/v1/ciudadano/logout';

    protected function setUp(): void
    {
        parent::setUp();

        // Comprobar aislamiento antes de modificar tablas.
        $this->assertSame('testing', app()->environment());

        $connection = DB::connection();

        $this->assertSame('sqlite', $connection->getDriverName());
        $this->assertSame(':memory:', $connection->getDatabaseName());

        $this->assertSame(
            'sqlite',
            $connection->getPdo()->getAttribute(\PDO::ATTR_DRIVER_NAME)
        );

        $database = collect(
            $connection->select('PRAGMA database_list')
        )->firstWhere('name', 'main');

        $this->assertNotNull($database);
        $this->assertSame('', $database->file);

        DB::statement('PRAGMA foreign_keys = ON');

        Schema::create('zones', function (Blueprint $table) {
            $table->id();
            $table->string('name');
        });

        Schema::create('users', function (Blueprint $table) {
            $table->id();
        });

        Schema::create('employees', function (Blueprint $table) {
            $table->id();
        });

        $citizens = require database_path(
            'migrations/2026_11_20_000000_create_citizens_table.php'
        );

        $citizens->up();

        $tokens = require database_path(
            'migrations/2026_09_19_232903_create_personal_access_tokens_table.php'
        );

        $tokens->up();
    }

    private function createCitizen(): Citizen
    {
        return Citizen::create([
            'dni' => '12345678',
            'first_name' => 'Ciudadano',
            'last_name' => 'Prueba',
            'email' => 'ciudadano@example.com',
            'password' => 'Password123!',
        ]);
    }

    private function citizenToken(): string
    {
        return $this->createCitizen()->createToken(
            'flutter-citizen',
            ['citizen'],
            now()->addDays(30)
        )->plainTextToken;
    }

    public function test_profile_returns_authenticated_citizen(): void
    {
        $citizen = $this->createCitizen();

        $zoneId = DB::table('zones')->insertGetId([
            'name' => 'Zona de prueba',
        ]);

        $citizen->zone_id = $zoneId;
        $citizen->save();

        $token = $citizen->createToken(
            'flutter-citizen',
            ['citizen']
        )->plainTextToken;

        $this->withToken($token)
            ->getJson(self::PROFILE)
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('citizen.id', $citizen->id)
            ->assertJsonPath('citizen.dni', '12345678')
            ->assertJsonPath('citizen.zone_id', $zoneId)
            ->assertJsonPath('citizen.full_name', 'Ciudadano Prueba')
            ->assertJsonMissingPath('citizen.password');
    }

    public function test_profile_requires_authentication(): void
    {
        $this->getJson(self::PROFILE)
            ->assertUnauthorized();
    }

    public function test_invalid_token_is_rejected(): void
    {
        $this->withToken('invalid-token')
            ->getJson(self::PROFILE)
            ->assertUnauthorized();
    }

    public function test_expired_token_is_rejected(): void
    {
        $token = $this->createCitizen()->createToken(
            'expired-token',
            ['citizen'],
            now()->subMinute()
        )->plainTextToken;

        $this->withToken($token)
            ->getJson(self::PROFILE)
            ->assertUnauthorized();
    }

    public function test_admin_token_cannot_access_citizen_profile(): void
    {
        DB::table('users')->insert(['id' => 1]);

        $user = User::findOrFail(1);

        $token = $user->createToken(
            'admin-token',
            ['*']
        )->plainTextToken;

        $this->withToken($token)
            ->getJson(self::PROFILE)
            ->assertForbidden();
    }

    public function test_employee_token_cannot_access_citizen_profile(): void
    {
        DB::table('employees')->insert(['id' => 1]);

        $employee = Employee::findOrFail(1);

        $token = $employee->createToken(
            'driver-token',
            ['*']
        )->plainTextToken;

        $this->withToken($token)
            ->getJson(self::PROFILE)
            ->assertForbidden();
    }

    public function test_citizen_token_requires_correct_ability(): void
    {
        $token = $this->createCitizen()->createToken(
            'restricted-token',
            []
        )->plainTextToken;

        $this->withToken($token)
            ->getJson(self::PROFILE)
            ->assertForbidden();
    }

    public function test_logout_revokes_only_current_token(): void
    {
        $citizen = $this->createCitizen();

        $current = $citizen->createToken(
            'current-device',
            ['citizen']
        );

        $other = $citizen->createToken(
            'other-device',
            ['citizen']
        );

        $this->withToken($current->plainTextToken)
            ->postJson(self::LOGOUT)
            ->assertOk()
            ->assertJsonPath('success', true);

        $this->assertNull(
            PersonalAccessToken::findToken(
                $current->plainTextToken
            )
        );

        $this->assertNotNull(
            PersonalAccessToken::findToken(
                $other->plainTextToken
            )
        );

        $this->assertDatabaseCount('personal_access_tokens', 1);
        $this->assertDatabaseCount('citizens', 1);
    }

    public function test_logout_requires_authentication(): void
    {
        $this->postJson(self::LOGOUT)
            ->assertUnauthorized();
    }

    public function test_citizen_cannot_access_driver_programming_list(): void
    {
        $this->withToken($this->citizenToken())
            ->getJson('/api/conductor/programaciones')
            ->assertForbidden();
    }

    public function test_citizen_cannot_access_driver_daily_programming(): void
    {
        $this->withToken($this->citizenToken())
            ->getJson('/api/conductor/programaciones/hoy')
            ->assertForbidden();
    }

    public function test_citizen_cannot_access_system_user(): void
    {
        $this->withToken($this->citizenToken())
            ->getJson('/api/user')
            ->assertForbidden();
    }

    public function test_citizen_cannot_access_system_permissions(): void
    {
        $this->withToken($this->citizenToken())
            ->getJson('/api/me/access')
            ->assertForbidden();
    }

    public function test_citizen_cannot_access_driver_detail(): void
    {
        $this->withToken($this->citizenToken())
            ->getJson('/api/conductor/programaciones/1')
            ->assertForbidden();
    }

    public function test_citizen_cannot_start_driver_route(): void
    {
        $this->withToken($this->citizenToken())
            ->postJson('/api/conductor/programaciones/1/iniciar')
            ->assertForbidden();
    }

    public function test_citizen_cannot_finish_driver_route(): void
    {
        $this->withToken($this->citizenToken())
            ->postJson('/api/conductor/programaciones/1/finalizar')
            ->assertForbidden();
    }

    public function test_citizen_cannot_store_driver_location(): void
    {
        $this->withToken($this->citizenToken())
            ->postJson('/api/conductor/programaciones/1/ubicacion', [
                'latitude' => -6.77,
                'longitude' => -79.84,
                'accuracy' => 10,
            ])
            ->assertForbidden();
    }

    public function test_citizen_cannot_access_driver_locations(): void
    {
        $this->withToken($this->citizenToken())
            ->getJson('/api/conductor/programaciones/1/ubicaciones')
            ->assertForbidden();
    }

    public function test_revoked_token_cannot_access_profile(): void
    {
        $token = $this->citizenToken();

        PersonalAccessToken::findToken($token)->delete();

        $this->withToken($token)
            ->getJson(self::PROFILE)
            ->assertUnauthorized();
    }

    private function resetAuthentication(): void
    {
        $this->app['auth']->forgetGuards();
        $this->app['auth']->shouldUse('web');
        $this->flushHeaders();
    }

    public function test_complete_authentication_flow(): void
    {
        // 1. Registrar ciudadano.
        $register = $this->postJson(
            '/api/v1/ciudadano/register',
            [
                'dni' => '12345678',
                'first_name' => 'Ciudadano',
                'last_name' => 'Prueba',
                'email' => 'ciudadano@example.com',
                'password' => 'Password123!',
                'password_confirmation' => 'Password123!',
            ]
        );

        $register->assertCreated();

        $firstToken = $register->json('access_token');
        $citizenId = $register->json('citizen.id');

        $this->assertNotEmpty($firstToken);

        // 2. Consultar perfil.
        $this->resetAuthentication();

        $this->withToken($firstToken)
            ->getJson(self::PROFILE)
            ->assertOk()
            ->assertJsonPath('citizen.id', $citizenId);

        // 3. Cerrar sesion.
        $this->resetAuthentication();

        $this->withToken($firstToken)
            ->postJson(self::LOGOUT)
            ->assertOk();

        // 4. Verificar que el token anterior ya no funciona.
        $this->resetAuthentication();

        $this->withToken($firstToken)
            ->getJson(self::PROFILE)
            ->assertUnauthorized();

        // 5. Iniciar sesion nuevamente.
        $this->resetAuthentication();

        $login = $this->postJson(
            '/api/v1/ciudadano/login',
            [
                'email' => 'ciudadano@example.com',
                'password' => 'Password123!',
            ]
        );

        $login->assertOk();

        $secondToken = $login->json('access_token');

        $this->assertNotEmpty($secondToken);
        $this->assertNotSame($firstToken, $secondToken);

        // 6. Verificar la nueva sesion.
        $this->resetAuthentication();

        $this->withToken($secondToken)
            ->getJson(self::PROFILE)
            ->assertOk()
            ->assertJsonPath('citizen.id', $citizenId);

        $this->assertDatabaseCount('citizens', 1);
        $this->assertDatabaseCount('personal_access_tokens', 1);
    }
}