<?php

namespace App\Http\Controllers\Api\Citizen;

use App\Http\Controllers\Controller;
use App\Models\Citizen;
use App\Models\CitizenRating;
use App\Services\Citizen\CitizenProgrammingService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class CitizenRatingController extends Controller
{
    public function __construct(
        private readonly CitizenProgrammingService $programmings
    ) {}

    public function show(
        Request $request,
        string $programming
    ): JsonResponse {
        return $this->handle($request, $programming);
    }

    public function store(
        Request $request,
        string $programming
    ): JsonResponse {
        $validated = $request->validate([
            'stars' => ['required', 'integer', 'between:1,5'],
            'comment' => ['nullable', 'string', 'max:500'],
            'citizen_id' => ['prohibited'],
            'programming_id' => ['prohibited'],
            'zone_id' => ['prohibited'],
        ], [
            'stars.required' => 'Selecciona una calificación.',
            'stars.integer' => 'La calificación debe ser un número entero.',
            'stars.between' => 'La calificación debe ser de 1 a 5 estrellas.',
            'comment.string' => 'El comentario debe ser un texto.',
            'comment.max' => 'El comentario no puede superar los 500 caracteres.',
        ]);

        try {
            return $this->handle(
                $request,
                $programming,
                $validated
            );
        } catch (UniqueConstraintViolationException $exception) {
            return $this->failure(
                'Este servicio ya fue calificado.',
                'rating_already_exists',
                409
            );
        }
    }

    private function handle(
        Request $request,
        string $programming,
        ?array $validated = null
    ): JsonResponse {
        $id = filter_var(
            $programming,
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 1]]
        );

        if ($id === false) {
            return $this->notFound();
        }

        return DB::transaction(function () use (
            $request,
            $id,
            $validated
        ) {
            $citizen = Citizen::query()
                ->whereKey($request->user()->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            $zone = $citizen->zone()->first([
                'id',
                'name',
                'perimeter',
            ]);

            if ($zone === null) {
                return $this->failure(
                    'Debes confirmar tu zona antes de calificar un servicio.',
                    'zone_required',
                    409
                );
            }

            $target = $this->programmings->ratingTarget(
                $zone,
                $id
            );

            if ($target === null) {
                return $this->notFound();
            }

            $rating = CitizenRating::query()
                ->where('citizen_id', $citizen->id)
                ->where('programming_id', $id)
                ->first();

            $finished = $target['route_finished'];

            if ($validated === null) {
                return $this->success(
                    $target,
                    $rating,
                    $finished && $rating === null
                );
            }

            if (!$finished) {
                return $this->failure(
                    'Solo puedes calificar un servicio finalizado.',
                    'programming_not_finished',
                    409
                );
            }

            if ($rating !== null) {
                return $this->failure(
                    'Este servicio ya fue calificado.',
                    'rating_already_exists',
                    409
                );
            }

            $comment = isset($validated['comment'])
                ? trim($validated['comment'])
                : null;

            $rating = CitizenRating::create([
                'citizen_id' => $citizen->id,
                'programming_id' => $id,
                'stars' => (int) $validated['stars'],
                'comment' => $comment === '' ? null : $comment,
            ]);

            return $this->success(
                $target,
                $rating,
                false,
                201
            );
        }, 3);
    }

    private function success(
        array $programming,
        ?CitizenRating $rating,
        bool $canRate,
        int $httpStatus = 200
    ): JsonResponse {
        return response()->json([
            'success' => true,
            'message' => $httpStatus === 201
                ? 'Gracias por calificar el servicio.'
                : 'Calificación consultada correctamente.',
            'timezone' => 'America/Lima',
            'data' => [
                'programming_id' => $programming['id'],
                'zone_id' => $programming['zone_id'],
                'zone' => $programming['zone'],
                'date' => $programming['date'],
                'shift' => $programming['shift'],
                'hours' => $programming['hours'],
                'vehicle' => $programming['vehicle'],
                'plate' => $programming['plate'],
                'status' => $programming['status'],
                'route_started' => $programming['route_started'],
                'route_finished' => $programming['route_finished'],
                'started_at' => $programming['started_at'],
                'finished_at' => $programming['finished_at'],
                'can_rate' => $canRate,
                'already_rated' => $rating !== null,
                'rating' => $rating === null ? null : [
                    'id' => (int) $rating->id,
                    'stars' => (int) $rating->stars,
                    'comment' => $rating->comment,
                    'created_at' => $rating->created_at
                        ->timezone('America/Lima')
                        ->toIso8601String(),
                ],
            ],
        ], $httpStatus)
            ->header('Cache-Control', 'private, no-store');
    }

    private function notFound(): JsonResponse
    {
        return $this->failure(
            'No se encontró la programación solicitada.',
            'programming_not_found',
            404
        );
    }

    private function failure(
        string $message,
        string $code,
        int $status
    ): JsonResponse {
        return response()->json([
            'success' => false,
            'message' => $message,
            'code' => $code,
        ], $status)
            ->header('Cache-Control', 'private, no-store');
    }
}
