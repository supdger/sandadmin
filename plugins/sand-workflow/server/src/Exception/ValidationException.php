<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace SandWorkflow\Exception;

final class ValidationException extends WorkflowException
{
    public function __construct(string $message)
    {
        parent::__construct('SAND_WORKFLOW_VALIDATION_FAILED', $message, 422);
    }
}
