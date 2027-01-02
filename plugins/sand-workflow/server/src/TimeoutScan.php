<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace SandWorkflow;

use SandWorkflow\Exception\ValidationException;
use SandWorkflow\Service\WorkflowEngine;

final class TimeoutScan
{
    public function __construct(private readonly WorkflowEngine $engine)
    {
    }

    /** @param array<string, mixed> $parameters @return array{reminded: int, escalated: int, approved: int} */
    public function handle(array $parameters): array
    {
        $orgId = isset($parameters['org_id']) && is_numeric($parameters['org_id']) ? (int) $parameters['org_id'] : 0;
        if ($orgId <= 0) {
            throw new ValidationException('超时扫描缺少组织号');
        }
        $limit = isset($parameters['limit']) && is_numeric($parameters['limit']) ? (int) $parameters['limit'] : 100;

        return $this->engine->scanTimeouts($orgId, $limit);
    }
}
