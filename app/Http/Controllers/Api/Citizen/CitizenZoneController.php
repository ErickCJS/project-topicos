<?php

namespace App\Http\Controllers\Api\Citizen;

use App\Http\Controllers\Controller;
use App\Http\Requests\Citizen\DetectCitizenZoneRequest;
use App\Models\admin\Zone;
use App\Models\Citizen;
use App\Services\Citizen\PolygonContainment;
use App\Services\Citizen\ZoneDetectionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CitizenZoneController extends Controller
{
    public function __construct(
        private readonly PolygonContainment $geometry,
        private readonly ZoneDetectionService $detection
    ) {
    }

    public function index(): JsonResponse
    {
        $zones = Zone::query()
            ->whereNotNull('perimeter')
            ->orderBy('name')
            ->orderBy('id')
            ->get()
            ->filter(
                fn (Zone $zone) =>
                    $this->geometry->isValid($zone->perimeter)
            )
            ->map(
                fn (Zone $zone) => $this->zoneData($zone)
            )
            ->values();

        return response()->json([
            'success' => true,
            'message' => 'Zonas disponibles.',
            'zones' => $zones,
        ]);
    }

    public function current(Request $request): JsonResponse
    {
        /** @var Citizen $citizen */
        $citizen = $request->user();

        $citizen->load([
            'zone',
            'activeZoneAssignment',
        ]);

        $assignment = $citizen->activeZoneAssignment;

        return response()->json([
            'success' => true,
            'message' => $citizen->zone
                ? 'Zona actual del ciudadano.'
                : 'Todavía no tienes una zona asignada.',
            'zone' => $citizen->zone
                ? $this->zoneData($citizen->zone)
                : null,
            'assignment' => $assignment ? [
                'id' => $assignment->id,
                'zone_id' => $assignment->zone_id,
                'latitude' => $assignment->latitude === null ? null : (float) $assignment->latitude,
                'longitude' => $assignment->longitude === null ? null : (float) $assignment->longitude,
                'accuracy' => $assignment->accuracy === null ? null : (float) $assignment->accuracy,
                'assignment_method' => $assignment->assignment_method,
                'assigned_at' => $assignment->assigned_at->toISOString(),
            ] : null,
        ]);
    }

    public function detect(
        DetectCitizenZoneRequest $request
    ): JsonResponse {
        $data = $request->validated();

        $latitude = (float) $data['latitude'];
        $longitude = (float) $data['longitude'];
        $accuracy = (float) $data['accuracy'];

        $result = $this->detection->detect(
            $latitude,
            $longitude
        );

        $status = $result['status'];

        $message = match ($status) {
            'detected' => 'Encontramos tu zona de recolección.',
            'outside' => 'Tu ubicación está fuera de las zonas de cobertura.',
            'ambiguous' => 'No pudimos determinar una zona única. Intenta obtener tu ubicación nuevamente.',
        };

        $matches = array_map(
            fn (Zone $zone) => $this->zoneData($zone),
            $result['matches']
        );

        return response()->json([
            'success' => true,
            'message' => $message,
            'status' => $status,
            'location' => [
                'latitude' => $latitude,
                'longitude' => $longitude,
                'accuracy' => $accuracy,
            ],
            'zone' => $status === 'detected'
                ? $matches[0]
                : null,
            'matches' => $matches,
            'can_confirm' => $status === 'detected',
        ]);
    }

    public function confirm(
        \App\Http\Requests\Citizen\ConfirmCitizenZoneRequest $request,
        \App\Services\Citizen\CitizenZoneAssignmentService $assignments
    ): JsonResponse {
        $data = $request->validated();

        $result = $assignments->confirm(
            (int) $request->user()->id,
            (int) $data['zone_id'],
            $data['expected_zone_id'] === null
                ? null
                : (int) $data['expected_zone_id'],
            (float) $data['latitude'],
            (float) $data['longitude'],
            (float) $data['accuracy']
        );

        if ($result['status'] === 'conflict') {
            $message = match ($result['code']) {
                'zone_changed' => 'Tu zona cambió. Actualiza tu información.',
                'outside' => 'Tu ubicación está fuera de las zonas de cobertura.',
                'ambiguous' => 'No se pudo determinar una zona única.',
                'zone_mismatch' => 'La zona seleccionada no coincide con tu ubicación.',
                'inconsistent_assignment' => 'No se pudo verificar tu asignación actual.',
                default => 'No se pudo confirmar la zona.',
            };

            return response()->json([
                'success' => false,
                'message' => $message,
                'code' => $result['code'],
                'zone_id' => $result['zone_id'],
            ], 409);
        }

        $zone = $result['zone'];
        $assignment = $result['assignment'];

        $message = match ($result['status']) {
            'assigned' => 'Tu zona fue asignada correctamente.',
            'changed' => 'Tu zona fue actualizada correctamente.',
            'unchanged' => 'Ya perteneces a esta zona.',
        };

        return response()->json([
            'success' => true,
            'message' => $message,
            'status' => $result['status'],
            'zone_id' => $zone->id,
            'zone' => $this->zoneData($zone),
            'assignment' => [
                'id' => $assignment->id,
                'zone_id' => $assignment->zone_id,
                'latitude' => $assignment->latitude === null ? null : (float) $assignment->latitude,
                'longitude' => $assignment->longitude === null ? null : (float) $assignment->longitude,
                'accuracy' => $assignment->accuracy === null ? null : (float) $assignment->accuracy,
                'assignment_method' => $assignment->assignment_method,
                'assigned_at' => $assignment->assigned_at->toISOString(),
            ],
        ]);
    }

    public function assignManually(
        \App\Http\Requests\Citizen\AssignCitizenZoneManuallyRequest $request,
        \App\Services\Citizen\CitizenZoneAssignmentService $assignments
    ): JsonResponse {
        $data = $request->validated();

        $result = $assignments->assignManually(
            (int) $request->user()->id,
            (int) $data['zone_id'],
            $data['expected_zone_id'] === null
                ? null
                : (int) $data['expected_zone_id']
        );

        if ($result['status'] === 'conflict') {
            $message = match ($result['code']) {
                'zone_changed' => 'Tu zona cambió. Actualiza tu información.',
                'inconsistent_assignment' => 'No se pudo verificar tu asignación actual.',
                'zone_unavailable' => 'La zona seleccionada no está disponible.',
                default => 'No se pudo asignar la zona.',
            };

            return response()->json([
                'success' => false,
                'message' => $message,
                'code' => $result['code'],
                'zone_id' => $result['zone_id'],
            ], 409);
        }

        $zone = $result['zone'];
        $assignment = $result['assignment'];

        $message = match ($result['status']) {
            'assigned' => 'Tu zona fue asignada correctamente.',
            'changed' => 'Tu zona fue actualizada correctamente.',
            'unchanged' => 'Ya perteneces a esta zona.',
        };

        return response()->json([
            'success' => true,
            'message' => $message,
            'status' => $result['status'],
            'zone_id' => $zone->id,
            'zone' => $this->zoneData($zone),
            'assignment' => [
                'id' => $assignment->id,
                'zone_id' => $assignment->zone_id,
                'latitude' => $assignment->latitude === null ? null : (float) $assignment->latitude,
                'longitude' => $assignment->longitude === null ? null : (float) $assignment->longitude,
                'accuracy' => $assignment->accuracy === null ? null : (float) $assignment->accuracy,
                'assignment_method' => $assignment->assignment_method,
                'assigned_at' => $assignment->assigned_at->toISOString(),
            ],
        ]);
    }
    private function zoneData(Zone $zone): array
    {
        return [
            'id' => $zone->id,
            'name' => $zone->name,
            'description' => $zone->description,
            'district_id' => $zone->district_id,
            'perimeter' => $this->geometry->isValid($zone->perimeter)
                ? $zone->perimeter
                : null,
        ];
    }
}
