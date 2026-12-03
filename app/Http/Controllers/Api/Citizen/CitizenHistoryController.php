<?php

namespace App\Http\Controllers\Api\Citizen;

use App\Http\Controllers\Controller;
use App\Services\Citizen\CitizenProgrammingService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CitizenHistoryController extends Controller
{
    public function __construct(
        private readonly CitizenProgrammingService $programmings
    ) {}

    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'month' => [
                'sometimes',
                'required',
                'date_format:Y-m',
                'prohibits:from,to',
            ],
            'from' => [
                'required_with:to',
                'date_format:Y-m-d',
            ],
            'to' => [
                'required_with:from',
                'date_format:Y-m-d',
                'after_or_equal:from',
            ],
            'page' => [
                'sometimes',
                'required',
                'integer',
                'between:1,100000',
            ],
            'per_page' => [
                'sometimes',
                'required',
                'integer',
                'between:1,100',
            ],
            'zone_id' => ['prohibited'],
            'citizen_id' => ['prohibited'],
            'status' => ['prohibited'],
        ], [
            'month.date_format' => 'El mes debe tener formato AAAA-MM.',
            'month.prohibits' => 'Selecciona un mes o un intervalo de fechas.',
            'from.required_with' => 'Debes indicar la fecha inicial.',
            'to.required_with' => 'Debes indicar la fecha final.',
            'to.after_or_equal' => 'La fecha final no puede ser anterior a la inicial.',
        ]);

        $citizen = $request->user();

        $zone = $citizen->zone()->first([
            'id',
            'name',
            'perimeter',
        ]);

        if ($zone === null) {
            return $this->zoneRequired();
        }

        $from = $validated['from'] ?? null;
        $to = $validated['to'] ?? null;

        if (isset($validated['month'])) {
            $month = CarbonImmutable::createFromFormat(
                '!Y-m',
                $validated['month'],
                'America/Lima'
            );

            $from = $month->startOfMonth()->toDateString();
            $to = $month->endOfMonth()->toDateString();
        }

        $result = $this->programmings->historyList(
            $zone,
            (int) $citizen->id,
            $from,
            $to,
            (int) ($validated['per_page'] ?? 20),
            (int) ($validated['page'] ?? 1)
        );

        return response()->json(array_merge([
            'success' => true,
            'message' => 'Historial consultado correctamente.',
            'timezone' => 'America/Lima',
        ], $result))
            ->header('Cache-Control', 'private, no-store');
    }

    public function show(
        Request $request,
        string $programming
    ): JsonResponse {
        $validated = $request->validate([
            'route_page' => [
                'sometimes',
                'required',
                'integer',
                'between:1,100000',
            ],
            'zone_id' => ['prohibited'],
            'citizen_id' => ['prohibited'],
        ]);

        $citizen = $request->user();

        $zone = $citizen->zone()->first([
            'id',
            'name',
            'perimeter',
        ]);

        if ($zone === null) {
            return $this->zoneRequired();
        }

        $id = filter_var(
            $programming,
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 1]]
        );

        $result = $id === false
            ? null
            : $this->programmings->historyDetail(
                $zone,
                (int) $citizen->id,
                $id,
                (int) ($validated['route_page'] ?? 1)
            );

        if ($result === null) {
            return response()->json([
                'success' => false,
                'message' => 'No se encontró el servicio finalizado.',
                'code' => 'history_not_found',
            ], 404)
                ->header('Cache-Control', 'private, no-store');
        }

        return response()->json([
            'success' => true,
            'message' => 'Detalle histórico consultado correctamente.',
            'timezone' => 'America/Lima',
            'data' => $result,
        ])
            ->header('Cache-Control', 'private, no-store');
    }

    private function zoneRequired(): JsonResponse
    {
        return response()->json([
            'success' => false,
            'message' => 'Debes confirmar tu zona para consultar el historial.',
            'code' => 'zone_required',
        ], 409)
            ->header('Cache-Control', 'private, no-store');
    }
}
