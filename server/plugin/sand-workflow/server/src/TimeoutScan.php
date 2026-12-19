<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace SandWorkflow;

use Sandadmin\Domain\Tenancy\SingleOrgContext;
use SandWorkflow\Exception\ValidationException;
use SandWorkflow\Infra\SnowflakeGenerator;
use SandWorkflow\Infra\SystemClock;
use SandWorkflow\Infra\WorkflowRuntime;
use SandWorkflow\Infra\WorkflowStore;
use SandWorkflow\Service\WorkflowEngine;

final class TimeoutScan
{
    /**
     * @param array<string, mixed> $parameters
     * @return array{reminded: int, escalated: int, approved: int}
     */
    public static function handle(array $parameters): array
    {
        $orgId = isset($parameters['org_id']) && is_numeric($parameters['org_id']) ? (int) $parameters['org_id'] : SingleOrgContext::DEFAULT_ORG_ID;
        if ($orgId <= 0) {
            throw new ValidationException('超时扫描组织号非法');
        }
        $limit = isset($parameters['limit']) && is_numeric($parameters['limit']) ? (int) $parameters['limit'] : 100;

        $connection = WorkflowRuntime::connectionFromEnvironment();
        try {
            $store = new WorkflowStore($connection);
            $engine = new WorkflowEngine($connection, $store, new SnowflakeGenerator((int) (getenv('SAND_WORKFLOW_NODE_ID') ?: 1)), new SystemClock());

            return $engine->scanTimeouts($orgId, $limit);
        } finally {
            $connection->close();
        }
    }
}
