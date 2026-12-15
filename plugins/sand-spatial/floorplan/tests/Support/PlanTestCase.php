<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace SandSpatial\Floorplan\Tests\Support;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use SandSpatial\Floorplan\Infra\FloorPlanStore;
use SandSpatial\Floorplan\Infra\SystemClock;
use SandSpatial\Floorplan\Service\FloorPlanService;

abstract class PlanTestCase extends TestCase
{
    protected Connection $connection;
    protected FloorPlanService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $this->createSchema();
        $this->service = new FloorPlanService(
            $this->connection,
            new FloorPlanStore($this->connection),
            new TestIds(),
            new SystemClock(),
        );
    }

    protected function tearDown(): void
    {
        $this->connection->close();
        parent::tearDown();
    }

    /** @return array{vertices: list<array{key:string,x:float,y:float}>, regions: list<array{key:string,vertex_keys:list<string>}>} */
    protected function layout(string $regionKey = 'r1'): array
    {
        return [
            'vertices' => [
                ['key' => 'v1', 'x' => 0.0, 'y' => 0.0],
                ['key' => 'v2', 'x' => 0.5, 'y' => 0.0],
                ['key' => 'v3', 'x' => 0.5, 'y' => 1.0],
                ['key' => 'v4', 'x' => 0.0, 'y' => 1.0],
            ],
            'regions' => [
                ['key' => $regionKey, 'vertex_keys' => ['v1', 'v2', 'v3', 'v4']],
            ],
        ];
    }

    /** @return array{vertices: list<array{key:string,x:float,y:float}>, regions: list<array{key:string,vertex_keys:list<string>}>} */
    protected function twoRegionLayout(): array
    {
        return [
            'vertices' => [
                ['key' => 'v1', 'x' => 0.0, 'y' => 0.0],
                ['key' => 'v2', 'x' => 0.5, 'y' => 0.0],
                ['key' => 'v3', 'x' => 1.0, 'y' => 0.0],
                ['key' => 'v4', 'x' => 1.0, 'y' => 1.0],
                ['key' => 'v5', 'x' => 0.5, 'y' => 1.0],
                ['key' => 'v6', 'x' => 0.0, 'y' => 1.0],
            ],
            'regions' => [
                ['key' => 'r1', 'vertex_keys' => ['v1', 'v2', 'v5', 'v6']],
                ['key' => 'r2', 'vertex_keys' => ['v2', 'v3', 'v4', 'v5']],
            ],
        ];
    }

    /** @return list<array{region_key:string,room_node_id:int,area_ratio:int}> */
    protected function bindings(string $regionKey = 'r1', int $roomNodeId = 101): array
    {
        return [['region_key' => $regionKey, 'room_node_id' => $roomNodeId, 'area_ratio' => 1]];
    }

    private function createSchema(): void
    {
        $this->connection->executeStatement(
            'CREATE TABLE spatial_floor_plans (
                id integer PRIMARY KEY,
                floor_node_id integer NOT NULL UNIQUE,
                bg_file_id integer NULL,
                bg_image_url text NULL,
                aspect_ratio real NULL,
                version integer NOT NULL,
                layout_json text NOT NULL,
                create_time text NOT NULL,
                update_time text NOT NULL,
                delete_time text NULL
            )',
        );
        $this->connection->executeStatement(
            'CREATE TABLE spatial_floor_plan_bindings (
                id integer PRIMARY KEY,
                floor_plan_id integer NOT NULL,
                floor_node_id integer NOT NULL,
                region_key varchar(64) NOT NULL,
                room_node_id integer NOT NULL UNIQUE,
                area_ratio real NULL,
                create_time text NOT NULL,
                update_time text NOT NULL,
                delete_time text NULL
            )',
        );
        $this->connection->executeStatement(
            'CREATE UNIQUE INDEX uk_spatial_floor_plan_bindings_plan_region ON spatial_floor_plan_bindings (floor_plan_id, region_key)',
        );
        $this->connection->executeStatement(
            'CREATE TABLE spatial_floor_plan_revisions (
                id integer PRIMARY KEY,
                floor_plan_id integer NOT NULL,
                version integer NOT NULL,
                bg_file_id integer NULL,
                bg_image_url text NULL,
                aspect_ratio real NULL,
                layout_json text NOT NULL,
                bindings_json text NOT NULL,
                saved_by varchar(64) NOT NULL,
                create_time text NOT NULL
            )',
        );
        $this->connection->executeStatement(
            'CREATE UNIQUE INDEX uk_spatial_floor_plan_revisions_plan_version ON spatial_floor_plan_revisions (floor_plan_id, version)',
        );
    }
}
