<?php

namespace App\Services\Citizen;

use App\Models\admin\Zone;

class ZoneDetectionService
{
    public function __construct(
        private readonly PolygonContainment $geometry
    ) {
    }

    public function detect(
        float $latitude,
        float $longitude
    ): array {
        PolygonContainment::validateCoordinates(
            $latitude,
            $longitude
        );

        $matches = [];

        $zones = Zone::query()
            ->whereNotNull('perimeter')
            ->orderBy('id')
            ->cursor();

        foreach ($zones as $zone) {
            if ($this->geometry->contains(
                $zone->perimeter,
                $latitude,
                $longitude
            )) {
                $matches[] = $zone;
            }
        }

        $status = match (count($matches)) {
            0 => 'outside',
            1 => 'detected',
            default => 'ambiguous',
        };

        return [
            'status' => $status,
            'matches' => $matches,
        ];
    }
}
