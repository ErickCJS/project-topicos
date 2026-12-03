<?php

namespace App\Http\Controllers\Api\Citizen;

use App\Http\Controllers\Controller;
use App\Services\Citizen\CitizenProgrammingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CitizenTrackingController extends Controller
{
    public function __construct(
        private readonly CitizenProgrammingService $programmings
    ) {}

    public function show(
        Request $request,
        string $programming
    ): JsonResponse {
        $citizen = $request->user();

        $zone = $citizen->zone()->first([
            'id',
            'name',
            'perimeter',
        ]);

        if ($zone === null) {
            return response()->json([
                'success' => false,
                'message' => 'Debes confirmar tu zona antes de consultar el seguimiento.',
                'code' => 'zone_required',
            ], 409);
        }

        $id = filter_var(
            $programming,
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 1]]
        );

        $tracking = $id === false
            ? null
            : $this->programmings->tracking($zone, $id);

        if ($tracking === null) {
            return response()->json([
                'success' => false,
                'message' => 'No se encontró la programación solicitada.',
                'code' => 'programming_not_found',
            ], 404);
        }

        return response()->json([
            'success' => true,
            'message' => 'Seguimiento obtenido correctamente.',
            'timezone' => 'America/Lima',
            'data' => $tracking,
        ])->header('Cache-Control', 'private, no-store');
    }
}
