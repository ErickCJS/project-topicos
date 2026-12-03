<?php

namespace App\Http\Controllers\Api\Citizen;

use App\Http\Controllers\Controller;
use App\Http\Requests\Citizen\CitizenProgrammingRequest;
use App\Services\Citizen\CitizenProgrammingService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;

class CitizenProgrammingController extends Controller
{
    private const TIMEZONE = 'America/Lima';

    public function __construct(
        private readonly CitizenProgrammingService $programmings
    ) {
    }

    public function index(
        CitizenProgrammingRequest $request
    ): JsonResponse {
        $data = $request->validated();

        $today = CarbonImmutable::today(self::TIMEZONE);

        if (isset($data['month'])) {
            $month = CarbonImmutable::createFromFormat(
                '!Y-m',
                $data['month'],
                self::TIMEZONE
            );

            $from = $month->startOfMonth()->toDateString();
            $to = $month->endOfMonth()->toDateString();

        } elseif (isset($data['from'], $data['to'])) {
            $from = $data['from'];
            $to = $data['to'];

        } else {
            $from = $today->startOfMonth()->toDateString();
            $to = $today->endOfMonth()->toDateString();
        }

        return $this->respond(
            $request,
            $from,
            $to,
            $data['status'] ?? null
        );
    }

    public function today(
        CitizenProgrammingRequest $request
    ): JsonResponse {
        $today = CarbonImmutable::today(
            self::TIMEZONE
        )->toDateString();

        return $this->respond(
            $request,
            $today,
            $today,
            null
        );
    }

    private function respond(
        CitizenProgrammingRequest $request,
        string $from,
        string $to,
        ?string $status
    ): JsonResponse {
        $citizen = $request->user();

        $zone = $citizen->zone()->first(['id', 'name']);

        if ($zone === null) {
            return response()->json([
                'success' => false,
                'message' => 'Debes confirmar tu zona antes de consultar las programaciones.',
                'code' => 'zone_required',
            ], 409);
        }

        $data = $request->validated();

        $result = $this->programmings->paginate(
            $zone,
            $from,
            $to,
            $status,
            (int) ($data['per_page'] ?? 50),
            (int) ($data['page'] ?? 1)
        );

        return response()->json([
            'success' => true,

            'message' => $result->total() > 0
                ? 'Programaciones obtenidas correctamente.'
                : 'No hay programaciones para las fechas seleccionadas.',

            'zone' => [
                'id' => (int) $zone->id,
                'name' => $zone->name,
            ],

            'today' => CarbonImmutable::today(
                self::TIMEZONE
            )->toDateString(),

            'timezone' => self::TIMEZONE,

            'filters' => [
                'from' => $from,
                'to' => $to,
                'status' => $status,
            ],

            'has_programming' => $result->total() > 0,

            'total' => $result->total(),

            'data' => $result->items(),

            'pagination' => [
                'current_page' => $result->currentPage(),
                'last_page' => $result->lastPage(),
                'per_page' => $result->perPage(),
                'total' => $result->total(),
                'has_more_pages' => $result->hasMorePages(),
            ],
        ]);
    }

    public function show(
        \Illuminate\Http\Request $request,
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
                'message' => 'Debes confirmar tu zona antes de consultar las programaciones.',
                'code' => 'zone_required',
            ], 409);
        }

        $id = filter_var(
            $programming,
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 1]]
        );

        $detail = $id === false
            ? null
            : $this->programmings->detail($zone, $id);

        if ($detail === null) {
            return response()->json([
                'success' => false,
                'message' => 'No se encontró la programación solicitada.',
                'code' => 'programming_not_found',
            ], 404);
        }

        return response()->json([
            'success' => true,
            'message' => 'Detalle de programación obtenido correctamente.',
            'timezone' => self::TIMEZONE,
            'data' => $detail,
        ]);
    }
}
