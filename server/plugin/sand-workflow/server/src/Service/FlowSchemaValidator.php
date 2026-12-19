<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace SandWorkflow\Service;

use Opis\JsonSchema\Validator;
use SandWorkflow\Exception\ValidationException;

final class FlowSchemaValidator
{
    /**
     * @param array<string, mixed> $flow
     * @return array<string, mixed>
     */
    public function validate(array $flow): array
    {
        $this->assertJsonShape($flow);
        $normalized = $this->normalize($flow);
        $this->assertSemantics($normalized);

        return $normalized;
    }

    /** @param array<string, mixed> $flow */
    private function assertJsonShape(array $flow): void
    {
        $schemaFile = dirname(__DIR__, 3) . '/schema/flow-schema.json';
        $schemaText = file_get_contents($schemaFile);
        if (!is_string($schemaText)) {
            throw new ValidationException('流程 JSON Schema 文件不可读');
        }
        $schema = json_decode($schemaText, false);
        $encoded = json_encode($flow, JSON_UNESCAPED_UNICODE);
        if (!$schema instanceof \stdClass || !is_string($encoded)) {
            throw new ValidationException('流程 JSON Schema 无法解析');
        }
        $document = json_decode($encoded, false);
        $result = (new Validator(null, 20, false))->validate($document, $schema);
        if (!$result->isValid()) {
            $error = $result->error();
            $message = $error === null ? '结构不符合 JSON Schema' : $error->message();
            throw new ValidationException('流程定义不符合 JSON Schema：' . $message);
        }
    }

    /**
     * @param array<string, mixed> $flow
     * @return array<string, mixed>
     */
    private function normalize(array $flow): array
    {
        foreach ($flow['nodes'] as $index => $node) {
            if (($node['type'] ?? '') === 'approve') {
                $node['mode'] = is_string($node['mode'] ?? null) ? $node['mode'] : 'any';
                $node['assignees'] = array_map('intval', (array) ($node['assignees'] ?? []));
                $node['cc'] = array_map('intval', (array) ($node['cc'] ?? []));
                if (!isset($node['timeout'])) {
                    $node['timeout'] = null;
                } elseif (is_array($node['timeout']) && isset($node['timeout']['escalate_to'])) {
                    $node['timeout']['escalate_to'] = (int) $node['timeout']['escalate_to'];
                }
                $flow['nodes'][$index] = $node;
            }
        }

        return $flow;
    }

    /** @param array<string, mixed> $flow */
    private function assertSemantics(array $flow): void
    {
        $nodes = FlowGraph::nodes($flow);
        $ids = [];
        $startCount = 0;
        $endKeys = [];
        foreach ($nodes as $node) {
            $id = $node['id'];
            if (isset($ids[$id])) {
                throw new ValidationException('流程节点编号重复：' . $id);
            }
            $ids[$id] = $node;
            if ($node['type'] === 'start') {
                $startCount++;
            }
            if ($node['type'] === 'end') {
                $endKeys[] = $id;
            }
            $this->assertNodeRule($node);
        }
        if ($startCount !== 1) {
            throw new ValidationException('流程必须且只能有一个开始节点');
        }
        if ($endKeys === []) {
            throw new ValidationException('流程至少需要一个结束节点');
        }

        foreach ($nodes as $node) {
            foreach (FlowGraph::nextKeys($node) as $nextKey) {
                if (!isset($ids[$nextKey])) {
                    throw new ValidationException('流程引用了不存在的节点：' . $nextKey);
                }
            }
        }
        $this->assertAcyclic($nodes);
        $startKey = $this->startKey($nodes);
        foreach ($nodes as $node) {
            $key = $node['id'];
            if (!FlowGraph::pathExists($flow, $startKey, $key)) {
                throw new ValidationException('流程节点从开始节点不可达：' . $key);
            }
            if ($node['type'] !== 'end') {
                $reachesEnd = false;
                foreach ($endKeys as $endKey) {
                    if (FlowGraph::pathExists($flow, $key, $endKey)) {
                        $reachesEnd = true;
                        break;
                    }
                }
                if (!$reachesEnd) {
                    throw new ValidationException('流程节点无法到达结束节点：' . $key);
                }
            }
            if ($node['type'] === 'parallel') {
                $joinKey = $node['join'];
                $join = $ids[$joinKey] ?? null;
                if (!is_array($join) || ($join['type'] ?? '') !== 'join') {
                    throw new ValidationException('并行节点指向的汇聚节点非法：' . $key);
                }
                if (FlowGraph::pathExistsAvoiding($flow, $startKey, $joinKey, $key)) {
                    throw new ValidationException('汇聚节点存在绕过并行节点的路径：' . $joinKey);
                }
                foreach ((array) $node['nexts'] as $branchKey) {
                    if (!FlowGraph::pathExists($flow, (string) $branchKey, $joinKey)) {
                        throw new ValidationException('并行分支无法到达汇聚节点：' . (string) $branchKey);
                    }
                    foreach ($endKeys as $endKey) {
                        if (FlowGraph::pathExistsAvoiding($flow, (string) $branchKey, $endKey, $joinKey)) {
                            throw new ValidationException('并行分支存在绕过汇聚的路径：' . (string) $branchKey);
                        }
                    }
                }
            }
        }
    }

    /** @param array<string, mixed> $node */
    private function assertNodeRule(array $node): void
    {
        $type = $node['type'];
        $key = $node['id'];
        if ($type === 'start' && !is_string($node['next'] ?? null)) {
            throw new ValidationException('开始节点缺少后继：' . $key);
        }
        if ($type === 'approve') {
            if (!is_string($node['next'] ?? null)) {
                throw new ValidationException('审批节点缺少后继：' . $key);
            }
            if (($node['mode'] ?? 'any') === 'ratio' && !is_int($node['ratio_percent'] ?? null)) {
                throw new ValidationException('比例会签节点缺少 ratio_percent：' . $key);
            }
            $timeout = $node['timeout'] ?? null;
            if (is_array($timeout) && ($timeout['action'] ?? '') === 'escalate' && !is_int($timeout['escalate_to'] ?? null)) {
                throw new ValidationException('自动升级节点缺少 escalate_to：' . $key);
            }
        }
        if ($type === 'condition' && (!is_array($node['branches'] ?? null) || !is_string($node['else_next'] ?? null))) {
            throw new ValidationException('条件分支节点缺少分支或兜底后继：' . $key);
        }
        if ($type === 'parallel' && (!is_array($node['nexts'] ?? null) || !is_string($node['join'] ?? null))) {
            throw new ValidationException('并行节点缺少分支或汇聚节点：' . $key);
        }
        if ($type === 'join' && !is_string($node['next'] ?? null)) {
            throw new ValidationException('汇聚节点缺少后继：' . $key);
        }
        if ($type === 'end' && FlowGraph::nextKeys($node) !== []) {
            throw new ValidationException('结束节点不能有后继：' . $key);
        }
    }

    /** @param list<array<string, mixed>> $nodes */
    private function assertAcyclic(array $nodes): void
    {
        $indegree = [];
        $edges = [];
        foreach ($nodes as $node) {
            $indegree[$node['id']] = 0;
        }
        foreach ($nodes as $node) {
            foreach (FlowGraph::nextKeys($node) as $nextKey) {
                if (!isset($indegree[$nextKey])) {
                    continue;
                }
                $indegree[$nextKey]++;
                $edges[$node['id']][] = $nextKey;
            }
        }
        $queue = [];
        foreach ($indegree as $key => $count) {
            if ($count === 0) {
                $queue[] = $key;
            }
        }
        $visited = 0;
        while ($queue !== []) {
            $key = array_shift($queue);
            if (!is_string($key)) {
                continue;
            }
            $visited++;
            foreach (($edges[$key] ?? []) as $nextKey) {
                $indegree[$nextKey]--;
                if ($indegree[$nextKey] === 0) {
                    $queue[] = $nextKey;
                }
            }
        }
        if ($visited !== count($nodes)) {
            throw new ValidationException('流程图存在循环');
        }
    }

    /** @param list<array<string, mixed>> $nodes */
    private function startKey(array $nodes): string
    {
        foreach ($nodes as $node) {
            if ($node['type'] === 'start') {
                return $node['id'];
            }
        }
        throw new ValidationException('流程必须且只能有一个开始节点');
    }
}
