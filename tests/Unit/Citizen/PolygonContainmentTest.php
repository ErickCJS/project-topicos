<?php

namespace Tests\Unit\Citizen;

use App\Services\Citizen\PolygonContainment;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

class PolygonContainmentTest extends TestCase
{
    private function polygon(): array
    {
        return [
            'type' => 'Polygon',
            'coordinates' => [[
                [-79.85, -6.75],
                [-79.835, -6.75],
                [-79.835, -6.745],
                [-79.85, -6.745],
                [-79.85, -6.75],
            ]],
        ];
    }

    public function test_point_inside_polygon(): void
    {
        $this->assertTrue(
            (new PolygonContainment())->contains(
                $this->polygon(), -6.7475, -79.8425
            )
        );
    }

    public function test_point_outside_polygon(): void
    {
        $this->assertFalse(
            (new PolygonContainment())->contains(
                $this->polygon(), -6.76, -79.86
            )
        );
    }

    public function test_point_on_polygon_boundary(): void
    {
        $this->assertTrue(
            (new PolygonContainment())->contains(
                $this->polygon(), -6.7475, -79.835
            )
        );
    }

    public function test_point_on_polygon_vertex(): void
    {
        $this->assertTrue(
            (new PolygonContainment())->contains(
                $this->polygon(), -6.75, -79.85
            )
        );
    }

    public function test_concave_polygon(): void
    {
        $polygon = [
            'type' => 'Polygon',
            'coordinates' => [[
                [0, 0], [4, 0], [4, 1],
                [1, 1], [1, 4], [0, 4], [0, 0],
            ]],
        ];

        $geometry = new PolygonContainment();

        $this->assertTrue(
            $geometry->contains($polygon, 0.5, 3)
        );

        $this->assertFalse(
            $geometry->contains($polygon, 3, 3)
        );
    }

    public function test_reversed_polygon_orientation(): void
    {
        $polygon = $this->polygon();

        $polygon['coordinates'][0] = array_reverse(
            $polygon['coordinates'][0]
        );

        $this->assertTrue(
            (new PolygonContainment())->contains(
                $polygon, -6.7475, -79.8425
            )
        );
    }

    public function test_invalid_perimeters_are_rejected(): void
    {
        $geometry = new PolygonContainment();

        $invalid = [
            null,
            [],
            ['type' => 'MultiPolygon', 'coordinates' => []],
            [
                'type' => 'Polygon',
                'coordinates' => [[[0, 0], [1, 0], [1, 1], [0, 1]]],
            ],
            [
                'type' => 'Polygon',
                'coordinates' => [[[0, 0], [1, 1], [2, 2], [0, 0]]],
            ],
            [
                'type' => 'Polygon',
                'coordinates' => [[[0, 0], [200, 0], [1, 1], [0, 0]]],
            ],
        ];

        foreach ($invalid as $polygon) {
            $this->assertFalse(
                $geometry->contains($polygon, 0.5, 0.5)
            );
        }
    }

    public function test_self_intersecting_polygon_is_rejected(): void
    {
        $polygon = [
            'type' => 'Polygon',
            'coordinates' => [[
                [0, 0], [4, 4], [0, 4], [3, 0], [0, 0],
            ]],
        ];

        $this->assertFalse(
            (new PolygonContainment())->contains(
                $polygon, 1, 1
            )
        );
    }

    public function test_invalid_coordinates_are_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        (new PolygonContainment())->contains(
            $this->polygon(), 100, -79.84
        );
    }
}
