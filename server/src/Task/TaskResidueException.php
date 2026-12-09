<?php

declare(strict_types=1);

/**
 * Copyright (c) 2026 青岛沙盒创意网络科技有限公司
 * SPDX-License-Identifier: MIT
 */

namespace Sandadmin\Task;

use Sandadmin\Application\Error\ErrorText;

/** 任务结束后发现常驻内存或事务残留；执行结果必须按失败处理。 */
final class TaskResidueException extends \RuntimeException
{
    /**
     * @param list<string> $violations
     */
    public function __construct(public readonly array $violations)
    {
        parent::__construct(ErrorText::detail('task_context_residue_prefix') . implode('; ', $violations));
    }
}
