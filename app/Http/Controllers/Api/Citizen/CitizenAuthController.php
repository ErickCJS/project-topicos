<?php

namespace App\Http\Controllers\Api\Citizen;

use App\Http\Controllers\Controller;
use App\Http\Requests\Citizen\RegisterCitizenRequest;
use App\Http\Requests\Citizen\LoginCitizenRequest;
use App\Models\Citizen;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

class CitizenAuthController extends Controller
{
    public function register(RegisterCitizenRequest $request): JsonResponse
    {
        $data = $request->validated();

        try {
            [$citizen, $token] = DB::transaction(function () use ($data) {
                $citizen = Citizen::create([
                    'dni' => $data['dni'],
                    'first_name' => $data['first_name'],
                    'last_name' => $data['last_name'],
                    'email' => $data['email'],
                    'password' => Hash::make($data['password']),
                ]);

                $token = $this->generateToken($citizen);

                return [$citizen->refresh(), $token];
            });
        } catch (UniqueConstraintViolationException $exception) {
            return response()->json([
                'success' => false,
                'message' => 'El DNI o correo ya se encuentra registrado.',
            ], 422);
        }

        return $this->authenticatedResponse(
            $citizen,
            $token,
            'Registro realizado correctamente.',
            201
        );
    }

    public function login(LoginCitizenRequest $request): JsonResponse
    {
        $data = $request->validated();

        $citizen = Citizen::query()
            ->where('email', $data['email'])
            ->first();

        if (!$citizen) {
            // Reduce diferencias de tiempo entre credenciales invalidas.
            Hash::make($data['password']);

            return $this->invalidCredentials();
        }

        if (!Hash::check($data['password'], $citizen->password)) {
            return $this->invalidCredentials();
        }

        $token = $this->generateToken($citizen);

        return $this->authenticatedResponse(
            $citizen,
            $token,
            'Inicio de sesión exitoso.',
            200
        );
    }

    public function profile(Request $request): JsonResponse
    {
        return response()->json([
            'success' => true,
            'message' => 'Perfil obtenido correctamente.',
            'citizen' => $this->citizenData($request->user()),
        ], 200);
    }

    public function logout(Request $request): JsonResponse
    {
        $request->user()->currentAccessToken()->delete();

        return response()->json([
            'success' => true,
            'message' => 'Sesión cerrada correctamente.',
        ], 200);
    }

    private function citizenData(Citizen $citizen): array
    {
        return [
            'id' => $citizen->id,
            'dni' => $citizen->dni,
            'first_name' => $citizen->first_name,
            'last_name' => $citizen->last_name,
            'full_name' => $citizen->first_name . ' ' . $citizen->last_name,
            'email' => $citizen->email,
            'zone_id' => $citizen->zone_id,
        ];
    }

    private function generateToken(Citizen $citizen): string
    {
        return $citizen->createToken(
            'flutter-citizen',
            ['citizen'],
            now()->addDays(30)
        )->plainTextToken;
    }

    private function invalidCredentials(): JsonResponse
    {
        return response()->json([
            'success' => false,
            'message' => 'Correo electrónico o contraseña incorrectos.',
        ], 401);
    }

    private function authenticatedResponse(
        Citizen $citizen,
        string $token,
        string $message,
        int $status
    ): JsonResponse {
        return response()->json([
            'success' => true,
            'message' => $message,
            'token_type' => 'Bearer',
            'access_token' => $token,
            'citizen' => $this->citizenData($citizen),
        ], $status);
    }
}