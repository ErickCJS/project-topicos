<?php

namespace App\Services\Citizen;

use App\Models\Citizen;
use App\Models\admin\Zone;
use Illuminate\Support\Facades\DB;

class CitizenZoneAssignmentService
{
    public function __construct(
        private readonly ZoneDetectionService $detection,
        private readonly PolygonContainment $geometry
    ) {
    }

    public function confirm(
        int $citizenId,
        int $zoneId,
        ?int $expectedZoneId,
        float $latitude,
        float $longitude,
        float $accuracy
    ): array {
        return DB::transaction(function () use (
            $citizenId,
            $zoneId,
            $expectedZoneId,
            $latitude,
            $longitude,
            $accuracy
        ) {
            $citizen = Citizen::query()
                ->lockForUpdate()
                ->findOrFail($citizenId);

            $currentZoneId = $citizen->zone_id === null
                ? null
                : (int) $citizen->zone_id;

            if ($currentZoneId !== $expectedZoneId) {
                return [
                    'status' => 'conflict',
                    'code' => 'zone_changed',
                    'zone_id' => $currentZoneId,
                ];
            }

            $active = $citizen->activeZoneAssignment()
                ->lockForUpdate()
                ->first();

            if (
                $active !== null
                && (int) $active->zone_id !== $currentZoneId
            ) {
                return [
                    'status' => 'conflict',
                    'code' => 'inconsistent_assignment',
                    'zone_id' => $currentZoneId,
                ];
            }

            $latitude = round($latitude, 7);
            $longitude = round($longitude, 7);
            $accuracy = max(0.01, round($accuracy, 2));

            $result = $this->detection->detect(
                $latitude,
                $longitude
            );

            if ($result['status'] !== 'detected') {
                return [
                    'status' => 'conflict',
                    'code' => $result['status'],
                    'zone_id' => $currentZoneId,
                ];
            }

            $zone = $result['matches'][0];

            if ((int) $zone->id !== $zoneId) {
                return [
                    'status' => 'conflict',
                    'code' => 'zone_mismatch',
                    'zone_id' => $currentZoneId,
                ];
            }

            if (
                $active !== null
                && (int) $active->zone_id === $zoneId
            ) {
                return [
                    'status' => 'unchanged',
                    'zone' => $zone,
                    'assignment' => $active,
                ];
            }

            $now = now();

            if ($active !== null) {
                $active->ended_at = $now;
                $active->save();
            }

            $assignment = $citizen->zoneAssignments()->create([
                'zone_id' => $zoneId,
                'latitude' => $latitude,
                'longitude' => $longitude,
                'accuracy' => $accuracy,
                'assignment_method' => 'gps',
                'assigned_at' => $now,
                'ended_at' => null,
            ]);

            $citizen->zone()->associate($zone);
            $citizen->save();

            return [
                'status' => $currentZoneId !== null
                    && $currentZoneId !== $zoneId
                        ? 'changed'
                        : 'assigned',
                'zone' => $zone,
                'assignment' => $assignment,
            ];
        }, 3);
    }

    public function assignManually(
        int $citizenId,
        int $zoneId,
        ?int $expectedZoneId
    ): array {
        return DB::transaction(function () use (
            $citizenId,
            $zoneId,
            $expectedZoneId
        ) {
            $citizen = Citizen::query()
                ->lockForUpdate()
                ->findOrFail($citizenId);

            $currentZoneId = $citizen->zone_id === null
                ? null
                : (int) $citizen->zone_id;

            if ($currentZoneId !== $expectedZoneId) {
                return [
                    'status' => 'conflict',
                    'code' => 'zone_changed',
                    'zone_id' => $currentZoneId,
                ];
            }

            $active = $citizen->activeZoneAssignment()
                ->lockForUpdate()
                ->first();

            if (
                $active !== null
                && (int) $active->zone_id !== $currentZoneId
            ) {
                return [
                    'status' => 'conflict',
                    'code' => 'inconsistent_assignment',
                    'zone_id' => $currentZoneId,
                ];
            }

            $zone = Zone::query()
                ->whereKey($zoneId)
                ->whereNotNull('perimeter')
                ->lockForUpdate()
                ->first();

            if (
                $zone === null
                || !$this->geometry->isValid($zone->perimeter)
            ) {
                return [
                    'status' => 'conflict',
                    'code' => 'zone_unavailable',
                    'zone_id' => $currentZoneId,
                ];
            }

            if (
                $active !== null
                && (int) $active->zone_id === $zoneId
            ) {
                return [
                    'status' => 'unchanged',
                    'zone' => $zone,
                    'assignment' => $active,
                ];
            }

            $now = now();

            if ($active !== null) {
                $active->ended_at = $now;
                $active->save();
            }

            $assignment = $citizen->zoneAssignments()->create([
                'zone_id' => $zoneId,
                'latitude' => null,
                'longitude' => null,
                'accuracy' => null,
                'assignment_method' => 'manual',
                'assigned_at' => $now,
                'ended_at' => null,
            ]);

            $citizen->zone()->associate($zone);
            $citizen->save();

            return [
                'status' => $currentZoneId !== null
                    && $currentZoneId !== $zoneId
                        ? 'changed'
                        : 'assigned',
                'zone' => $zone,
                'assignment' => $assignment,
            ];
        }, 3);
    }
}