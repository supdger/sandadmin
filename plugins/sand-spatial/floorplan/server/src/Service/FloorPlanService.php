<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace SandSpatial\Floorplan\Service;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use SandSpatial\Floorplan\Contract\Clock;
use SandSpatial\Floorplan\Contract\IdGenerator;
use SandSpatial\Floorplan\Exception\ConflictException;
use SandSpatial\Floorplan\Exception\NotFoundException;
use SandSpatial\Floorplan\Exception\ValidationException;
use SandSpatial\Floorplan\Infra\FloorPlanStore;

/**
 * 楼层平面图整层原子保存与历史版本服务。
 *
 * @phpstan-type FloorPlanLayoutArray array{vertices: list<array{key:string,x:float,y:float}>, regions: list<array{key:string,vertex_keys:list<string>}>}
 * @phpstan-type FloorPlanBindingArray array{id:string,floor_plan_id:string,floor_node_id:string,region_key:string,room_node_id:string,area_ratio:float|null}
 * @phpstan-type FloorPlanArray array{id:string|null,floor_node_id:string,bg_file_id:string|null,bg_image_url:string|null,aspect_ratio:float|null,version:int,layout:FloorPlanLayoutArray,bindings:list<FloorPlanBindingArray>,update_time:string|null}
 * @phpstan-type RevisionBindingArray array{region_key:string,room_node_id:string,area_ratio:float|null}
 * @phpstan-type FloorPlanRevisionArray array{id:string,floor_plan_id:string,version:int,bg_file_id:string|null,bg_image_url:string|null,aspect_ratio:float|null,layout:FloorPlanLayoutArray,bindings:list<RevisionBindingArray>,saved_by:string,create_time:string}
 */
final class FloorPlanService
{
    public const HISTORY_KEEP = 20;

    public function __construct(
        private readonly Connection $connection,
        private readonly FloorPlanStore $store,
        private readonly IdGenerator $ids,
        private readonly Clock $clock,
        private readonly FloorPlanLayoutValidator $validator = new FloorPlanLayoutValidator(),
    ) {
    }

    /** @return FloorPlanArray */
    public function plan(int $floorNodeId): array
    {
        $plan = $this->store->findPlan($floorNodeId);
        if ($plan === null) {
            return [
                'id' => null,
                'floor_node_id' => (string) $floorNodeId,
                'bg_file_id' => null,
                'bg_image_url' => null,
                'aspect_ratio' => null,
                'version' => 0,
                'layout' => ['vertices' => [], 'regions' => []],
                'bindings' => [],
                'update_time' => null,
            ];
        }

        return $this->presentPlan($plan);
    }

    /**
     * @param array<string, mixed> $layoutInput
     * @param list<array<string, mixed>> $bindingInput
     * @return FloorPlanArray
     */
    public function save(
        int $floorNodeId,
        int $expectedVersion,
        ?int $bgFileId,
        ?string $bgImageUrl,
        ?float $aspectRatio,
        array $layoutInput,
        array $bindingInput,
        string $savedBy,
    ): array {
        $layout = $this->validator->validateLayout($layoutInput);
        $bindings = $this->validator->validateBindings($bindingInput, $layout);
        $layoutJson = $this->validator->canonicalJson($layout);
        $bindingsJson = $this->validator->canonicalListJson($bindings);
        $now = $this->clock->now();

        try {
            /** @var FloorPlanArray $result */
            $result = $this->connection->transactional(function () use (
                $floorNodeId,
                $expectedVersion,
                $bgFileId,
                $bgImageUrl,
                $aspectRatio,
                $bindings,
                $layoutJson,
                $bindingsJson,
                $savedBy,
                $now,
            ): array {
                $existing = $this->store->findPlan($floorNodeId);
                if ($existing === null) {
                    if ($expectedVersion !== 0) {
                        throw new ConflictException();
                    }
                    $planId = $this->ids->next();
                    $version = 1;
                    $this->assertRoomsAvailable($bindings, null);
                    $this->store->insertPlan([
                        'id' => $planId,
                        'floor_node_id' => $floorNodeId,
                        'bg_file_id' => $bgFileId,
                        'bg_image_url' => $bgImageUrl,
                        'aspect_ratio' => $aspectRatio,
                        'version' => $version,
                        'layout_json' => $layoutJson,
                        'create_time' => $now,
                        'update_time' => $now,
                    ]);
                } else {
                    $planId = self::intValue($existing['id']);
                    $currentVersion = self::intValue($existing['version']);
                    if ($expectedVersion !== $currentVersion) {
                        throw new ConflictException();
                    }
                    $this->assertRoomsAvailable($bindings, $planId);
                    $isPlanChanged = $this->store->updatePlan($planId, $expectedVersion, [
                        'bg_file_id' => $bgFileId,
                        'bg_image_url' => $bgImageUrl,
                        'aspect_ratio' => $aspectRatio,
                        'layout_json' => $layoutJson,
                    ], $now);
                    if (!$isPlanChanged) {
                        throw new ConflictException();
                    }
                    $version = $expectedVersion + 1;
                }

                $this->store->replaceBindings($planId, $this->bindingRows($planId, $floorNodeId, $bindings, $now));
                $this->store->insertRevision([
                    'id' => $this->ids->next(),
                    'floor_plan_id' => $planId,
                    'version' => $version,
                    'bg_file_id' => $bgFileId,
                    'bg_image_url' => $bgImageUrl,
                    'aspect_ratio' => $aspectRatio,
                    'layout_json' => $layoutJson,
                    'bindings_json' => $bindingsJson,
                    'saved_by' => $savedBy,
                    'create_time' => $now,
                ]);
                $this->store->pruneRevisions($planId, self::HISTORY_KEEP);

                $saved = $this->store->findPlan($floorNodeId);
                if ($saved === null) {
                    throw new \RuntimeException('楼层平面图保存后读取失败');
                }

                return $this->presentPlan($saved);
            });

            return $result;
        } catch (UniqueConstraintViolationException) {
            throw new ConflictException('房间绑定或楼层平面图发生并发冲突，请刷新后再试');
        }
    }

    /** @return list<FloorPlanRevisionArray> */
    public function revisions(int $floorNodeId): array
    {
        $plan = $this->store->findPlan($floorNodeId);
        if ($plan === null) {
            return [];
        }
        $rows = $this->store->revisionsOf(self::intValue($plan['id']), self::HISTORY_KEEP);
        $out = [];
        foreach ($rows as $row) {
            $out[] = $this->presentRevision($row);
        }

        return $out;
    }

    /** @return FloorPlanArray */
    public function restore(int $floorNodeId, int $revisionId, int $expectedVersion, string $savedBy): array
    {
        $now = $this->clock->now();
        try {
            /** @var FloorPlanArray $result */
            $result = $this->connection->transactional(function () use ($floorNodeId, $revisionId, $expectedVersion, $savedBy, $now): array {
                $existing = $this->store->findPlan($floorNodeId);
                if ($existing === null) {
                    throw new NotFoundException();
                }
                $planId = self::intValue($existing['id']);
                $currentVersion = self::intValue($existing['version']);
                if ($expectedVersion !== $currentVersion) {
                    throw new ConflictException();
                }
                $revision = $this->store->findRevision($planId, $revisionId);
                if ($revision === null) {
                    throw new NotFoundException('没有找到要恢复的历史版本');
                }
                $layout = $this->validator->layoutFromJson(self::stringValue($revision['layout_json']));
                $bindings = $this->validator->bindingsFromJson(self::stringValue($revision['bindings_json']), $layout);
                $this->assertRoomsAvailable($bindings, $planId);
                $isPlanChanged = $this->store->updatePlan($planId, $expectedVersion, [
                    'bg_file_id' => $revision['bg_file_id'],
                    'bg_image_url' => $revision['bg_image_url'],
                    'aspect_ratio' => $revision['aspect_ratio'],
                    'layout_json' => $revision['layout_json'],
                ], $now);
                if (!$isPlanChanged) {
                    throw new ConflictException();
                }
                $restoredVersion = $expectedVersion + 1;
                $this->store->replaceBindings($planId, $this->bindingRows($planId, $floorNodeId, $bindings, $now));
                $this->store->insertRevision([
                    'id' => $this->ids->next(),
                    'floor_plan_id' => $planId,
                    'version' => $restoredVersion,
                    'bg_file_id' => $revision['bg_file_id'],
                    'bg_image_url' => $revision['bg_image_url'],
                    'aspect_ratio' => $revision['aspect_ratio'],
                    'layout_json' => $revision['layout_json'],
                    'bindings_json' => $revision['bindings_json'],
                    'saved_by' => $savedBy,
                    'create_time' => $now,
                ]);
                $this->store->pruneRevisions($planId, self::HISTORY_KEEP);
                $saved = $this->store->findPlan($floorNodeId);
                if ($saved === null) {
                    throw new \RuntimeException('楼层平面图恢复后读取失败');
                }

                return $this->presentPlan($saved);
            });

            return $result;
        } catch (UniqueConstraintViolationException) {
            throw new ConflictException('房间绑定或楼层平面图发生并发冲突，请刷新后再试');
        }
    }

    /**
     * @param list<array{region_key:string,room_node_id:int,area_ratio:float|null}> $bindings
     * @return list<array<string, mixed>>
     */
    private function bindingRows(int $planId, int $floorNodeId, array $bindings, string $now): array
    {
        $rows = [];
        foreach ($bindings as $binding) {
            $rows[] = [
                'id' => $this->ids->next(),
                'floor_plan_id' => $planId,
                'floor_node_id' => $floorNodeId,
                'region_key' => $binding['region_key'],
                'room_node_id' => $binding['room_node_id'],
                'area_ratio' => $binding['area_ratio'],
                'create_time' => $now,
                'update_time' => $now,
            ];
        }

        return $rows;
    }

    /** @param list<array{region_key:string,room_node_id:int,area_ratio:float|null}> $bindings */
    private function assertRoomsAvailable(array $bindings, ?int $excludingPlanId): void
    {
        foreach ($bindings as $binding) {
            $usedBy = $this->store->planIdUsingRoom($binding['room_node_id'], $excludingPlanId);
            if ($usedBy !== null) {
                throw new ValidationException('同一房间已经绑定到其他区域，请先解除原绑定', [
                    'room_node_id' => '房间已绑定',
                ]);
            }
        }
    }

    /**
     * @param array<string, mixed> $plan
     * @return FloorPlanArray
     */
    private function presentPlan(array $plan): array
    {
        $layout = $this->validator->layoutFromJson(self::stringValue($plan['layout_json']));
        $bindings = [];
        foreach ($this->store->bindingsOf(self::intValue($plan['id'])) as $row) {
            $bindings[] = [
                'id' => self::stringValue($row['id']),
                'floor_plan_id' => self::stringValue($row['floor_plan_id']),
                'floor_node_id' => self::stringValue($row['floor_node_id']),
                'region_key' => self::stringValue($row['region_key']),
                'room_node_id' => self::stringValue($row['room_node_id']),
                'area_ratio' => self::floatOrNull($row['area_ratio']),
            ];
        }

        return [
            'id' => self::stringValue($plan['id']),
            'floor_node_id' => self::stringValue($plan['floor_node_id']),
            'bg_file_id' => self::nullableString($plan['bg_file_id']),
            'bg_image_url' => self::nullableString($plan['bg_image_url']),
            'aspect_ratio' => self::floatOrNull($plan['aspect_ratio']),
            'version' => self::intValue($plan['version']),
            'layout' => $layout,
            'bindings' => $bindings,
            'update_time' => self::stringValue($plan['update_time']),
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return FloorPlanRevisionArray
     */
    private function presentRevision(array $row): array
    {
        $layout = $this->validator->layoutFromJson(self::stringValue($row['layout_json']));
        $storedBindings = $this->validator->bindingsFromJson(self::stringValue($row['bindings_json']), $layout);
        $bindings = [];
        foreach ($storedBindings as $binding) {
            $bindings[] = [
                'region_key' => $binding['region_key'],
                'room_node_id' => (string) $binding['room_node_id'],
                'area_ratio' => $binding['area_ratio'],
            ];
        }

        return [
            'id' => self::stringValue($row['id']),
            'floor_plan_id' => self::stringValue($row['floor_plan_id']),
            'version' => self::intValue($row['version']),
            'bg_file_id' => self::nullableString($row['bg_file_id']),
            'bg_image_url' => self::nullableString($row['bg_image_url']),
            'aspect_ratio' => self::floatOrNull($row['aspect_ratio']),
            'layout' => $layout,
            'bindings' => $bindings,
            'saved_by' => self::stringValue($row['saved_by']),
            'create_time' => self::stringValue($row['create_time']),
        ];
    }

    private static function intValue(mixed $value): int
    {
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && ctype_digit($value)) {
            return (int) $value;
        }
        throw new \RuntimeException('数据库整数字段格式异常');
    }

    private static function stringValue(mixed $value): string
    {
        if (is_string($value)) {
            return $value;
        }
        if (is_int($value)) {
            return (string) $value;
        }
        throw new \RuntimeException('数据库字符串字段格式异常');
    }

    private static function nullableString(mixed $value): ?string
    {
        return $value === null ? null : self::stringValue($value);
    }

    private static function floatOrNull(mixed $value): ?float
    {
        if ($value === null) {
            return null;
        }
        if (is_float($value) || is_int($value)) {
            return (float) $value;
        }
        if (is_string($value) && is_numeric($value)) {
            return (float) $value;
        }
        throw new \RuntimeException('数据库数值字段格式异常');
    }
}
