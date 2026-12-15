<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace SandSpatial\Floorplan\Http;

use SandSpatial\Floorplan\Exception\ValidationException;
use SandSpatial\Floorplan\Service\FloorPlanLayoutValidator;
use SandSpatial\Floorplan\Service\FloorPlanService;

/** 插件 REST 应用层：输入整形后交给服务，输出统一使用字符串编号。 */
final class FloorPlanApi
{
    public function __construct(private readonly FloorPlanService $service)
    {
    }

    /** @return array<string, mixed> */
    public function getPlan(mixed $floorNodeId): array
    {
        return $this->service->plan(FloorPlanLayoutValidator::positiveId($floorNodeId, 'floor_node_id'));
    }

    /**
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    public function savePlan(mixed $floorNodeId, array $body, string $savedBy): array
    {
        $floorId = FloorPlanLayoutValidator::positiveId($floorNodeId, 'floor_node_id');
        $expected = self::expectedVersion($body['expected_version'] ?? null);
        $layout = $body['layout'] ?? null;
        if (!is_array($layout) || array_is_list($layout)) {
            throw new ValidationException('请求缺少布局对象', ['layout' => '必须是对象']);
        }
        $normalizedLayout = [];
        foreach ($layout as $key => $value) {
            if (!is_string($key)) {
                throw new ValidationException('布局对象键必须是字符串', ['layout' => '必须是对象']);
            }
            $normalizedLayout[$key] = $value;
        }
        if (!array_key_exists('bindings', $body)) {
            throw new ValidationException('请求缺少绑定列表', ['bindings' => '必须显式传入，清空绑定请传空数组']);
        }
        $bindings = $body['bindings'];
        if (!is_array($bindings) || !array_is_list($bindings)) {
            throw new ValidationException('绑定列表必须是数组', ['bindings' => '必须是列表']);
        }
        $bindingRows = [];
        foreach ($bindings as $index => $binding) {
            if (!is_array($binding) || array_is_list($binding)) {
                throw new ValidationException('绑定项必须是对象', ['bindings.' . $index => '必须是对象']);
            }
            $row = [];
            foreach ($binding as $key => $value) {
                if (!is_string($key)) {
                    throw new ValidationException('绑定对象键必须是字符串', ['bindings.' . $index => '必须是对象']);
                }
                $row[$key] = $value;
            }
            $bindingRows[] = $row;
        }

        return $this->service->save(
            $floorId,
            $expected,
            self::nullableId($body['bg_file_id'] ?? null, 'bg_file_id'),
            self::nullableUrl($body['bg_image_url'] ?? null, 'bg_image_url'),
            self::nullablePositiveNumber($body['aspect_ratio'] ?? null, 'aspect_ratio'),
            $normalizedLayout,
            $bindingRows,
            $savedBy,
        );
    }

    /** @return list<array<string, mixed>> */
    public function listRevisions(mixed $floorNodeId): array
    {
        return $this->service->revisions(FloorPlanLayoutValidator::positiveId($floorNodeId, 'floor_node_id'));
    }

    /**
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    public function restoreRevision(mixed $floorNodeId, mixed $revisionId, array $body, string $savedBy): array
    {
        return $this->service->restore(
            FloorPlanLayoutValidator::positiveId($floorNodeId, 'floor_node_id'),
            FloorPlanLayoutValidator::positiveId($revisionId, 'revision_id'),
            self::expectedVersion($body['expected_version'] ?? null),
            $savedBy,
        );
    }

    private static function expectedVersion(mixed $value): int
    {
        if (is_int($value) && $value >= 0) {
            return $value;
        }
        if (is_string($value) && ctype_digit($value)) {
            return (int) $value;
        }

        throw new ValidationException('请求必须携带 expected_version', ['expected_version' => '必须是不小于 0 的整数']);
    }

    private static function nullableId(mixed $value, string $field): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }

        return FloorPlanLayoutValidator::positiveId($value, $field);
    }

    private static function nullableUrl(mixed $value, string $field): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (!is_string($value) || strlen($value) > 2048 || str_contains($value, "\0")) {
            throw new ValidationException('底图地址格式不正确', [$field => '长度不能超过 2048']);
        }
        if (!str_starts_with($value, '/') && !preg_match('/^https?:\/\//i', $value)) {
            throw new ValidationException('底图地址必须是站内路径或 HTTP/HTTPS 地址', [$field => '必须是站内路径或 HTTP/HTTPS 地址']);
        }

        return $value;
    }

    private static function nullablePositiveNumber(mixed $value, string $field): ?float
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (!is_int($value) && !is_float($value) && !(is_string($value) && is_numeric($value))) {
            throw new ValidationException('画布宽高比必须是正数', [$field => '必须是正数']);
        }
        $number = (float) $value;
        if (!is_finite($number) || $number <= 0) {
            throw new ValidationException('画布宽高比必须是正数', [$field => '必须是正数']);
        }

        return $number;
    }
}
