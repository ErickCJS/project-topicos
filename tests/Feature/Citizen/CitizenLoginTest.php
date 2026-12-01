<?php

namespace Tests\Feature\Citizen;

use App\Models\Citizen;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\PersonalAccessToken;
use Tests\TestCase;

class CitizenLoginTest extends TestCase
{
    private const URL = '/api/v1/ciudadano/login';

    protected function setUp(): void
    {
        parent::setUp();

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

    private function credentials(array $overrides = []): array
    {
        return array_replace([
            'email' => 'ciudadano@example.com',
            'password' => 'Password123!',
        ], $overrides);
    }

    public function test_citizen_can_login(): void
    {
        $citizen = $this->createCitizen();

        $response = $this->postJson(
            self::URL,
            $this->credentials()
        );

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('token_type', 'Bearer')
            ->assertJsonPath('citizen.id', $citizen->id)
            ->assertJsonPath('citizen.zone_id', null)
            ->assertJsonStructure([
                'access_token',
                'citizen' => [
                    'id',
                    'dni',
                    'first_name',
                    'last_name',
                    'full_name',
                    'email',
                    'zone_id',
                ],
            ])
            ->assertJsonMissingPath('citizen.password');

        $token = PersonalAccessToken::findToken(
            $response->json('access_token')
        );

        $this->assertNotNull($token);
        $this->assertInstanceOf(Citizen::class, $token->tokenable);
        $this->assertEquals($citizen->id, $token->tokenable_id);
        $this->assertSame(['citizen'], $token->abilities);
        $this->assertTrue($token->expires_at->isFuture());

        $this->assertDatabaseCount('personal_access_tokens', 1);
    }

    public function test_login_returns_assigned_zone(): void
    {
        $citizen = $this->createCitizen();

        $zoneId = DB::table('zones')->insertGetId([
            'name' => 'Zona de prueba',
        ]);

        $citizen->zone_id = $zoneId;
        $citizen->save();

        $this->postJson(self::URL, $this->credentials())
            ->assertOk()
            ->assertJsonPath('citizen.zone_id', $zoneId);
    }

    public function test_incorrect_password_is_rejected(): void
    {
        $this->createCitizen();

        $this->postJson(self::URL, $this->credentials([
            'password' => 'Incorrecta123!',
        ]))
            ->assertUnauthorized()
            ->assertJsonPath('success', false);

        $this->assertDatabaseCount('personal_access_tokens', 0);
    }

    public function test_unknown_email_is_rejected(): void
    {
        $this->postJson(self::URL, $this->credentials([
            'email' => 'desconocido@example.com',
        ]))
            ->assertUnauthorized()
            ->assertJsonPath('success', false)
            ->assertJsonPath(
                'message',
                'Correo electrónico o contraseña incorrectos.'
            );

        $this->assertDatabaseCount('personal_access_tokens', 0);
    }

    public function test_required_credentials_are_validated(): void
    {
        $this->postJson(self::URL, [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors([
                'email',
                'password',
            ]);
    }

    public function test_email_is_normalized(): void
    {
        $this->createCitizen();

        $this->postJson(self::URL, $this->credentials([
            'email' => ' CIUDADANO@EXAMPLE.COM ',
        ]))
            ->assertOk()
            ->assertJsonPath(
                'citizen.email',
                'ciudadano@example.com'
            );
    }

    public function test_login_preserves_other_device_tokens(): void
    {
        $citizen = $this->createCitizen();

        $previousToken = $citizen->createToken(
            'previous-device',
            ['citizen']
        );

        $this->postJson(self::URL, $this->credentials())
            ->assertOk();

        $this->assertNotNull(
            PersonalAccessToken::findToken(
                $previousToken->plainTextToken
            )
        );

        $this->assertDatabaseCount('personal_access_tokens', 2);
    }

    public function test_login_attempts_are_rate_limited(): void
    {
        $this->createCitizen();

        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->postJson(self::URL, $this->credentials([
                'password' => 'Incorrecta123!',
            ]))->assertUnauthorized();
        }

        $this->postJson(self::URL, $this->credentials())
            ->assertStatus(429);

        $this->assertDatabaseCount('personal_access_tokens', 0);
    }
}