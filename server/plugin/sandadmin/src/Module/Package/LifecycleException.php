<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Package;

use Sandadmin\Application\Error\ErrorText;

/**
 * 插件生命周期执行异常：携带契约错误码、阶段、明细与恢复需求标记。
 */
final class LifecycleException extends \RuntimeException
{
    /** @param list<string> $problems */
    public function __construct(
        public readonly string $errorCode,
        public readonly string $stage,
        public readonly array $problems = [],
        public readonly bool $recoveryRequired = false,
        ?\Throwable $previous = null,
    ) {
        $summary = $problems !== [] ? implode('; ', $problems) : ErrorText::forCode($errorCode);
        parent::__construct($summary, 0, $previous);
    }
}
