<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace SandWorkflow;

use Sandadmin\Domain\Tenancy\SingleOrgContext;
use SandWorkflow\Exception\ValidationException;
use SandWorkflow\Infra\SystemClock;
use SandWorkflow\Infra\WorkflowRuntime;
use SandWorkflow\Infra\WorkflowStore;
use SandWorkflow\Service\CallbackSigner;
use SandWorkflow\Service\HttpEventSender;
use SandWorkflow\Service\OutboxDispatcher;

/** 定时投递入口；回调地址与密钥只从部署环境读取，不进入调度参数和审计参数。 */
final class OutboxRelay
{
    /**
     * @param array<string, mixed> $parameters
     * @return array{sent: int, failed: int, skipped: int}
     */
    public static function handle(array $parameters): array
    {
        $orgId = isset($parameters['org_id']) && is_numeric($parameters['org_id']) ? (int) $parameters['org_id'] : SingleOrgContext::DEFAULT_ORG_ID;
        if ($orgId <= 0) {
            throw new ValidationException('终态事件投递组织号非法');
        }
        $limit = isset($parameters['limit']) && is_numeric($parameters['limit']) ? (int) $parameters['limit'] : 100;
        $endpoint = getenv('SAND_WORKFLOW_CALLBACK_URL');
        $secret = getenv('SAND_WORKFLOW_CALLBACK_SECRET');
        if (!is_string($endpoint) || $endpoint === '' || !is_string($secret) || $secret === '') {
            throw new ValidationException('缺少终态回调地址或签名密钥配置');
        }
        $keyId = getenv('SAND_WORKFLOW_CALLBACK_KEY_ID');
        if (!is_string($keyId) || $keyId === '') {
            $keyId = 'workflow-main';
        }

        $connection = WorkflowRuntime::connectionFromEnvironment();
        try {
            $store = new WorkflowStore($connection);
            $dispatcher = new OutboxDispatcher($store, new CallbackSigner(), new SystemClock());

            return $dispatcher->dispatchPending($orgId, new HttpEventSender($endpoint), $secret, $keyId, $limit);
        } finally {
            $connection->close();
        }
    }
}
