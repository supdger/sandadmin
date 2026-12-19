<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace SandWorkflow\Service;

use SandWorkflow\Exception\ValidationException;

final class FlowGraph
{
    /**
     * @param array<string, mixed> $flow
     * @return array<string, mixed>
     */
    public static function node(array $flow, string $nodeKey): array
    {
        foreach (self::nodes($flow) as $node) {
            if (($node['id'] ?? '') === $nodeKey) {
                return $node;
            }
        }
        throw new ValidationException('流程节点不存在：' . $nodeKey);
    }

    /**
     * @param array<string, mixed> $flow
     * @return list<array<string, mixed>>
     */
    public static function nodes(array $flow): array
    {
        $nodes = $flow['nodes'] ?? [];
        if (!is_array($nodes) || !array_is_list($nodes)) {
            throw new ValidationException('流程定义缺少 nodes 列表');
        }

        return $nodes;
    }

    /**
     * @param array<string, mixed> $node
     * @return list<string>
     */
    public static function nextKeys(array $node): array
    {
        $type = is_string($node['type'] ?? null) ? $node['type'] : '';
        if (($type === 'start' || $type === 'approve' || $type === 'join') && is_string($node['next'] ?? null)) {
            return [$node['next']];
        }
        if ($type === 'parallel' && is_array($node['nexts'] ?? null)) {
            return array_values(array_filter($node['nexts'], 'is_string'));
        }
        if ($type === 'condition') {
            $keys = [];
            foreach ((array) ($node['branches'] ?? []) as $branch) {
                if (is_array($branch) && is_string($branch['next'] ?? null)) {
                    $keys[] = $branch['next'];
                }
            }
            if (is_string($node['else_next'] ?? null)) {
                $keys[] = $node['else_next'];
            }
            return array_values(array_unique($keys));
        }

        return [];
    }

    /** @param array<string, mixed> $flow */
    public static function pathExists(array $flow, string $fromKey, string $toKey): bool
    {
        if ($fromKey === $toKey) {
            return true;
        }
        $pending = [$fromKey];
        /** @var array<string, bool> $seen */
        $seen = [];
        while ($pending !== []) {
            $key = array_shift($pending);
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            try {
                $node = self::node($flow, $key);
            } catch (ValidationException) {
                continue;
            }
            foreach (self::nextKeys($node) as $nextKey) {
                if ($nextKey === $toKey) {
                    return true;
                }
                if (!isset($seen[$nextKey])) {
                    $pending[] = $nextKey;
                }
            }
        }

        return false;
    }
    /** @param array<string, mixed> $flow */
    public static function pathExistsAvoiding(array $flow, string $fromKey, string $toKey, string $avoidKey): bool
    {
        if ($fromKey === $avoidKey) {
            return false;
        }
        if ($fromKey === $toKey) {
            return true;
        }
        $pending = [$fromKey];
        /** @var array<string, bool> $seen */
        $seen = [];
        while ($pending !== []) {
            $key = array_shift($pending);
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            try {
                $node = self::node($flow, $key);
            } catch (ValidationException) {
                continue;
            }
            foreach (self::nextKeys($node) as $nextKey) {
                if ($nextKey === $avoidKey) {
                    continue;
                }
                if ($nextKey === $toKey) {
                    return true;
                }
                if (!isset($seen[$nextKey])) {
                    $pending[] = $nextKey;
                }
            }
        }

        return false;
    }

}
