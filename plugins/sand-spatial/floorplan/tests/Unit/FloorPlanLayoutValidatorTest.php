<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace SandSpatial\Floorplan\Tests\Unit;

use PHPUnit\Framework\TestCase;
use SandSpatial\Floorplan\Exception\ValidationException;
use SandSpatial\Floorplan\Service\FloorPlanLayoutValidator;

final class FloorPlanLayoutValidatorTest extends TestCase
{
    public function testSharedVertexLayoutPasses(): void
    {
        $validator = new FloorPlanLayoutValidator();
        $layout = $validator->validateLayout([
            'vertices' => [
                ['key' => 'a', 'x' => 0, 'y' => 0],
                ['key' => 'b', 'x' => 0.5, 'y' => 0],
                ['key' => 'c', 'x' => 1, 'y' => 0],
                ['key' => 'd', 'x' => 1, 'y' => 1],
                ['key' => 'e', 'x' => 0.5, 'y' => 1],
                ['key' => 'f', 'x' => 0, 'y' => 1],
            ],
            'regions' => [
                ['key' => 'left', 'vertex_keys' => ['a', 'b', 'e', 'f']],
                ['key' => 'right', 'vertex_keys' => ['b', 'c', 'd', 'e']],
            ],
        ]);

        self::assertCount(6, $layout['vertices']);
        self::assertSame(['b', 'c', 'd', 'e'], $layout['regions'][1]['vertex_keys']);
    }

    public function testRejectsMissingSharedVertex(): void
    {
        $this->expectException(ValidationException::class);
        (new FloorPlanLayoutValidator())->validateLayout([
            'vertices' => [
                ['key' => 'a', 'x' => 0, 'y' => 0],
                ['key' => 'b', 'x' => 1, 'y' => 0],
                ['key' => 'c', 'x' => 1, 'y' => 1],
            ],
            'regions' => [
                ['key' => 'r1', 'vertex_keys' => ['a', 'b', 'missing']],
            ],
        ]);
    }

    public function testRejectsCoordinateOutsideUnitRange(): void
    {
        $this->expectException(ValidationException::class);
        (new FloorPlanLayoutValidator())->validateLayout([
            'vertices' => [
                ['key' => 'a', 'x' => 0, 'y' => 0],
                ['key' => 'b', 'x' => 1.2, 'y' => 0],
                ['key' => 'c', 'x' => 1, 'y' => 1],
            ],
            'regions' => [
                ['key' => 'r1', 'vertex_keys' => ['a', 'b', 'c']],
            ],
        ]);
    }

    public function testRejectsSelfIntersectingPolygon(): void
    {
        $this->expectException(ValidationException::class);
        (new FloorPlanLayoutValidator())->validateLayout([
            'vertices' => [
                ['key' => 'a', 'x' => 0, 'y' => 0],
                ['key' => 'b', 'x' => 1, 'y' => 1],
                ['key' => 'c', 'x' => 0, 'y' => 1],
                ['key' => 'd', 'x' => 1, 'y' => 0],
            ],
            'regions' => [
                ['key' => 'r1', 'vertex_keys' => ['a', 'b', 'c', 'd']],
            ],
        ]);
    }
}
