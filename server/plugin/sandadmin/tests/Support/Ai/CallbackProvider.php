<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Support\Ai;

use Sandadmin\Domain\Ai\AiInvocation;
use Sandadmin\Domain\Ai\AiProviderInterface;
use Sandadmin\Domain\Ai\AiProviderSpec;
use Sandadmin\Domain\Ai\AiResult;

/** 单测编排用回调供应商；integration 不使用它顶替真实 HTTP。 */
final class CallbackProvider implements AiProviderInterface
{
    /** @var \Closure(AiInvocation): AiResult */
    private \Closure $callback;

    /** @param \Closure(AiInvocation): AiResult $callback */
    public function __construct(private readonly AiProviderSpec $spec, \Closure $callback)
    {
        $this->callback = $callback;
    }

    /** @param \Closure(AiInvocation): AiResult $callback */
    public function setCallback(\Closure $callback): void
    {
        $this->callback = $callback;
    }

    public function profile(): AiProviderSpec
    {
        return $this->spec;
    }

    public function invoke(AiInvocation $invocation): AiResult
    {
        return ($this->callback)($invocation);
    }
}
