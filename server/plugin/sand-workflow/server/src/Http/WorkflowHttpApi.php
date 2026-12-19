<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace SandWorkflow\Http;

use SandWorkflow\Exception\ConflictException;
use SandWorkflow\Exception\ForbiddenException;
use SandWorkflow\Exception\NotFoundException;
use SandWorkflow\Exception\ValidationException;
use SandWorkflow\Service\CallbackSigner;
use SandWorkflow\Service\WorkflowEngine;

/** 插件 REST 适配层：只解析路径、身份上下文和分页，业务规则全部留在 WorkflowEngine。 */
final class WorkflowHttpApi
{
    private const PREFIX = '/api/admin/v1/plugin/sand-workflow';

    public function __construct(private readonly WorkflowEngine $engine, private readonly CallbackSigner $signer = new CallbackSigner())
    {
    }

    /**
     * @param array<string, mixed> $query
     * @param array<string, mixed> $body
     * @param array<string, string> $headers
     * @return array{status: int, body: array<string, mixed>}
     */
    public function handle(string $method, string $path, array $query = [], array $body = [], array $headers = []): array
    {
        $requestId = $this->header($headers, 'X-Request-Id') ?: 'wf-' . bin2hex(random_bytes(12));
        try {
            $data = $this->dispatch(strtoupper($method), $this->normalizePath($path), $query, $body, $headers);
            return $this->success($data, $requestId);
        } catch (ValidationException $error) {
            return $this->failure(400, 'SAND_WORKFLOW_VALIDATION_FAILED', $error->getMessage(), $requestId);
        } catch (ForbiddenException $error) {
            return $this->failure(403, 'SAND_WORKFLOW_FORBIDDEN', $error->getMessage(), $requestId);
        } catch (NotFoundException $error) {
            return $this->failure(404, 'SAND_WORKFLOW_NOT_FOUND', $error->getMessage(), $requestId);
        } catch (ConflictException $error) {
            return $this->failure(409, 'SAND_WORKFLOW_STATE_CONFLICT', $error->getMessage(), $requestId);
        } catch (\Throwable) {
            return $this->failure(500, 'INTERNAL_ERROR', '系统出了点问题，请稍后再试', $requestId);
        }
    }

    /**
     * @param array<string, mixed> $query
     * @param array<string, mixed> $body
     * @param array<string, string> $headers
     */
    private function dispatch(string $method, string $path, array $query, array $body, array $headers): mixed
    {
        $orgId = $this->positiveHeader($headers, 'X-Org-Id', '组织上下文');
        $actorId = $this->positiveHeader($headers, 'X-Actor-Id', '操作人上下文');
        $limit = $this->limit($query);
        $cursor = $this->cursor($query);

        if ($method === 'GET' && $path === '/definitions') {
            return $this->page($this->engine->listDefinitions(
                $orgId,
                $limit + 1,
                $cursor,
                isset($query['keyword']) && is_string($query['keyword']) ? $query['keyword'] : '',
                isset($query['status']) ? $this->numberValue($query['status'], 'status') : null,
            ), $limit);
        }
        if ($method === 'POST' && $path === '/definitions') {
            $requestKey = $this->requestKey($headers);
            $flow = $this->arrayValue($body, 'flow');
            $created = $this->engine->createDefinition(
                $orgId,
                $this->textValue($body, 'code'),
                $this->textValue($body, 'name'),
                isset($body['description']) && is_string($body['description']) ? $body['description'] : null,
                $flow,
                $actorId,
                $requestKey,
            );
            return $this->idsOnly($created);
        }
        if (preg_match('#^/definitions/([0-9]+)$#', $path, $match) === 1) {
            $definitionId = (int) $match[1];
            if ($method === 'GET') {
                return $this->presentDetail($this->engine->definitionDetail($orgId, $definitionId));
            }
            if ($method === 'PUT' || $method === 'PATCH') {
                $detail = $this->engine->definitionDetail($orgId, $definitionId)['definition'];
                $expected = isset($body['version']) ? $this->numberValue($body['version'], 'version') : (int) $detail['version'];
                $row = $this->engine->updateDefinition(
                    $orgId,
                    $definitionId,
                    isset($body['name']) ? $this->textValue($body, 'name') : (string) $detail['name'],
                    array_key_exists('description', $body) && is_string($body['description']) ? $body['description'] : (is_string($detail['description']) ? $detail['description'] : null),
                    $expected,
                    $actorId,
                );
                return $this->presentRow($row);
            }
            if ($method === 'DELETE') {
                $this->requestKey($headers);
                $this->engine->deleteDefinition($orgId, $definitionId, $actorId);
                return ['deleted' => true];
            }
        }
        if (preg_match('#^/definitions/([0-9]+)/(enable|disable)$#', $path, $match) === 1 && $method === 'POST') {
            $this->requestKey($headers);
            $row = $this->engine->setDefinitionStatus($orgId, (int) $match[1], $match[2] === 'enable' ? 1 : 2, $actorId);
            return $this->presentRow($row);
        }
        if (preg_match('#^/definitions/([0-9]+)/versions$#', $path, $match) === 1) {
            $definitionId = (int) $match[1];
            if ($method === 'GET') {
                return $this->page($this->engine->listVersions($orgId, $definitionId, $limit + 1, $cursor), $limit);
            }
            if ($method === 'POST') {
                $detail = $this->engine->definitionDetail($orgId, $definitionId)['definition'];
                $created = $this->engine->publishDefinition(
                    $orgId,
                    (string) $detail['code'],
                    isset($body['name']) ? $this->textValue($body, 'name') : (string) $detail['name'],
                    array_key_exists('description', $body) && is_string($body['description']) ? $body['description'] : (is_string($detail['description']) ? $detail['description'] : null),
                    $this->arrayValue($body, 'flow'),
                    $actorId,
                    $this->requestKey($headers),
                    $definitionId,
                );
                return $this->idsOnly($created);
            }
        }
        if (preg_match('#^/definitions/([0-9]+)/versions/([0-9]+)$#', $path, $match) === 1 && $method === 'GET') {
            return $this->presentDetail($this->engine->versionDetail($orgId, (int) $match[1], (int) $match[2]));
        }
        if (preg_match('#^/definitions/([0-9]+)/versions/([0-9]+)/disable$#', $path, $match) === 1 && $method === 'POST') {
            $this->requestKey($headers);
            $this->engine->retireVersion($orgId, (int) $match[1], (int) $match[2], $actorId);
            return ['state' => 'retired'];
        }
        if ($method === 'GET' && $path === '/instances') {
            return $this->page($this->engine->listInstances(
                $orgId,
                $limit + 1,
                $cursor,
                isset($query['state']) && is_string($query['state']) ? $query['state'] : null,
                null,
            ), $limit);
        }
        if ($method === 'POST' && $path === '/instances') {
            $row = $this->engine->startInstance(
                $orgId,
                $this->numberValue($body['definition_id'] ?? 0, 'definition_id'),
                isset($body['version_id']) ? $this->numberValue($body['version_id'], 'version_id') : null,
                $this->arrayValue($body, 'variables', false),
                $this->textValue($body, 'title'),
                isset($body['business_type']) && is_string($body['business_type']) ? $body['business_type'] : '',
                isset($body['business_id']) && is_string($body['business_id']) ? $body['business_id'] : '',
                $actorId,
                $this->requestKey($headers),
            );
            return $this->presentRow($row);
        }
        if (preg_match('#^/instances/([0-9]+)$#', $path, $match) === 1 && $method === 'GET') {
            return $this->presentDetail($this->engine->instanceDetail($orgId, (int) $match[1]));
        }
        if (preg_match('#^/instances/([0-9]+)/timeline$#', $path, $match) === 1 && $method === 'GET') {
            return $this->timeline($this->engine->instanceDetail($orgId, (int) $match[1]));
        }
        if (preg_match('#^/instances/([0-9]+)/(withdrawals|terminations)$#', $path, $match) === 1 && $method === 'POST') {
            $comment = isset($body['comment']) && is_string($body['comment']) ? $body['comment'] : '';
            if ($match[2] === 'withdrawals') {
                $this->engine->withdraw($orgId, (int) $match[1], $actorId, $comment, $this->requestKey($headers));
                return ['state' => 'withdrawn'];
            }
            $this->engine->terminate($orgId, (int) $match[1], $actorId, $comment, $this->requestKey($headers));
            return ['state' => 'terminated'];
        }
        if ($method === 'GET' && $path === '/tasks') {
            $view = isset($query['view']) && is_string($query['view']) ? $query['view'] : 'todo';
            return $this->taskView($orgId, $actorId, $view, $limit, $cursor, $query);
        }
        if (preg_match('#^/tasks/([0-9]+)/(approvals|rejections|returns|transfers|add-signs)$#', $path, $match) === 1 && $method === 'POST') {
            return $this->act($orgId, $actorId, (int) $match[1], $match[2], $body, $headers);
        }
        if (preg_match('#^/copies/([0-9]+)/read$#', $path, $match) === 1 && $method === 'POST') {
            $this->engine->markCopyRead($orgId, (int) $match[1], $actorId);
            return ['read' => true];
        }
        if ($method === 'POST' && $path === '/events/verify') {
            $eventBody = $this->textValue($body, 'body');
            $secret = $this->textValue($body, 'secret');
            $headerInput = $this->arrayValue($body, 'headers');
            $verifyHeaders = [];
            foreach ($headerInput as $name => $value) {
                if (is_string($value)) {
                    $verifyHeaders[$name] = $value;
                }
            }
            return ['valid' => $this->signer->verify($eventBody, $verifyHeaders, $secret)];
        }

        throw new NotFoundException('接口不存在');
    }

    /**
     * @param array<string, mixed> $query
     * @return array<string, mixed>
     */
    private function taskView(int $orgId, int $actorId, string $view, int $limit, ?int $cursor, array $query): array
    {
        if ($view === 'todo') {
            return $this->withInstances($orgId, $this->page($this->engine->pendingTasks($orgId, $actorId, $limit + 1, $cursor), $limit));
        }
        if ($view === 'done') {
            return $this->withInstances($orgId, $this->page($this->engine->actedTasks($orgId, $actorId, $limit + 1, $cursor), $limit));
        }
        if ($view === 'mine') {
            $state = isset($query['state']) && is_string($query['state']) ? $query['state'] : null;
            return $this->page($this->engine->listInstances($orgId, $limit + 1, $cursor, $state, $actorId), $limit);
        }
        if ($view === 'cc') {
            $unread = isset($query['unread']) && in_array((string) $query['unread'], ['1', 'true'], true);
            return $this->withInstances($orgId, $this->page($this->engine->copiesOf($orgId, $actorId, $limit + 1, $cursor, $unread), $limit));
        }
        throw new ValidationException('审批视图非法');
    }

    /**
     * @param array{items: list<array<string, mixed>>, next_cursor: string|null} $page
     * @return array{items: list<array<string, mixed>>, next_cursor: string|null}
     */
    private function withInstances(int $orgId, array $page): array
    {
        $ids = [];
        foreach ($page['items'] as $row) {
            if (isset($row['instance_id']) && preg_match('/^[0-9]+$/', (string) $row['instance_id']) === 1) {
                $ids[] = (int) $row['instance_id'];
            }
        }
        $instances = [];
        foreach ($this->engine->instancesByIds($orgId, $ids) as $instance) {
            $instances[(string) $instance['id']] = $instance;
        }
        foreach ($page['items'] as $index => $row) {
            $instance = $instances[(string) ($row['instance_id'] ?? '')] ?? null;
            if (!is_array($instance)) {
                continue;
            }
            $row['instance_title'] = (string) ($instance['title'] ?? '');
            $row['instance_state'] = (string) ($instance['state'] ?? '');
            $row['business_type'] = (string) ($instance['business_type'] ?? '');
            $row['business_id'] = (string) ($instance['business_id'] ?? '');
            $page['items'][$index] = $row;
        }

        return $page;
    }

    /**
     * @param array<string, mixed> $body
     * @param array<string, string> $headers
     * @return array<string, mixed>
     */
    private function act(int $orgId, int $actorId, int $taskId, string $action, array $body, array $headers): array
    {
        $comment = isset($body['comment']) && is_string($body['comment']) ? $body['comment'] : '';
        $requestKey = $this->requestKey($headers);
        if ($action === 'approvals') {
            $this->engine->approve($orgId, $taskId, $actorId, $comment, $requestKey);
            return ['state' => 'approved'];
        }
        if ($action === 'rejections') {
            $this->engine->reject($orgId, $taskId, $actorId, $comment, $requestKey);
            return ['state' => 'rejected'];
        }
        if ($action === 'returns') {
            $this->engine->returnBack($orgId, $taskId, $actorId, $this->textValue($body, 'target_node'), $comment, $requestKey);
            return ['state' => 'returned'];
        }
        if ($action === 'transfers') {
            $this->engine->transfer($orgId, $taskId, $actorId, $this->numberValue($body['target_user_id'] ?? 0, 'target_user_id'), $comment, $requestKey);
            return ['state' => 'transferred'];
        }
        $targets = $body['target_user_ids'] ?? null;
        if (!is_array($targets)) {
            throw new ValidationException('缺少加签人列表');
        }
        $targetUserIds = [];
        foreach ($targets as $target) {
            if (!is_int($target) && !(is_string($target) && preg_match('/^[0-9]+$/', $target) === 1)) {
                throw new ValidationException('加签人编号必须是正整数');
            }
            $targetUserIds[] = (int) $target;
        }
        $this->engine->addSign($orgId, $taskId, $actorId, $targetUserIds, $comment, $requestKey);
        return ['state' => 'pending'];
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return array{items: list<array<string, mixed>>, next_cursor: string|null}
     */
    private function page(array $rows, int $limit): array
    {
        $hasMore = count($rows) > $limit;
        if ($hasMore) {
            array_pop($rows);
        }
        $items = array_map(fn (array $row): array => $this->presentRow($row), $rows);
        $last = $rows === [] ? null : ($rows[count($rows) - 1]['id'] ?? null);

        return [
            'items' => $items,
            'next_cursor' => $hasMore && $last !== null ? (string) $last : null,
        ];
    }

    /**
     * @param array<string, mixed> $detail
     * @return array<string, mixed>
     */
    private function presentDetail(array $detail): array
    {
        return $this->presentValue($detail);
    }

    /**
     * @param array<string, mixed> $detail
     * @return array{items: list<array<string, mixed>>}
     */
    private function timeline(array $detail): array
    {
        $tasks = [];
        foreach ($detail['tasks'] as $task) {
            if (is_array($task)) {
                $tasks[(string) ($task['id'] ?? '')] = $task;
            }
        }
        $items = [];
        foreach ($detail['records'] as $record) {
            if (!is_array($record)) {
                continue;
            }
            $task = $tasks[(string) ($record['task_id'] ?? '')] ?? [];
            $items[] = [
                'kind' => 'record',
                'id' => $record['id'] ?? null,
                'node_key' => $task['node_key'] ?? '',
                'node_name' => $task['node_name'] ?? '',
                'action' => $record['action'] ?? '',
                'actor_id' => $record['actor_id'] ?? null,
                'comment' => $record['comment'] ?? null,
                'create_time' => $record['create_time'] ?? null,
            ];
        }
        foreach ($detail['tasks'] as $task) {
            if (!is_array($task)) {
                continue;
            }
            $items[] = [
                'kind' => 'task',
                'id' => $task['id'] ?? null,
                'node_key' => $task['node_key'] ?? '',
                'node_name' => $task['node_name'] ?? '',
                'action' => $task['state'] ?? '',
                'actor_id' => $task['acted_by'] ?? $task['assignee_id'] ?? null,
                'comment' => $task['comment'] ?? null,
                'create_time' => $task['create_time'] ?? null,
            ];
        }
        foreach ($detail['copies'] as $copy) {
            if (!is_array($copy)) {
                continue;
            }
            $items[] = [
                'kind' => 'copy',
                'id' => $copy['id'] ?? null,
                'node_key' => $copy['node_key'] ?? '',
                'node_name' => $copy['node_name'] ?? '',
                'action' => 'cc',
                'actor_id' => $copy['recipient_id'] ?? null,
                'comment' => null,
                'create_time' => $copy['create_time'] ?? null,
            ];
        }
        usort($items, static fn (array $left, array $right): int => ((int) ($left['id'] ?? 0)) <=> ((int) ($right['id'] ?? 0)));

        return ['items' => $this->presentValue($items)];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function presentRow(array $row): array
    {
        return $this->presentValue($row);
    }

    /**
     * @param array<string, mixed> $result
     * @return array<string, string|int>
     */
    private function idsOnly(array $result): array
    {
        return [
            'definition_id' => (string) $result['definition_id'],
            'version_id' => (string) $result['version_id'],
            'revision' => (int) $result['revision'],
        ];
    }

    private function presentValue(mixed $value, string $key = ''): mixed
    {
        if (!is_array($value)) {
            if (is_int($value) && $this->isIdKey($key)) {
                return (string) $value;
            }
            return $value;
        }
        $result = [];
        foreach ($value as $childKey => $child) {
            if (is_int($child) && is_string($childKey) && $this->isIdKey($childKey)) {
                $result[$childKey] = (string) $child;
                continue;
            }
            if (is_array($child) && is_string($childKey) && in_array($childKey, ['assignees', 'cc', 'target_user_ids'], true)) {
                $result[$childKey] = array_map(static fn (mixed $item): mixed => is_int($item) ? (string) $item : $item, $child);
                continue;
            }
            $result[$childKey] = is_array($child) ? $this->presentValue($child, is_string($childKey) ? $childKey : '') : $child;
        }

        return $result;
    }

    private function isIdKey(string $key): bool
    {
        return $key === 'id' || str_ends_with($key, '_id') || str_ends_with($key, '_by');
    }

    private function normalizePath(string $path): string
    {
        $path = '/' . trim($path, '/');
        if (str_starts_with($path, self::PREFIX)) {
            $path = substr($path, strlen(self::PREFIX));
        }

        return $path === '' ? '/' : $path;
    }

    /** @param array<string, mixed> $query */
    private function limit(array $query): int
    {
        $limit = isset($query['limit']) ? $this->numberValue($query['limit'], 'limit') : 20;
        if ($limit < 1 || $limit > 100) {
            throw new ValidationException('分页大小必须在 1 到 100 之间');
        }

        return $limit;
    }

    /** @param array<string, mixed> $query */
    private function cursor(array $query): ?int
    {
        if (!isset($query['cursor']) || $query['cursor'] === '') {
            return null;
        }

        return $this->numberValue($query['cursor'], 'cursor');
    }

    /** @param array<string, string> $headers */
    private function positiveHeader(array $headers, string $name, string $label): int
    {
        $value = $this->header($headers, $name);
        if ($value === null || preg_match('/^[0-9]+$/', $value) !== 1 || (int) $value <= 0) {
            throw new ForbiddenException('缺少可信' . $label);
        }

        return (int) $value;
    }

    /** @param array<string, string> $headers */
    private function requestKey(array $headers): string
    {
        $value = $this->header($headers, 'Idempotency-Key');
        if ($value === null || strlen($value) > 128) {
            throw new ValidationException('缺少合法幂等键 Idempotency-Key');
        }

        return $value;
    }

    /** @param array<string, string> $headers */
    private function header(array $headers, string $name): ?string
    {
        foreach ($headers as $headerName => $value) {
            if (strcasecmp((string) $headerName, $name) === 0) {
                return trim($value);
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    private function arrayValue(array $body, string $key, bool $required = true): array
    {
        $value = $body[$key] ?? null;
        if (!is_array($value)) {
            if (!$required) {
                return [];
            }
            throw new ValidationException('缺少对象参数：' . $key);
        }

        return $value;
    }

    /** @param array<string, mixed> $body */
    private function textValue(array $body, string $key): string
    {
        $value = $body[$key] ?? null;
        if (!is_string($value) || trim($value) === '') {
            throw new ValidationException('缺少字符串参数：' . $key);
        }

        return trim($value);
    }

    private function numberValue(mixed $value, string $key): int
    {
        if (!is_int($value) && !(is_string($value) && preg_match('/^[0-9]+$/', $value) === 1)) {
            throw new ValidationException('缺少正整数参数：' . $key);
        }

        return (int) $value;
    }

    /** @return array{status: int, body: array<string, mixed>} */
    private function success(mixed $data, string $requestId): array
    {
        return ['status' => 200, 'body' => ['code' => 'OK', 'message' => '操作成功', 'data' => $data, 'request_id' => $requestId]];
    }

    /** @return array{status: int, body: array<string, mixed>} */
    private function failure(int $status, string $code, string $message, string $requestId): array
    {
        return ['status' => $status, 'body' => ['code' => $code, 'message' => $message, 'fields' => new \stdClass(), 'request_id' => $requestId]];
    }
}
