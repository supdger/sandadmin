<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace SandSpatial\Floorplan\Tests\Integration;

use SandSpatial\Floorplan\Exception\ConflictException;
use SandSpatial\Floorplan\Exception\ValidationException;
use SandSpatial\Floorplan\Http\FloorPlanApi;
use SandSpatial\Floorplan\Service\FloorPlanService;
use SandSpatial\Floorplan\Tests\Support\PlanTestCase;

final class FloorPlanServiceTest extends PlanTestCase
{
    public function testSaveCreatesPlanBindingAndRevision(): void
    {
        $saved = $this->service->save(11, 0, 501, '/files/501/download', 1.5, $this->layout(), $this->bindings(), '7');

        self::assertSame(1, $saved['version']);
        self::assertSame('11', $saved['floor_node_id']);
        self::assertSame('501', $saved['bg_file_id']);
        self::assertSame('101', $saved['bindings'][0]['room_node_id']);
        $revisions = $this->service->revisions(11);
        self::assertCount(1, $revisions);
        self::assertSame(1, $revisions[0]['version']);
        self::assertSame('101', $revisions[0]['bindings'][0]['room_node_id']);
    }

    public function testSaveRejectsMissingBindingsInsteadOfClearingThem(): void
    {
        $api = new FloorPlanApi($this->service);

        $this->expectException(ValidationException::class);
        $api->savePlan('11', [
            'expected_version' => 0,
            'layout' => $this->layout(),
        ], '7');
    }

    public function testStaleExpectedVersionReturnsConflict(): void
    {
        $this->service->save(11, 0, null, null, 1.0, $this->layout(), $this->bindings(), '7');
        $this->service->save(11, 1, null, null, 1.0, $this->layout(), $this->bindings(), '7');

        $this->expectException(ConflictException::class);
        $this->expectExceptionMessage('刷新');
        $this->service->save(11, 1, null, null, 1.0, $this->layout(), $this->bindings(), '7');
    }

    public function testSameRoomCannotBindTwoRegions(): void
    {
        $bindings = [
            ['region_key' => 'r1', 'room_node_id' => 101, 'area_ratio' => 0.5],
            ['region_key' => 'r2', 'room_node_id' => 101, 'area_ratio' => 0.5],
        ];

        $this->expectException(ValidationException::class);
        $this->service->save(11, 0, null, null, 1.0, $this->twoRegionLayout(), $bindings, '7');
    }

    public function testSameRoomCannotMoveAcrossFloors(): void
    {
        $this->service->save(11, 0, null, null, 1.0, $this->layout(), $this->bindings(), '7');

        $this->expectException(ValidationException::class);
        $this->service->save(12, 0, null, null, 1.0, $this->layout(), $this->bindings(), '7');
    }

    public function testMergedRegionKeepsOnlySelectedRoomBinding(): void
    {
        $layout = $this->twoRegionLayout();
        $bindings = [
            ['region_key' => 'r1', 'room_node_id' => 101, 'area_ratio' => 0.5],
            ['region_key' => 'r2', 'room_node_id' => 102, 'area_ratio' => 0.5],
        ];
        $this->service->save(11, 0, null, null, 1.0, $layout, $bindings, '7');

        $merged = $layout;
        $merged['regions'] = [
            ['key' => 'r1', 'vertex_keys' => ['v1', 'v2', 'v3', 'v4', 'v5', 'v6']],
        ];
        $saved = $this->service->save(11, 1, null, null, 1.0, $merged, [
            ['region_key' => 'r1', 'room_node_id' => 101, 'area_ratio' => 1],
        ], '7');

        self::assertCount(1, $saved['bindings']);
        self::assertSame('101', $saved['bindings'][0]['room_node_id']);
        self::assertSame(
            0,
            $this->countRows('SELECT COUNT(*) FROM spatial_floor_plan_bindings WHERE room_node_id = 102'),
        );
    }

    public function testOnlyLatestTwentyRevisionsAreRetained(): void
    {
        $version = 0;
        for ($round = 1; $round <= 25; $round++) {
            $saved = $this->service->save(11, $version, null, null, 1.0, $this->layout(), $this->bindings(), '7');
            $version = $saved['version'];
        }

        self::assertSame(25, $version);
        $revisions = $this->service->revisions(11);
        self::assertCount(FloorPlanService::HISTORY_KEEP, $revisions);
        self::assertSame(25, $revisions[0]['version']);
        self::assertSame(6, $revisions[19]['version']);
        self::assertSame(20, $this->countRows('SELECT COUNT(*) FROM spatial_floor_plan_revisions'));
    }

    public function testRestoreCreatesNewVersionWithSnapshotContent(): void
    {
        $first = $this->service->save(11, 0, 501, '/old.png', 1.5, $this->layout(), $this->bindings(), '7');
        $secondLayout = $this->layout();
        $secondLayout['vertices'][1]['x'] = 0.4;
        $this->service->save(11, $first['version'], 502, '/new.png', 1.2, $secondLayout, $this->bindings(), '8');
        $revision = $this->service->revisions(11)[1];

        $restored = $this->service->restore(11, (int) $revision['id'], 2, '9');

        self::assertSame(3, $restored['version']);
        self::assertSame('501', $restored['bg_file_id']);
        self::assertSame('/old.png', $restored['bg_image_url']);
        self::assertSame(1.5, $restored['aspect_ratio']);
        self::assertSame(0.5, $restored['layout']['vertices'][1]['x']);
        $revisions = $this->service->revisions(11);
        self::assertSame(3, $revisions[0]['version']);
        self::assertSame('9', $revisions[0]['saved_by']);
    }

    public function testRestoreWithStaleVersionReturnsConflict(): void
    {
        $first = $this->service->save(11, 0, null, '/old.png', 1.0, $this->layout(), $this->bindings(), '7');
        $this->service->save(11, $first['version'], null, '/new.png', 1.0, $this->layout(), $this->bindings(), '8');
        $revision = $this->service->revisions(11)[1];

        $this->expectException(ConflictException::class);
        $this->service->restore(11, (int) $revision['id'], 1, '9');
    }

    private function countRows(string $sql): int
    {
        $value = $this->connection->fetchOne($sql);
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && ctype_digit($value)) {
            return (int) $value;
        }
        throw new \RuntimeException('统计查询结果不是整数');
    }
}
