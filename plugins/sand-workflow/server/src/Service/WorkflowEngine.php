<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace SandWorkflow\Service;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use SandWorkflow\Contract\Clock;
use SandWorkflow\Contract\IdGenerator;
use SandWorkflow\Exception\ConflictException;
use SandWorkflow\Exception\ForbiddenException;
use SandWorkflow\Exception\NotFoundException;
use SandWorkflow\Exception\ValidationException;
use SandWorkflow\Infra\WorkflowStore;

final class WorkflowEngine
{
    private readonly FlowSchemaValidator $validator;
    private readonly BranchPicker $picker;

    public function __construct(
        private readonly Connection $connection,
        private readonly WorkflowStore $store,
        private readonly IdGenerator $ids,
        private readonly Clock $clock,
        ?FlowSchemaValidator $validator = null,
        ?BranchPicker $picker = null,
    ) {
        $this->validator = $validator ?? new FlowSchemaValidator();
        $this->picker = $picker ?? new BranchPicker();
    }

    /**
     * @param array<string, mixed> $flow
     * @return array{definition_id: int, version_id: int, revision: int}
     */
    public function publishDefinition(
        int $orgId,
        string $code,
        string $name,
        ?string $description,
        array $flow,
        int $actorId,
        string $requestId,
        ?int $definitionId = null,
    ): array {
        $this->assertPositive($orgId, '组织号');
        $this->assertPositive($actorId, '操作人');
        $this->assertText($code, 80, '流程编码');
        $this->assertText($name, 120, '流程名称');
        $this->assertText($requestId, 128, '幂等键');
        $normalized = $this->validator->validate($flow);
        $schemaJson = $this->encodeJson($normalized);
        $checksum = hash('sha256', $schemaJson);
        $time = $this->nowText();

        try {
            return $this->connection->transactional(function () use ($orgId, $code, $name, $description, $schemaJson, $checksum, $actorId, $requestId, $definitionId, $time): array {
                $definition = $definitionId === null
                    ? $this->store->findDefinitionByCode($orgId, $code)
                    : $this->store->lockDefinition($orgId, $definitionId);
                if ($definition !== null && (string) $definition['code'] !== $code) {
                    throw new ValidationException('流程编码与路径中的定义不一致');
                }
                if ($definition === null && $definitionId !== null) {
                    throw new NotFoundException('流程定义不存在');
                }
                if ($definition === null) {
                    $definitionId = $this->ids->next();
                    $this->store->insertDefinition([
                        'id' => $definitionId,
                        'org_id' => $orgId,
                        'code' => $code,
                        'name' => $name,
                        'description' => $description,
                        'status' => 1,
                        'current_version_id' => null,
                        'created_by' => $actorId,
                        'updated_by' => null,
                        'version' => 1,
                        'create_time' => $time,
                        'update_time' => null,
                        'delete_time' => null,
                    ]);
                    $definition = $this->store->lockDefinition($orgId, $definitionId);
                } else {
                    $definitionId = $this->asInt($definition['id']);
                    $definition = $this->store->lockDefinition($orgId, $definitionId);
                }
                if ($definition === null) {
                    throw new NotFoundException('流程定义不存在');
                }

                $repeat = $this->store->findVersionByRequest($orgId, $definitionId, $requestId);
                if ($repeat !== null) {
                    if ((string) ($repeat['checksum'] ?? '') !== $checksum) {
                        throw new ConflictException('同一个幂等键不能发布不同流程内容');
                    }
                    return [
                        'definition_id' => $definitionId,
                        'version_id' => $this->asInt($repeat['id']),
                        'revision' => $this->asInt($repeat['revision']),
                    ];
                }

                $revision = $this->store->nextRevision($orgId, $definitionId);
                $versionId = $this->ids->next();
                $this->store->insertVersion([
                    'id' => $versionId,
                    'org_id' => $orgId,
                    'definition_id' => $definitionId,
                    'revision' => $revision,
                    'schema_json' => $schemaJson,
                    'checksum' => $checksum,
                    'request_id' => $requestId,
                    'state' => 'published',
                    'published_by' => $actorId,
                    'publish_time' => $time,
                    'create_time' => $time,
                    'update_time' => null,
                    'delete_time' => null,
                ]);
                $changed = $this->store->updateDefinitionVersion(
                    $orgId,
                    $definitionId,
                    $versionId,
                    $this->asInt($definition['version']),
                    $actorId,
                    $time,
                );
                if (!$changed) {
                    throw new ConflictException('流程定义刚被其他人修改，请重新发布');
                }

                return ['definition_id' => $definitionId, 'version_id' => $versionId, 'revision' => $revision];
            });
        } catch (UniqueConstraintViolationException) {
            throw new ConflictException('流程编码或发布幂等键已经存在');
        }
    }

    /**
     * @param array<array-key, mixed> $variables
     * @return array<string, mixed>
     */
    public function startInstance(
        int $orgId,
        int $definitionId,
        ?int $versionId,
        array $variables,
        string $title,
        string $businessType,
        string $businessId,
        int $startedBy,
        string $requestId,
    ): array {
        $this->assertPositive($orgId, '组织号');
        $this->assertPositive($definitionId, '流程定义号');
        $this->assertPositive($startedBy, '发起人');
        $this->assertText($title, 150, '流程标题');
        $this->assertText($requestId, 128, '幂等键');
        if (strlen($businessType) > 64 || strlen($businessId) > 128) {
            throw new ValidationException('业务标识过长');
        }

        try {
            return $this->connection->transactional(function () use ($orgId, $definitionId, $versionId, $variables, $title, $businessType, $businessId, $startedBy, $requestId): array {
                $repeat = $this->store->findInstanceByRequest($orgId, $startedBy, $requestId);
                $definition = $this->store->findDefinition($orgId, $definitionId);
                if ($definition === null || $this->asInt($definition['status']) !== 1) {
                    throw new NotFoundException('流程定义不存在或已停用');
                }
                $useVersionId = $versionId ?? $this->asInt($definition['current_version_id'] ?? 0);
                if ($useVersionId <= 0) {
                    throw new ValidationException('流程还没有发布版本');
                }
                $version = $this->store->findVersion($orgId, $useVersionId);
                if ($version === null || $this->asInt($version['definition_id']) !== $definitionId || ($version['state'] ?? '') !== 'published') {
                    throw new NotFoundException('流程发布版本不存在');
                }
                if ($repeat !== null) {
                    $this->assertSameStart($repeat, $definitionId, $useVersionId, $variables, $title, $businessType, $businessId);
                    return $repeat;
                }
                $flow = $this->decodeJson((string) $version['schema_json']);
                $startKey = $this->startKey($flow);
                $time = $this->nowText();
                $instanceId = $this->ids->next();
                $this->store->insertInstance([
                    'id' => $instanceId,
                    'org_id' => $orgId,
                    'definition_id' => $definitionId,
                    'version_id' => $useVersionId,
                    'title' => $title,
                    'variables_json' => $this->encodeJson($variables),
                    'state' => 'running',
                    'business_type' => $businessType,
                    'business_id' => $businessId,
                    'request_id' => $requestId,
                    'started_by' => $startedBy,
                    'ended_time' => null,
                    'version' => 1,
                    'create_time' => $time,
                    'update_time' => null,
                    'delete_time' => null,
                ]);
                $tokenId = $this->ids->next();
                $this->store->insertToken([
                    'id' => $tokenId,
                    'org_id' => $orgId,
                    'instance_id' => $instanceId,
                    'node_key' => $startKey,
                    'branch_key' => 'root',
                    'epoch' => 1,
                    'state' => 'active',
                    'parent_id' => null,
                    'join_key' => null,
                    'path_json' => $this->encodeJson([$startKey]),
                    'version' => 1,
                    'create_time' => $time,
                    'update_time' => null,
                    'delete_time' => null,
                ]);
                $this->writeEvent($orgId, $instanceId, 'instance_started', 'instance:' . $instanceId . ':started', [
                    'definition_id' => (string) $definitionId,
                    'version_id' => (string) $useVersionId,
                    'started_by' => (string) $startedBy,
                ]);
                $this->advance($orgId, $instanceId, $flow, $variables);
                $created = $this->store->findInstance($orgId, $instanceId);
                if ($created === null) {
                    throw new NotFoundException('流程实例创建后不可读');
                }

                return $created;
            });
        } catch (UniqueConstraintViolationException) {
            $repeat = $this->store->findInstanceByRequest($orgId, $startedBy, $requestId);
            if ($repeat !== null) {
                $this->assertSameStart($repeat, $definitionId, $versionId, $variables, $title, $businessType, $businessId);
                return $repeat;
            }
            throw new ConflictException('流程发起幂等键已经存在');
        }
    }

    public function approve(int $orgId, int $taskId, int $actorId, string $comment, string $requestId): void
    {
        $task = $this->mustTask($orgId, $taskId);
        if ($this->isRepeat($orgId, $requestId, $taskId, 'approve')) {
            return;
        }
        $instanceId = $this->asInt($task['instance_id']);
        $this->locked($orgId, $instanceId, function (array $instance) use ($orgId, $taskId, $actorId, $comment, $requestId): void {
            $this->approveInside($orgId, $instance, $taskId, $actorId, $comment, $requestId, false);
        });
    }

    public function transfer(int $orgId, int $taskId, int $actorId, int $targetUserId, string $comment, string $requestId): void
    {
        $this->assertPositive($targetUserId, '接收人');
        $task = $this->mustTask($orgId, $taskId);
        if ($this->isRepeat($orgId, $requestId, $taskId, 'transfer')) {
            return;
        }
        $instanceId = $this->asInt($task['instance_id']);
        $this->locked($orgId, $instanceId, function (array $instance) use ($orgId, $taskId, $actorId, $targetUserId, $comment, $requestId): void {
            $this->assertRunning($instance);
            $taskRow = $this->mustTask($orgId, $taskId);
            $this->assertTaskOpen($taskRow, $actorId);
            $this->transferInside($orgId, $instance, $taskRow, $actorId, $targetUserId, $comment, $requestId);
        });
    }

    public function returnBack(int $orgId, int $taskId, int $actorId, string $targetNode, string $comment, string $requestId): void
    {
        $this->assertText($targetNode, 80, '退回节点');
        $task = $this->mustTask($orgId, $taskId);
        if ($this->isRepeat($orgId, $requestId, $taskId, 'return')) {
            return;
        }
        $instanceId = $this->asInt($task['instance_id']);
        $this->locked($orgId, $instanceId, function (array $instance) use ($orgId, $taskId, $actorId, $targetNode, $comment, $requestId): void {
            $this->assertRunning($instance);
            $taskRow = $this->mustTask($orgId, $taskId);
            $this->assertTaskOpen($taskRow, $actorId);
            $this->assertFreshAction($orgId, $requestId, $taskId, 'return');
            $flow = $this->flowOf($instance);
            $currentKey = (string) $taskRow['node_key'];
            $target = FlowGraph::node($flow, $targetNode);
            if (($target['type'] ?? '') !== 'approve') {
                throw new ValidationException('只能退回到审批节点');
            }
            if (!FlowGraph::pathExists($flow, $targetNode, $currentKey)) {
                throw new ValidationException('目标节点不是当前节点的前置节点');
            }
            $token = $this->store->findToken($orgId, $this->asInt($taskRow['token_id']));
            if ($token === null) {
                throw new NotFoundException('流程游标不存在');
            }
            $returnPath = $this->returnPath($flow, $token, $targetNode, $currentKey);
            $time = $this->nowText();
            $this->insertRecord($orgId, $this->asInt($instance['id']), $taskId, 'return', $actorId, null, $targetNode, $comment, $requestId);
            $this->store->updateTask($orgId, $taskId, [
                'state' => 'returned',
                'acted_by' => $actorId,
                'acted_time' => $time,
                'comment' => $comment,
            ], $time);
            $this->store->closePendingTasks($orgId, $this->asInt($taskRow['token_id']), 'cancelled', $taskId, $actorId, $time);
            $epoch = $this->asInt($taskRow['epoch']) + 1;
            $this->store->updateToken($orgId, $this->asInt($taskRow['token_id']), [
                'node_key' => $targetNode,
                'epoch' => $epoch,
                'state' => 'active',
                'path_json' => $this->encodeJson($returnPath),
            ], $time);
            $this->writeEvent($orgId, $this->asInt($instance['id']), 'node_returned', 'instance:' . $this->asInt($instance['id']) . ':task:' . $taskId . ':returned', [
                'from_node' => $currentKey,
                'target_node' => $targetNode,
                'actor_id' => (string) $actorId,
            ]);
            $variables = $this->decodeJson((string) $instance['variables_json']);
            $this->advance($orgId, $this->asInt($instance['id']), $flow, $variables);
        });
    }

    public function withdraw(int $orgId, int $instanceId, int $actorId, string $comment, string $requestId): void
    {
        if ($this->isRepeat($orgId, $requestId, null, 'withdraw')) {
            return;
        }
        $this->locked($orgId, $instanceId, function (array $instance) use ($orgId, $actorId, $comment, $requestId): void {
            $this->assertRunning($instance);
            if ($this->asInt($instance['started_by']) !== $actorId) {
                throw new ForbiddenException('只有发起人才能撤回流程');
            }
            $this->assertFreshAction($orgId, $requestId, null, 'withdraw');
            $this->closeInstance($orgId, $instance, 'withdrawn', 'withdraw', $actorId, $comment, $requestId);
        });
    }

    public function terminate(int $orgId, int $instanceId, int $actorId, string $comment, string $requestId): void
    {
        if ($this->isRepeat($orgId, $requestId, null, 'terminate')) {
            return;
        }
        $this->locked($orgId, $instanceId, function (array $instance) use ($orgId, $actorId, $comment, $requestId): void {
            $this->assertRunning($instance);
            $this->assertPositive($actorId, '操作人');
            $this->assertFreshAction($orgId, $requestId, null, 'terminate');
            $this->closeInstance($orgId, $instance, 'terminated', 'terminate', $actorId, $comment, $requestId);
        });
    }

    /** @return array{reminded: int, escalated: int, approved: int} */
    public function scanTimeouts(int $orgId, int $limit = 100): array
    {
        $this->assertPositive($orgId, '组织号');
        $due = $this->store->dueTasks($orgId, $this->nowText(), $limit);
        $result = ['reminded' => 0, 'escalated' => 0, 'approved' => 0];
        foreach ($due as $task) {
            $taskId = $this->asInt($task['id']);
            $instanceId = $this->asInt($task['instance_id']);
            $this->locked($orgId, $instanceId, function (array $instance) use ($orgId, $taskId, &$result): void {
                if (($instance['state'] ?? '') !== 'running') {
                    return;
                }
                $taskRow = $this->store->findTask($orgId, $taskId);
                if ($taskRow === null || ($taskRow['state'] ?? '') !== 'pending') {
                    return;
                }
                $time = $this->nowText();
                $dueTime = (string) ($taskRow['due_time'] ?? '');
                if ($dueTime === '' || $dueTime > $time) {
                    return;
                }
                $action = (string) $taskRow['timeout_action'];
                if ($action === 'remind') {
                    if (($taskRow['reminded_time'] ?? null) !== null) {
                        return;
                    }
                    $this->store->updateTask($orgId, $taskId, ['reminded_time' => $time], $time);
                    $this->writeEvent($orgId, $this->asInt($instance['id']), 'task_reminded', 'task:' . $taskId . ':remind:' . $dueTime, [
                        'task_id' => (string) $taskId,
                        'assignee_id' => (string) $taskRow['assignee_id'],
                    ]);
                    $result['reminded']++;
                    return;
                }
                if ($action === 'escalate') {
                    $target = $this->asInt($taskRow['escalate_to'] ?? 0);
                    if ($target <= 0 || $target === $this->asInt($taskRow['assignee_id'])) {
                        return;
                    }
                    $requestId = 'auto-escalate:' . $taskId . ':' . $dueTime;
                    if ($this->store->findRecordByRequest($orgId, $requestId) !== null) {
                        return;
                    }
                    $this->transferInside($orgId, $instance, $taskRow, 0, $target, '超时自动升级', $requestId);
                    $result['escalated']++;
                    return;
                }
                if ($action === 'approve') {
                    $requestId = 'auto-approve:' . $taskId . ':' . $dueTime;
                    if ($this->store->findRecordByRequest($orgId, $requestId) !== null) {
                        return;
                    }
                    $this->approveInside($orgId, $instance, $taskId, 0, '超时自动通过', $requestId, true);
                    $result['approved']++;
                }
            });
        }

        return $result;
    }

    /** @return list<array<string, mixed>> */
    public function listInstances(int $orgId, int $limit = 50): array
    {
        $this->assertPositive($orgId, '组织号');

        return $this->store->instancesOf($orgId, $limit);
    }

    /** @return list<array<string, mixed>> */
    public function pendingTasks(int $orgId, int $assigneeId, int $limit = 50): array
    {
        $this->assertPositive($orgId, '组织号');
        $this->assertPositive($assigneeId, '审批人');

        return $this->store->pendingTasksOf($orgId, $assigneeId, $limit);
    }

    public function transferUserTasks(int $orgId, int $fromUserId, int $toUserId, int $operatorId, string $requestPrefix): int
    {
        $this->assertPositive($orgId, '组织号');
        $this->assertPositive($fromUserId, '移交人');
        $this->assertPositive($toUserId, '接收人');
        $this->assertPositive($operatorId, '操作人');
        if ($fromUserId === $toUserId) {
            throw new ValidationException('移交人和接收人不能相同');
        }
        $this->assertText($requestPrefix, 80, '交接幂等前缀');
        $moved = 0;
        foreach ($this->store->pendingTasksOf($orgId, $fromUserId, 500) as $task) {
            $taskId = $this->asInt($task['id']);
            $requestId = $requestPrefix . ':' . $taskId;
            if ($this->store->findRecordByRequest($orgId, $requestId) !== null) {
                continue;
            }
            $instanceId = $this->asInt($task['instance_id']);
            $this->locked($orgId, $instanceId, function (array $instance) use ($orgId, $taskId, $fromUserId, $operatorId, $toUserId, $requestId, &$moved): void {
                if (($instance['state'] ?? '') !== 'running') {
                    return;
                }
                $taskRow = $this->mustTask($orgId, $taskId);
                if (($taskRow['state'] ?? '') !== 'pending' || $this->asInt($taskRow['assignee_id']) !== $fromUserId) {
                    return;
                }
                $this->transferInside($orgId, $instance, $taskRow, $operatorId, $toUserId, '用户交接转审', $requestId);
                $moved++;
            });
        }

        return $moved;
    }

    /** @return array<string, mixed>|null */
    public function findInstance(int $orgId, int $instanceId): ?array
    {
        return $this->store->findInstance($orgId, $instanceId);
    }

    /** @return array{instance: array<string, mixed>, tasks: list<array<string, mixed>>, records: list<array<string, mixed>>} */
    public function instanceDetail(int $orgId, int $instanceId): array
    {
        $instance = $this->store->findInstance($orgId, $instanceId);
        if ($instance === null) {
            throw new NotFoundException('流程实例不存在');
        }

        return [
            'instance' => $instance,
            'tasks' => $this->store->tasksOfInstance($orgId, $instanceId),
            'records' => $this->store->recordsOfInstance($orgId, $instanceId),
        ];
    }

    /** @param array<string, mixed> $instance */
    private function approveInside(int $orgId, array $instance, int $taskId, int $actorId, string $comment, string $requestId, bool $system): void
    {
        $this->assertRunning($instance);
        $taskRow = $this->mustTask($orgId, $taskId);
        if (!$system) {
            $this->assertTaskOpen($taskRow, $actorId);
        } elseif (($taskRow['state'] ?? '') !== 'pending') {
            throw new ConflictException('任务已经被处理');
        }
        $action = $system ? 'auto_approve' : 'approve';
        $this->assertFreshAction($orgId, $requestId, $taskId, $action);
        $time = $this->nowText();
        $this->insertRecord($orgId, $this->asInt($instance['id']), $taskId, $action, $actorId, null, null, $comment, $requestId);
        $this->store->updateTask($orgId, $taskId, [
            'state' => 'approved',
            'acted_by' => $actorId,
            'acted_time' => $time,
            'comment' => $comment,
        ], $time);
        $flow = $this->flowOf($instance);
        if ($this->approvalComplete($orgId, $taskRow, $flow)) {
            $this->completeNode($orgId, $instance, $taskRow, $actorId, $flow);
        }
    }

    /** @param array<string, mixed> $taskRow @param array<string, mixed> $flow */
    private function approvalComplete(int $orgId, array $taskRow, array $flow): bool
    {
        $node = FlowGraph::node($flow, (string) $taskRow['node_key']);
        $mode = (string) ($taskRow['sign_mode'] ?? 'any');
        if ($mode === 'any') {
            return true;
        }
        $assignees = array_values(array_unique(array_map('intval', (array) ($node['assignees'] ?? []))));
        if ($assignees === []) {
            throw new ValidationException('审批节点缺少审批人');
        }
        $tasks = $this->store->tasksOfToken($orgId, $this->asInt($taskRow['token_id']));
        $epoch = $this->asInt($taskRow['epoch']);
        $approved = [];
        foreach ($tasks as $row) {
            if (($row['state'] ?? '') === 'approved' && $this->asInt($row['epoch']) === $epoch && (string) $row['node_key'] === (string) $taskRow['node_key']) {
                $approved[(string) $row['seat_key']] = true;
            }
        }
        if ($mode === 'all') {
            return count($approved) >= count($assignees);
        }
        $percent = $this->asInt($taskRow['ratio_percent'] ?? 100);

        return count($approved) * 100 >= $percent * count($assignees);
    }

    /** @param array<string, mixed> $instance @param array<string, mixed> $taskRow @param array<string, mixed> $flow */
    private function completeNode(int $orgId, array $instance, array $taskRow, int $actorId, array $flow): void
    {
        $time = $this->nowText();
        $tokenId = $this->asInt($taskRow['token_id']);
        $this->store->closePendingTasks($orgId, $tokenId, 'cancelled', $this->asInt($taskRow['id']), $actorId, $time);
        $node = FlowGraph::node($flow, (string) $taskRow['node_key']);
        $nextKey = (string) ($node['next'] ?? '');
        if ($nextKey === '') {
            throw new ValidationException('审批节点缺少后继');
        }
        $token = $this->store->findToken($orgId, $tokenId);
        if ($token === null) {
            throw new NotFoundException('流程游标不存在');
        }
        $this->store->updateToken($orgId, $tokenId, ['node_key' => $nextKey, 'state' => 'active', 'path_json' => $this->pathWith($token, $nextKey)], $time);
        $instanceId = $this->asInt($instance['id']);
        $this->writeEvent($orgId, $instanceId, 'node_completed', 'instance:' . $instanceId . ':token:' . $tokenId . ':node:' . $taskRow['node_key'] . ':completed:' . $taskRow['epoch'], [
            'node_key' => (string) $taskRow['node_key'],
            'actor_id' => (string) $actorId,
        ]);
        $this->writeEvent($orgId, $instanceId, 'node_entered', 'instance:' . $instanceId . ':token:' . $tokenId . ':node:' . $nextKey . ':entered:' . $taskRow['epoch'], [
            'node_key' => $nextKey,
        ]);
        $variables = $this->decodeJson((string) $instance['variables_json']);
        $this->advance($orgId, $instanceId, $flow, $variables);
    }

    /** @param array<string, mixed> $instance @param array<string, mixed> $taskRow */
    private function transferInside(int $orgId, array $instance, array $taskRow, int $actorId, int $targetUserId, string $comment, string $requestId): void
    {
        $this->assertFreshAction($orgId, $requestId, $this->asInt($taskRow['id']), $actorId === 0 ? 'escalate' : 'transfer');
        $tokenId = $this->asInt($taskRow['token_id']);
        if ($this->asInt($taskRow['assignee_id']) === $targetUserId) {
            throw new ConflictException('接收人已经是当前处理人');
        }
        $time = $this->nowText();
        $taskId = $this->asInt($taskRow['id']);
        $action = $actorId === 0 ? 'escalate' : 'transfer';
        $this->insertRecord($orgId, $this->asInt($instance['id']), $taskId, $action, $actorId, $targetUserId, null, $comment, $requestId);
        $this->store->updateTask($orgId, $taskId, [
            'state' => 'transferred',
            'acted_by' => $actorId,
            'acted_time' => $time,
            'comment' => $comment,
        ], $time);
        $replacementTaskId = $this->ids->next();
        $this->store->insertTask([
            'id' => $replacementTaskId,
            'org_id' => $orgId,
            'instance_id' => $this->asInt($instance['id']),
            'token_id' => $tokenId,
            'node_key' => (string) $taskRow['node_key'],
            'node_name' => (string) $taskRow['node_name'],
            'epoch' => $this->asInt($taskRow['epoch']),
            'sign_mode' => (string) $taskRow['sign_mode'],
            'ratio_percent' => $taskRow['ratio_percent'] === null ? null : $this->asInt($taskRow['ratio_percent']),
            'assignee_id' => $targetUserId,
            'seat_key' => (string) $taskRow['seat_key'],
            'state' => 'pending',
            'timeout_action' => $actorId === 0 ? 'none' : (string) $taskRow['timeout_action'],
            'due_time' => $actorId === 0 ? null : $taskRow['due_time'],
            'reminded_time' => null,
            'escalate_to' => $actorId === 0 ? null : ($taskRow['escalate_to'] === null ? null : $this->asInt($taskRow['escalate_to'])),
            'acted_by' => null,
            'acted_time' => null,
            'comment' => null,
            'create_key' => 'transfer:' . $requestId,
            'version' => 1,
            'create_time' => $time,
            'update_time' => null,
            'delete_time' => null,
        ]);
    }

    /** @param array<string, mixed> $flow @param array<string, mixed> $token @return list<string> */
    private function returnPath(array $flow, array $token, string $targetNode, string $currentKey): array
    {
        $path = $this->tokenPath($token);
        $targetIndex = null;
        $currentIndex = null;
        foreach ($path as $index => $nodeKey) {
            if ($nodeKey === $targetNode) {
                $targetIndex = $index;
            }
            if ($nodeKey === $currentKey) {
                $currentIndex = $index;
            }
        }
        if ($targetIndex === null || $currentIndex === null || $targetIndex >= $currentIndex) {
            throw new ValidationException('目标节点不在当前执行路径上');
        }
        for ($index = $targetIndex + 1; $index <= $currentIndex; $index++) {
            $node = FlowGraph::node($flow, $path[$index]);
            if (in_array((string) ($node['type'] ?? ''), ['parallel', 'join'], true)) {
                throw new ValidationException('不能跨并行边界退回');
            }
        }

        return array_slice($path, 0, $targetIndex + 1);
    }

    /** @param array<string, mixed> $token @return list<string> */
    private function tokenPath(array $token): array
    {
        $path = $this->decodeJson((string) ($token['path_json'] ?? '[]'));
        if (!array_is_list($path)) {
            throw new ValidationException('流程执行路径无法解析');
        }
        $nodes = [];
        foreach ($path as $nodeKey) {
            if (!is_string($nodeKey)) {
                throw new ValidationException('流程执行路径无法解析');
            }
            $nodes[] = $nodeKey;
        }

        return $nodes;
    }

    /** @param array<string, mixed> $token */
    private function pathWith(array $token, string $nextKey): string
    {
        $path = $this->tokenPath($token);
        $path[] = $nextKey;

        return $this->encodeJson($path);
    }

    /** @param array<string, mixed> $instance */
    private function closeInstance(int $orgId, array $instance, string $state, string $action, int $actorId, string $comment, string $requestId): void
    {
        $instanceId = $this->asInt($instance['id']);
        $time = $this->nowText();
        $this->insertRecord($orgId, $instanceId, null, $action, $actorId, null, null, $comment, $requestId);
        $this->store->closeInstanceTasks($orgId, $instanceId, $actorId, $time);
        $this->store->closeInstanceTokens($orgId, $instanceId, $time);
        $this->store->finishInstance($orgId, $instanceId, $state, $time);
        $this->writeEvent($orgId, $instanceId, 'instance_' . $state, 'instance:' . $instanceId . ':' . $state, [
            'actor_id' => (string) $actorId,
        ]);
    }

    /** @param array<string, mixed> $flow @param array<array-key, mixed> $variables */
    private function advance(int $orgId, int $instanceId, array $flow, array $variables): void
    {
        for ($step = 0; $step < 100; $step++) {
            $active = null;
            foreach ($this->store->tokensOf($orgId, $instanceId) as $token) {
                if (($token['state'] ?? '') === 'active') {
                    $active = $token;
                    break;
                }
            }
            if ($active === null) {
                return;
            }
            $this->processToken($orgId, $instanceId, $active, $flow, $variables);
        }
        throw new ConflictException('流程推进超过安全步数');
    }

    /** @param array<string, mixed> $token @param array<string, mixed> $flow @param array<array-key, mixed> $variables */
    private function processToken(int $orgId, int $instanceId, array $token, array $flow, array $variables): void
    {
        $nodeKey = (string) $token['node_key'];
        $node = FlowGraph::node($flow, $nodeKey);
        $type = (string) ($node['type'] ?? '');
        $tokenId = $this->asInt($token['id']);
        $time = $this->nowText();
        if ($type === 'start' || $type === 'condition') {
            $nextKey = $type === 'start' ? (string) ($node['next'] ?? '') : $this->picker->choose($node, $variables);
            $this->moveToken($orgId, $instanceId, $token, $nextKey);
            return;
        }
        if ($type === 'approve') {
            $this->ensureTasks($orgId, $instanceId, $token, $node);
            $this->store->updateToken($orgId, $tokenId, ['state' => 'waiting'], $time);
            return;
        }
        if ($type === 'parallel') {
            $this->splitToken($orgId, $instanceId, $token, $node);
            return;
        }
        if ($type === 'join') {
            $this->joinToken($orgId, $instanceId, $token, $node, $flow);
            return;
        }
        if ($type === 'end') {
            $this->store->updateToken($orgId, $tokenId, ['state' => 'completed'], $time);
            $this->writeEvent($orgId, $instanceId, 'node_completed', 'instance:' . $instanceId . ':token:' . $tokenId . ':node:' . $nodeKey . ':completed:' . $token['epoch'], [
                'node_key' => $nodeKey,
            ]);
            $open = 0;
            foreach ($this->store->tokensOf($orgId, $instanceId) as $row) {
                if (in_array((string) $row['state'], ['active', 'waiting', 'arrived'], true)) {
                    $open++;
                }
            }
            if ($open === 0) {
                $this->store->finishInstance($orgId, $instanceId, 'completed', $time);
                $this->writeEvent($orgId, $instanceId, 'instance_completed', 'instance:' . $instanceId . ':completed', []);
            }
            return;
        }
        throw new ValidationException('不支持的流程节点类型：' . $type);
    }

    /** @param array<string, mixed> $token */
    private function moveToken(int $orgId, int $instanceId, array $token, string $nextKey): void
    {
        if ($nextKey === '') {
            throw new ValidationException('流程节点缺少后继');
        }
        $time = $this->nowText();
        $this->store->updateToken($orgId, $this->asInt($token['id']), ['node_key' => $nextKey, 'state' => 'active', 'path_json' => $this->pathWith($token, $nextKey)], $time);
        $this->writeEvent($orgId, $instanceId, 'node_entered', 'instance:' . $instanceId . ':token:' . $this->asInt($token['id']) . ':node:' . $nextKey . ':entered:' . $token['epoch'], [
            'node_key' => $nextKey,
        ]);
    }

    /** @param array<string, mixed> $token @param array<string, mixed> $node */
    private function ensureTasks(int $orgId, int $instanceId, array $token, array $node): void
    {
        $tokenId = $this->asInt($token['id']);
        $epoch = $this->asInt($token['epoch']);
        foreach ($this->store->tasksOfToken($orgId, $tokenId) as $row) {
            if ($this->asInt($row['epoch']) === $epoch && ($row['state'] ?? '') === 'pending') {
                return;
            }
        }
        $assignees = array_values(array_unique(array_map('intval', (array) ($node['assignees'] ?? []))));
        if ($assignees === []) {
            throw new ValidationException('审批节点缺少审批人');
        }
        $timeout = is_array($node['timeout'] ?? null) ? $node['timeout'] : null;
        $timeoutAction = $timeout === null ? 'none' : (string) $timeout['action'];
        $dueTime = null;
        if ($timeout !== null) {
            $dueTime = $this->clock->now()->modify('+' . $this->asInt($timeout['minutes']) . ' minutes')->format('Y-m-d H:i:s.u');
        }
        $time = $this->nowText();
        foreach ($assignees as $assigneeId) {
            $escalateTo = $timeout !== null && isset($timeout['escalate_to']) ? $this->asInt($timeout['escalate_to']) : null;
            $selfEscalation = $timeoutAction === 'escalate' && $escalateTo === $assigneeId;
            $this->store->insertTask([
                'id' => $this->ids->next(),
                'org_id' => $orgId,
                'instance_id' => $instanceId,
                'token_id' => $tokenId,
                'node_key' => (string) $node['id'],
                'node_name' => (string) $node['name'],
                'epoch' => $epoch,
                'sign_mode' => (string) ($node['mode'] ?? 'any'),
                'ratio_percent' => isset($node['ratio_percent']) ? $this->asInt($node['ratio_percent']) : null,
                'assignee_id' => $assigneeId,
                'seat_key' => 'seat:' . $assigneeId,
                'state' => 'pending',
                'timeout_action' => $selfEscalation ? 'none' : $timeoutAction,
                'due_time' => $selfEscalation ? null : $dueTime,
                'reminded_time' => null,
                'escalate_to' => $selfEscalation ? null : $escalateTo,
                'acted_by' => null,
                'acted_time' => null,
                'comment' => null,
                'create_key' => 'task:' . $tokenId . ':' . $epoch . ':' . (string) $node['id'] . ':' . $assigneeId,
                'version' => 1,
                'create_time' => $time,
                'update_time' => null,
                'delete_time' => null,
            ]);
        }
    }

    /** @param array<string, mixed> $token @param array<string, mixed> $node */
    private function splitToken(int $orgId, int $instanceId, array $token, array $node): void
    {
        $time = $this->nowText();
        $parentId = $this->asInt($token['id']);
        $this->store->updateToken($orgId, $parentId, ['state' => 'completed'], $time);
        $joinKey = (string) $node['join'];
        foreach ((array) $node['nexts'] as $index => $nextKey) {
            $tokenId = $this->ids->next();
            $branchKey = 'p' . $parentId . ':' . ((int) $index + 1);
            $this->store->insertToken([
                'id' => $tokenId,
                'org_id' => $orgId,
                'instance_id' => $instanceId,
                'node_key' => (string) $nextKey,
                'branch_key' => $branchKey,
                'epoch' => 1,
                'state' => 'active',
                'parent_id' => $parentId,
                'join_key' => $joinKey,
                'path_json' => $this->pathWith($token, (string) $nextKey),
                'version' => 1,
                'create_time' => $time,
                'update_time' => null,
                'delete_time' => null,
            ]);
            $this->writeEvent($orgId, $instanceId, 'node_entered', 'instance:' . $instanceId . ':token:' . $tokenId . ':node:' . $nextKey . ':entered:1', [
                'node_key' => (string) $nextKey,
                'branch_key' => $branchKey,
            ]);
        }
    }

    /** @param array<string, mixed> $token @param array<string, mixed> $node @param array<string, mixed> $flow */
    private function joinToken(int $orgId, int $instanceId, array $token, array $node, array $flow): void
    {
        $time = $this->nowText();
        $tokenId = $this->asInt($token['id']);
        $joinKey = (string) ($token['join_key'] ?? '');
        if ($joinKey === '') {
            throw new ValidationException('汇聚游标缺少并行汇聚键');
        }
        $this->store->updateToken($orgId, $tokenId, ['state' => 'arrived'], $time);
        $expected = $this->branchCount($flow, $joinKey);
        $parentId = $this->asInt($token['parent_id'] ?? 0);
        $arrived = [];
        foreach ($this->store->tokensOf($orgId, $instanceId) as $row) {
            if (($row['state'] ?? '') === 'arrived' && (string) ($row['join_key'] ?? '') === $joinKey && $this->asInt($row['parent_id'] ?? 0) === $parentId) {
                $arrived[(string) $row['branch_key']] = $row;
            }
        }
        if (count($arrived) < $expected) {
            return;
        }
        $rows = array_values($arrived);
        usort($rows, fn(array $left, array $right): int => $this->asInt($left['id']) <=> $this->asInt($right['id']));
        $first = $rows[0];
        foreach ($rows as $index => $row) {
            if ($index === 0) {
                continue;
            }
            $this->store->updateToken($orgId, $this->asInt($row['id']), ['state' => 'completed'], $time);
        }
        $nextKey = (string) ($node['next'] ?? '');
        $parent = $this->store->findToken($orgId, $this->asInt($first['parent_id'] ?? 0));
        $this->store->updateToken($orgId, $this->asInt($first['id']), [
            'node_key' => $nextKey,
            'branch_key' => $parent === null ? 'root' : (string) $parent['branch_key'],
            'state' => 'active',
            'parent_id' => $parent === null || $parent['parent_id'] === null ? null : $this->asInt($parent['parent_id']),
            'join_key' => $parent === null || $parent['join_key'] === null ? null : (string) $parent['join_key'],
            'path_json' => $this->pathWith($first, $nextKey),
        ], $time);
        $this->writeEvent($orgId, $instanceId, 'node_completed', 'instance:' . $instanceId . ':join:' . $joinKey . ':parent:' . $parentId . ':completed', [
            'node_key' => (string) $node['id'],
            'parent_id' => (string) $parentId,
        ]);
        $this->writeEvent($orgId, $instanceId, 'node_entered', 'instance:' . $instanceId . ':token:' . $this->asInt($first['id']) . ':node:' . $nextKey . ':entered:' . $first['epoch'], [
            'node_key' => $nextKey,
        ]);
    }

    /** @param array<string, mixed> $flow */
    private function branchCount(array $flow, string $joinKey): int
    {
        foreach (FlowGraph::nodes($flow) as $node) {
            if (($node['type'] ?? '') === 'parallel' && ($node['join'] ?? '') === $joinKey) {
                return count((array) $node['nexts']);
            }
        }
        throw new ValidationException('汇聚节点没有对应并行节点：' . $joinKey);
    }

    /** @param array<string, mixed> $instance @return array<string, mixed> */
    private function flowOf(array $instance): array
    {
        $version = $this->store->findVersion($this->asInt($instance['org_id']), $this->asInt($instance['version_id']));
        if ($version === null) {
            throw new NotFoundException('流程发布版本不存在');
        }

        return $this->decodeJson((string) $version['schema_json']);
    }

    /** @return array<string, mixed> */
    private function mustTask(int $orgId, int $taskId): array
    {
        $this->assertPositive($orgId, '组织号');
        $this->assertPositive($taskId, '任务号');
        $task = $this->store->findTask($orgId, $taskId);
        if ($task === null) {
            throw new NotFoundException('任务不存在');
        }

        return $task;
    }

    /** @param \Closure(array<string, mixed>): void $action */
    private function locked(int $orgId, int $instanceId, \Closure $action): void
    {
        try {
            $this->connection->transactional(function () use ($orgId, $instanceId, $action): void {
                $instance = $this->store->lockInstance($orgId, $instanceId);
                if ($instance === null) {
                    throw new NotFoundException('流程实例不存在');
                }
                $action->__invoke($instance);
            });
        } catch (UniqueConstraintViolationException) {
            throw new ConflictException('同一个幂等键或流程对象已经存在');
        }
    }

    /** @param array<string, mixed> $instance */
    private function assertRunning(array $instance): void
    {
        if (($instance['state'] ?? '') !== 'running') {
            throw new ConflictException('流程已经不在运行中');
        }
    }

    /** @param array<string, mixed> $taskRow */
    private function assertTaskOpen(array $taskRow, int $actorId): void
    {
        if (($taskRow['state'] ?? '') !== 'pending') {
            throw new ConflictException('任务已经被处理');
        }
        if ($this->asInt($taskRow['assignee_id']) !== $actorId) {
            throw new ForbiddenException('当前登录人不是这个任务的审批人');
        }
    }

    /** @param array<string, mixed> $repeat @param array<array-key, mixed> $variables */
    private function assertSameStart(
        array $repeat,
        int $definitionId,
        ?int $versionId,
        array $variables,
        string $title,
        string $businessType,
        string $businessId,
    ): void {
        $sameDefinition = $this->asInt($repeat['definition_id'] ?? 0) === $definitionId;
        $sameVersion = $versionId === null || $this->asInt($repeat['version_id'] ?? 0) === $versionId;
        $sameBody = (string) ($repeat['title'] ?? '') === $title
            && (string) ($repeat['business_type'] ?? '') === $businessType
            && (string) ($repeat['business_id'] ?? '') === $businessId
            && $this->sameVariables((string) ($repeat['variables_json'] ?? ''), $variables);
        if (!$sameDefinition || !$sameVersion || !$sameBody) {
            throw new ConflictException('同一个幂等键不能发起不同流程内容');
        }
    }

    /** @param array<array-key, mixed> $variables */
    private function sameVariables(string $leftJson, array $variables): bool
    {
        try {
            $left = $this->decodeJson($leftJson);
        } catch (ValidationException) {
            return false;
        }

        return $this->encodeJson($this->sortKeys($left)) === $this->encodeJson($this->sortKeys($variables));
    }

    /** @param array<array-key, mixed> $value @return array<array-key, mixed> */
    private function sortKeys(array $value): array
    {
        if (!array_is_list($value)) {
            ksort($value);
        }
        foreach ($value as $key => $item) {
            if (is_array($item)) {
                $value[$key] = $this->sortKeys($item);
            }
        }

        return $value;
    }

    private function isRepeat(int $orgId, string $requestId, ?int $taskId, string $action): bool
    {
        $repeat = $this->store->findRecordByRequest($orgId, $requestId);
        if ($repeat === null || ($repeat['action'] ?? '') !== $action) {
            return false;
        }

        return $taskId === null || $this->asInt($repeat['task_id'] ?? 0) === $taskId;
    }

    private function assertFreshAction(int $orgId, string $requestId, ?int $taskId, string $action): void
    {
        $this->assertText($requestId, 128, '幂等键');
        $repeat = $this->store->findRecordByRequest($orgId, $requestId);
        if ($repeat === null) {
            return;
        }
        $sameTask = $taskId === null || $this->asInt($repeat['task_id'] ?? 0) === $taskId;
        if (($repeat['action'] ?? '') === $action && $sameTask) {
            throw new ConflictException('这个动作已经按同一幂等键处理过');
        }
        throw new ConflictException('同一个幂等键不能用于其他动作');
    }

    /** @param array<string, mixed> $payload */
    private function writeEvent(int $orgId, int $instanceId, string $type, string $key, array $payload): void
    {
        if (strlen($key) > 180) {
            $key = substr($key, 0, 120) . ':' . hash('sha256', $key);
        }
        if ($this->store->hasOutbox($orgId, $key)) {
            return;
        }
        $time = $this->nowText();
        $this->store->insertOutbox([
            'id' => $this->ids->next(),
            'org_id' => $orgId,
            'instance_id' => $instanceId,
            'event_key' => $key,
            'event_type' => $type,
            'payload_json' => $this->encodeJson($payload),
            'state' => 'pending',
            'attempt_count' => 0,
            'create_time' => $time,
            'update_time' => null,
            'delete_time' => null,
        ]);
    }

    private function insertRecord(int $orgId, int $instanceId, ?int $taskId, string $action, int $actorId, ?int $targetUserId, ?string $targetNode, string $comment, string $requestId): void
    {
        if (strlen($comment) > 1000) {
            throw new ValidationException('审批意见过长');
        }
        $time = $this->nowText();
        $this->store->insertRecord([
            'id' => $this->ids->next(),
            'org_id' => $orgId,
            'instance_id' => $instanceId,
            'task_id' => $taskId,
            'action' => $action,
            'actor_id' => $actorId,
            'target_user_id' => $targetUserId,
            'target_node' => $targetNode,
            'comment' => $comment,
            'request_id' => $requestId,
            'create_time' => $time,
            'update_time' => null,
            'delete_time' => null,
        ]);
    }

    /** @param array<string, mixed> $flow */
    private function startKey(array $flow): string
    {
        foreach (FlowGraph::nodes($flow) as $node) {
            if (($node['type'] ?? '') === 'start') {
                return (string) $node['id'];
            }
        }
        throw new ValidationException('流程必须且只能有一个开始节点');
    }

    /** @param array<array-key, mixed> $value */
    private function encodeJson(array $value): string
    {
        if ($value === []) {
            return '{}';
        }
        $json = json_encode($value, JSON_UNESCAPED_UNICODE);
        if (!is_string($json)) {
            throw new ValidationException('JSON 无法编码');
        }

        return $json;
    }

    /** @return array<array-key, mixed> */
    private function decodeJson(string $json): array
    {
        $decoded = json_decode($json, true);
        if (!is_array($decoded)) {
            throw new ValidationException('JSON 无法解析');
        }

        return $decoded;
    }

    private function nowText(): string
    {
        return $this->clock->now()->format('Y-m-d H:i:s.u');
    }

    private function assertPositive(int $value, string $label): void
    {
        if ($value <= 0) {
            throw new ValidationException($label . '必须是正整数');
        }
    }

    private function assertText(string $value, int $maxLength, string $label): void
    {
        if ($value === '' || strlen($value) > $maxLength) {
            throw new ValidationException($label . '不能为空或超过长度限制');
        }
    }

    private function asInt(mixed $value): int
    {
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && preg_match('/^-?[0-9]+$/', $value) === 1) {
            return (int) $value;
        }
        if (is_float($value)) {
            return (int) $value;
        }

        return 0;
    }
}
