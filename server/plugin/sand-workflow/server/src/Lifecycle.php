<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace SandWorkflow;

use SandWorkflow\Infra\WorkflowStore;
use SandWorkflow\Service\WorkflowEngine;

final class Lifecycle
{
    public function __construct(
        private readonly WorkflowStore $store,
        private readonly WorkflowEngine $engine,
    ) {
    }

    /**
     * @param array<string, mixed> $input
     * @return array{can_disable: bool, reasons: list<string>}
     */
    public function beforeDisable(array $input): array
    {
        $orgId = isset($input['org_id']) && is_numeric($input['org_id']) ? (int) $input['org_id'] : 0;
        if ($orgId <= 0) {
            return ['can_disable' => false, 'reasons' => ['缺少组织上下文']];
        }
        $running = $this->store->countRunningInstances($orgId);

        return [
            'can_disable' => $running === 0,
            'reasons' => $running === 0 ? [] : ['还有 ' . $running . ' 条运行中的流程实例'],
        ];
    }

    /**
     * @param array<string, mixed> $input
     * @return array{moved_count: int}
     */
    public function transferUser(array $input): array
    {
        $orgId = isset($input['org_id']) && is_numeric($input['org_id']) ? (int) $input['org_id'] : 0;
        $fromUserId = isset($input['from_user_id']) && is_numeric($input['from_user_id']) ? (int) $input['from_user_id'] : 0;
        $toUserId = isset($input['to_user_id']) && is_numeric($input['to_user_id']) ? (int) $input['to_user_id'] : 0;
        $operatorId = isset($input['operator_id']) && is_numeric($input['operator_id']) ? (int) $input['operator_id'] : 0;
        $requestId = isset($input['request_id']) && is_string($input['request_id']) ? $input['request_id'] : 'user-transfer';
        $moved = $this->engine->transferUserTasks($orgId, $fromUserId, $toUserId, $operatorId, $requestId);

        return ['moved_count' => $moved];
    }
}
