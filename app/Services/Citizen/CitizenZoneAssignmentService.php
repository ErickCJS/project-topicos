<?php

namespace App\Services\Citizen;

use App\Models\Citizen;
use Illuminate\Support\Facades\DB;

class CitizenZoneAssignmentService
{
    public function __construct(
        private readonly ZoneDetectionService $detection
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

            // Use the same precision as the database.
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
