<?php

namespace App\Services\Citizen;

use InvalidArgumentException;

class PolygonContainment
{
    private const EPSILON = 0.000000001;

    public static function validateCoordinates(
        float $latitude,
        float $longitude
    ): void {
        if (
            ! is_finite($latitude)
            || ! is_finite($longitude)
            || $latitude < -90
            || $latitude > 90
            || $longitude < -180
            || $longitude > 180
        ) {
            throw new InvalidArgumentException(
                'Invalid geographic coordinates.'
            );
        }
    }

    public function contains(
        mixed $polygon,
        float $latitude,
        float $longitude
    ): bool {
        self::validateCoordinates($latitude, $longitude);

        $ring = $this->validatedRing($polygon);

        if ($ring === null) {
            return false;
        }

        $point = [$longitude, $latitude];
        $inside = false;
        $count = count($ring);

        for ($i = 0; $i < $count; $i++) {
            $a = $ring[$i];
            $b = $ring[($i + 1) % $count];

            if ($this->pointOnSegment($point, $a, $b)) {
                return true;
            }

            if (($a[1] > $latitude) !== ($b[1] > $latitude)) {
                $intersection = $a[0]
                    + ($latitude - $a[1])
                    * ($b[0] - $a[0])
                    / ($b[1] - $a[1]);

                if ($longitude < $intersection) {
                    $inside = ! $inside;
                }
            }
        }

        return $inside;
    }

    public function isValid(mixed $polygon): bool
    {
        return $this->validatedRing($polygon) !== null;
    }

    private function validatedRing(mixed $polygon): ?array
    {
        if (
            ! is_array($polygon)
            || ($polygon['type'] ?? null) !== 'Polygon'
        ) {
            return null;
        }

        $rings = $polygon['coordinates'] ?? null;

        if (
            ! is_array($rings)
            || ! array_is_list($rings)
            || count($rings) !== 1
            || ! is_array($rings[0])
            || ! array_is_list($rings[0])
            || count($rings[0]) < 4
        ) {
            return null;
        }

        $ring = [];

        foreach ($rings[0] as $coordinate) {
            if (
                ! is_array($coordinate)
                || ! array_is_list($coordinate)
                || count($coordinate) !== 2
                || ! is_numeric($coordinate[0])
                || ! is_numeric($coordinate[1])
            ) {
                return null;
            }

            $longitude = (float) $coordinate[0];
            $latitude = (float) $coordinate[1];

            try {
                self::validateCoordinates($latitude, $longitude);
            } catch (InvalidArgumentException) {
                return null;
            }

            $ring[] = [$longitude, $latitude];
        }

        $first = $ring[0];
        $last = array_pop($ring);

        if (
            abs($first[0] - $last[0]) > self::EPSILON
            || abs($first[1] - $last[1]) > self::EPSILON
        ) {
            return null;
        }

        $count = count($ring);
        $area = 0.0;

        for ($i = 0; $i < $count; $i++) {
            $a = $ring[$i];
            $b = $ring[($i + 1) % $count];
            $c = $ring[($i + 2) % $count];

            if (
                hypot($b[0] - $a[0], $b[1] - $a[1])
                    <= self::EPSILON
                || abs($b[0] - $a[0]) > 180
            ) {
                return null;
            }

            if (
                $this->pointOnSegment($a, $b, $c)
                || $this->pointOnSegment($c, $a, $b)
            ) {
                return null;
            }

            $area += ($a[0] - $first[0])
                * ($b[1] - $first[1])
                - ($b[0] - $first[0])
                * ($a[1] - $first[1]);
        }

        if (abs($area) <= self::EPSILON ** 2) {
            return null;
        }

        for ($i = 0; $i < $count; $i++) {
            for ($j = $i + 1; $j < $count; $j++) {
                if (
                    $j === $i + 1
                    || ($i === 0 && $j === $count - 1)
                ) {
                    continue;
                }

                if ($this->segmentsIntersect(
                    $ring[$i],
                    $ring[($i + 1) % $count],
                    $ring[$j],
                    $ring[($j + 1) % $count]
                )) {
                    return null;
                }
            }
        }

        return $ring;
    }

    private function orientation(
        array $a,
        array $b,
        array $point
    ): int {
        $dx = $b[0] - $a[0];
        $dy = $b[1] - $a[1];

        $cross = $dx * ($point[1] - $a[1])
            - $dy * ($point[0] - $a[0]);

        $tolerance = self::EPSILON
            * max(hypot($dx, $dy), self::EPSILON);

        if (abs($cross) <= $tolerance) {
            return 0;
        }

        return $cross > 0 ? 1 : -1;
    }

    private function pointOnSegment(
        array $point,
        array $a,
        array $b
    ): bool {
        return $this->orientation($a, $b, $point) === 0
            && $point[0] >= min($a[0], $b[0]) - self::EPSILON
            && $point[0] <= max($a[0], $b[0]) + self::EPSILON
            && $point[1] >= min($a[1], $b[1]) - self::EPSILON
            && $point[1] <= max($a[1], $b[1]) + self::EPSILON;
    }

    private function segmentsIntersect(
        array $a,
        array $b,
        array $c,
        array $d
    ): bool {
        $o1 = $this->orientation($a, $b, $c);
        $o2 = $this->orientation($a, $b, $d);
        $o3 = $this->orientation($c, $d, $a);
        $o4 = $this->orientation($c, $d, $b);

        return ($o1 * $o2 < 0 && $o3 * $o4 < 0)
            || ($o1 === 0 && $this->pointOnSegment($c, $a, $b))
            || ($o2 === 0 && $this->pointOnSegment($d, $a, $b))
            || ($o3 === 0 && $this->pointOnSegment($a, $c, $d))
            || ($o4 === 0 && $this->pointOnSegment($b, $c, $d));
    }
}
