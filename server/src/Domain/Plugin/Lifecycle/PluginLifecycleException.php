<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Plugin\Lifecycle;

/** 生命周期执行失败；problems 攒齐钩子、操作与账本恢复的所有事实。 */
final class PluginLifecycleException extends \RuntimeException
{
    /** @var list<string> */
    private readonly array $problems;

    /** @param list<string> $problems */
    public function __construct(string $message, array $problems = [], ?\Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
        $this->problems = $problems;
    }

    /** @return list<string> */
    public function problems(): array
    {
        return $this->problems;
    }
}
