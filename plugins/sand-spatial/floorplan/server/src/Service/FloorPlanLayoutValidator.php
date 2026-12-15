<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace SandSpatial\Floorplan\Service;

use SandSpatial\Floorplan\Exception\ValidationException;

/** 校验整层共用顶点布局与房间绑定，不写任何房间业务记录。 */
final class FloorPlanLayoutValidator
{
    private const KEY_PATTERN = '/^[A-Za-z0-9_-]{1,64}$/';

    /**
     * @return array{vertices: list<array{key:string,x:float,y:float}>, regions: list<array{key:string,vertex_keys:list<string>}>}
     */
    public function validateLayout(mixed $input): array
    {
        if (!is_array($input) || array_is_list($input)) {
            throw new ValidationException('布局必须是对象', ['layout' => '必须是对象']);
        }
        $rawVertices = $input['vertices'] ?? null;
        $rawRegions = $input['regions'] ?? null;
        if (!is_array($rawVertices) || !array_is_list($rawVertices)) {
            throw new ValidationException('布局缺少顶点列表', ['layout.vertices' => '必须是列表']);
        }
        if (!is_array($rawRegions) || !array_is_list($rawRegions)) {
            throw new ValidationException('布局缺少区域列表', ['layout.regions' => '必须是列表']);
        }

        $vertices = [];
        $vertexKeys = [];
        foreach ($rawVertices as $index => $raw) {
            if (!is_array($raw) || array_is_list($raw)) {
                throw new ValidationException('顶点必须是对象', ['layout.vertices.' . $index => '必须是对象']);
            }
            $key = $this->key($raw['key'] ?? null, 'layout.vertices.' . $index . '.key');
            if (isset($vertexKeys[$key])) {
                throw new ValidationException('顶点编号不能重复', ['layout.vertices.' . $index . '.key' => '重复的顶点编号']);
            }
            $vertexKeys[$key] = true;
            $vertices[] = [
                'key' => $key,
                'x' => $this->ratio($raw['x'] ?? null, 'layout.vertices.' . $index . '.x'),
                'y' => $this->ratio($raw['y'] ?? null, 'layout.vertices.' . $index . '.y'),
            ];
        }

        $regions = [];
        $regionKeys = [];
        foreach ($rawRegions as $index => $raw) {
            if (!is_array($raw) || array_is_list($raw)) {
                throw new ValidationException('区域必须是对象', ['layout.regions.' . $index => '必须是对象']);
            }
            $key = $this->key($raw['key'] ?? null, 'layout.regions.' . $index . '.key');
            if (isset($regionKeys[$key])) {
                throw new ValidationException('区域编号不能重复', ['layout.regions.' . $index . '.key' => '重复的区域编号']);
            }
            $regionKeys[$key] = true;
            $rawKeys = $raw['vertex_keys'] ?? null;
            if (!is_array($rawKeys) || !array_is_list($rawKeys) || count($rawKeys) < 3) {
                throw new ValidationException('区域至少需要三个顶点', ['layout.regions.' . $index . '.vertex_keys' => '至少需要三个顶点']);
            }
            $keys = [];
            $seen = [];
            foreach ($rawKeys as $position => $vertexKey) {
                if (!is_string($vertexKey) || !isset($vertexKeys[$vertexKey])) {
                    throw new ValidationException('区域引用了不存在的共用顶点', ['layout.regions.' . $index . '.vertex_keys.' . $position => '顶点不存在']);
                }
                if (isset($seen[$vertexKey])) {
                    throw new ValidationException('同一区域不能重复引用同一个顶点', ['layout.regions.' . $index . '.vertex_keys.' . $position => '重复顶点']);
                }
                $seen[$vertexKey] = true;
                $keys[] = $vertexKey;
            }
            if ($this->polygonArea($keys, $vertices) <= 0.000001) {
                throw new ValidationException('区域多边形面积必须大于零', ['layout.regions.' . $index . '.vertex_keys' => '面积为零']);
            }
            if ($this->hasSelfIntersection($keys, $vertices)) {
                throw new ValidationException('区域多边形不能自相交', ['layout.regions.' . $index . '.vertex_keys' => '多边形自相交']);
            }
            $regions[] = ['key' => $key, 'vertex_keys' => $keys];
        }

        return ['vertices' => $vertices, 'regions' => $regions];
    }

    /**
     * @param array{regions: list<array{key:string,vertex_keys:list<string>}>} $layout
     * @return list<array{region_key:string,room_node_id:int,area_ratio:float|null}>
     */
    public function validateBindings(mixed $input, array $layout): array
    {
        if (!is_array($input) || !array_is_list($input)) {
            throw new ValidationException('绑定列表必须是数组', ['bindings' => '必须是列表']);
        }
        $regionKeys = [];
        foreach ($layout['regions'] as $region) {
            $regionKeys[$region['key']] = true;
        }
        $bindings = [];
        $rooms = [];
        $regions = [];
        foreach ($input as $index => $raw) {
            if (!is_array($raw) || array_is_list($raw)) {
                throw new ValidationException('绑定项必须是对象', ['bindings.' . $index => '必须是对象']);
            }
            $regionKey = $this->key($raw['region_key'] ?? null, 'bindings.' . $index . '.region_key');
            if (!isset($regionKeys[$regionKey])) {
                throw new ValidationException('绑定引用了不存在的区域', ['bindings.' . $index . '.region_key' => '区域不存在']);
            }
            if (isset($regions[$regionKey])) {
                throw new ValidationException('同一区域不能重复绑定', ['bindings.' . $index . '.region_key' => '重复绑定']);
            }
            $roomNodeId = self::positiveId($raw['room_node_id'] ?? null, 'bindings.' . $index . '.room_node_id');
            if (isset($rooms[$roomNodeId])) {
                throw new ValidationException('同一房间不能重复绑定多个区域', ['bindings.' . $index . '.room_node_id' => '房间重复绑定']);
            }
            $areaRatio = null;
            if (array_key_exists('area_ratio', $raw) && $raw['area_ratio'] !== null) {
                $areaRatio = $this->ratio($raw['area_ratio'], 'bindings.' . $index . '.area_ratio');
            }
            $regions[$regionKey] = true;
            $rooms[$roomNodeId] = true;
            $bindings[] = [
                'region_key' => $regionKey,
                'room_node_id' => $roomNodeId,
                'area_ratio' => $areaRatio,
            ];
        }

        return $bindings;
    }

    /** @return array{vertices: list<array{key:string,x:float,y:float}>, regions: list<array{key:string,vertex_keys:list<string>}>} */
    public function layoutFromJson(string $json): array
    {
        $decoded = json_decode($json, true);

        return $this->validateLayout(is_array($decoded) ? $decoded : null);
    }

    /**
     * @param array{regions: list<array{key:string,vertex_keys:list<string>}>} $layout
     * @return list<array{region_key:string,room_node_id:int,area_ratio:float|null}>
     */
    public function bindingsFromJson(string $json, array $layout): array
    {
        $decoded = json_decode($json, true);

        return $this->validateBindings(is_array($decoded) ? $decoded : null, $layout);
    }

    /** @param array<string, mixed> $value */
    public function canonicalJson(array $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /** @param list<array<string, mixed>> $value */
    public function canonicalListJson(array $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    public static function positiveId(mixed $value, string $field): int
    {
        if (is_int($value)) {
            $id = $value;
        } elseif (is_string($value) && ctype_digit($value)) {
            $id = (int) $value;
        } else {
            throw new ValidationException('编号必须是正整数', [$field => '必须是正整数']);
        }
        if ($id <= 0) {
            throw new ValidationException('编号必须是正整数', [$field => '必须是正整数']);
        }

        return $id;
    }

    private function key(mixed $value, string $field): string
    {
        if (!is_string($value) || preg_match(self::KEY_PATTERN, $value) !== 1) {
            throw new ValidationException('编号只能包含字母、数字、下划线和连字符', [$field => '编号格式不正确']);
        }

        return $value;
    }

    private function ratio(mixed $value, string $field): float
    {
        if (!is_int($value) && !is_float($value) && !(is_string($value) && is_numeric($value))) {
            throw new ValidationException('比例坐标必须是 0 到 1 的数字', [$field => '必须是数字']);
        }
        $number = (float) $value;
        if (!is_finite($number) || $number < 0.0 || $number > 1.0) {
            throw new ValidationException('比例坐标必须在 0 到 1 之间', [$field => '必须在 0 到 1 之间']);
        }

        return $number;
    }

    /**
     * @param list<string> $keys
     * @param list<array{key:string,x:float,y:float}> $vertices
     */
    private function hasSelfIntersection(array $keys, array $vertices): bool
    {
        /** @var array<string, array{0: float, 1: float}> $points */
        $points = [];
        foreach ($vertices as $vertex) {
            $points[$vertex['key']] = [$vertex['x'], $vertex['y']];
        }
        $count = count($keys);
        for ($first = 0; $first < $count; $first++) {
            for ($second = $first + 1; $second < $count; $second++) {
                $adjacent = $second === $first + 1 || ($first === 0 && $second === $count - 1);
                if ($adjacent) {
                    continue;
                }
                $firstStart = $points[$keys[$first]];
                $firstEnd = $points[$keys[($first + 1) % $count]];
                $secondStart = $points[$keys[$second]];
                $secondEnd = $points[$keys[($second + 1) % $count]];
                if (self::segmentsIntersect($firstStart, $firstEnd, $secondStart, $secondEnd)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param array{0: float, 1: float} $a
     * @param array{0: float, 1: float} $b
     * @param array{0: float, 1: float} $secondStart
     * @param array{0: float, 1: float} $secondEnd
     */
    private static function segmentsIntersect(array $a, array $b, array $secondStart, array $secondEnd): bool
    {
        $o1 = self::orientation($a, $b, $secondStart);
        $o2 = self::orientation($a, $b, $secondEnd);
        $o3 = self::orientation($secondStart, $secondEnd, $a);
        $o4 = self::orientation($secondStart, $secondEnd, $b);
        if ($o1 !== $o2 && $o3 !== $o4) {
            return true;
        }

        return ($o1 === 0 && self::onSegment($a, $secondStart, $b))
            || ($o2 === 0 && self::onSegment($a, $secondEnd, $b))
            || ($o3 === 0 && self::onSegment($secondStart, $a, $secondEnd))
            || ($o4 === 0 && self::onSegment($secondStart, $b, $secondEnd));
    }

    /**
     * @param array{0: float, 1: float} $a
     * @param array{0: float, 1: float} $b
     * @param array{0: float, 1: float} $point
     */
    private static function orientation(array $a, array $b, array $point): int
    {
        $value = ($b[1] - $a[1]) * ($point[0] - $b[0]) - ($b[0] - $a[0]) * ($point[1] - $b[1]);
        if (abs($value) < 0.000000000001) {
            return 0;
        }

        return $value > 0 ? 1 : 2;
    }

    /**
     * @param array{0: float, 1: float} $a
     * @param array{0: float, 1: float} $point
     * @param array{0: float, 1: float} $b
     */
    private static function onSegment(array $a, array $point, array $b): bool
    {
        return $point[0] <= max($a[0], $b[0]) + 0.000000000001
            && $point[0] >= min($a[0], $b[0]) - 0.000000000001
            && $point[1] <= max($a[1], $b[1]) + 0.000000000001
            && $point[1] >= min($a[1], $b[1]) - 0.000000000001;
    }

    /**
     * @param list<string> $keys
     * @param list<array{key:string,x:float,y:float}> $vertices
     */
    private function polygonArea(array $keys, array $vertices): float
    {
        $points = [];
        foreach ($vertices as $vertex) {
            $points[$vertex['key']] = [$vertex['x'], $vertex['y']];
        }
        $sum = 0.0;
        $count = count($keys);
        for ($index = 0; $index < $count; $index++) {
            [$x1, $y1] = $points[$keys[$index]];
            [$x2, $y2] = $points[$keys[($index + 1) % $count]];
            $sum += $x1 * $y2 - $x2 * $y1;
        }

        return abs($sum) / 2;
    }
}
