<?php

namespace Tests\Feature\Citizen;

use App\Models\Citizen;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\PersonalAccessToken;
use Tests\TestCase;

class CitizenRegisterTest extends TestCase
{
    private const URL = '/api/v1/ciudadano/register';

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

    private function data(array $overrides = []): array
    {
        return array_replace([
            'dni' => '12345678',
            'first_name' => 'Ciudadano',
            'last_name' => 'Prueba',
            'email' => 'ciudadano@example.com',
            'password' => 'Password123!',
            'password_confirmation' => 'Password123!',
        ], $overrides);
    }

    public function test_citizen_can_register(): void
    {
        $response = $this->postJson(
            self::URL,
            $this->data()
        );

        $response->assertCreated()
            ->assertJsonPath('success', true)
            ->assertJsonPath('token_type', 'Bearer')
            ->assertJsonPath('citizen.dni', '12345678')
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

        $citizen = Citizen::firstOrFail();

        $this->assertTrue(
            Hash::check('Password123!', $citizen->password)
        );

        $token = PersonalAccessToken::findToken(
            $response->json('access_token')
        );

        $this->assertNotNull($token);
        $this->assertInstanceOf(Citizen::class, $token->tokenable);
        $this->assertEquals($citizen->id, $token->tokenable_id);
        $this->assertSame(['citizen'], $token->abilities);
        $this->assertTrue($token->expires_at->isFuture());

        $this->assertDatabaseCount('citizens', 1);
        $this->assertDatabaseCount('personal_access_tokens', 1);
    }

    public function test_required_fields_are_validated(): void
    {
        $this->postJson(self::URL, [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors([
                'dni',
                'first_name',
                'last_name',
                'email',
                'password',
            ]);

        $this->assertDatabaseCount('citizens', 0);
        $this->assertDatabaseCount('personal_access_tokens', 0);
    }

    public function test_invalid_dni_is_rejected(): void
    {
        $this->postJson(self::URL, $this->data([
            'dni' => '1234567A',
        ]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('dni');
    }

    public function test_duplicate_dni_is_rejected(): void
    {
        $this->postJson(self::URL, $this->data())
            ->assertCreated();

        $this->postJson(self::URL, $this->data([
            'email' => 'otro@example.com',
        ]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('dni');

        $this->assertDatabaseCount('citizens', 1);
    }

    public function test_duplicate_email_is_rejected(): void
    {
        $this->postJson(self::URL, $this->data())
            ->assertCreated();

        $this->postJson(self::URL, $this->data([
            'dni' => '87654321',
            'email' => 'CIUDADANO@example.com',
        ]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('email');

        $this->assertDatabaseCount('citizens', 1);
    }

    public function test_password_confirmation_must_match(): void
    {
        $this->postJson(self::URL, $this->data([
            'password_confirmation' => 'Different123!',
        ]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('password');
    }

    public function test_zone_cannot_be_assigned_during_registration(): void
    {
        $zoneId = DB::table('zones')->insertGetId([
            'name' => 'Zona de prueba',
        ]);

        $this->postJson(self::URL, $this->data([
            'zone_id' => $zoneId,
        ]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('zone_id');

        $this->assertDatabaseCount('citizens', 0);
    }

    public function test_password_byte_limit_is_validated(): void
    {
        $password = str_repeat('á', 40);

        $this->postJson(self::URL, $this->data([
            'password' => $password,
            'password_confirmation' => $password,
        ]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('password');

        $this->assertDatabaseCount('citizens', 0);
    }
}