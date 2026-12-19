<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Support\Ai;

use Sandadmin\Domain\Ai\AiInvocation;
use Sandadmin\Domain\Ai\AiProviderException;
use Sandadmin\Domain\Ai\AiProviderInterface;
use Sandadmin\Domain\Ai\AiProviderSpec;
use Sandadmin\Domain\Ai\AiResult;

final class FakeProvider implements AiProviderInterface
{
    /** @var list<AiResult|AiProviderException> */
    private array $outcomes = [];

    /** @var list<AiInvocation> */
    private array $calls = [];

    public function __construct(private readonly AiProviderSpec $spec)
    {
    }

    public function profile(): AiProviderSpec
    {
        return $this->spec;
    }

    public function pushResult(AiResult $result): void
    {
        $this->outcomes[] = $result;
    }

    public function pushError(AiProviderException $error): void
    {
        $this->outcomes[] = $error;
    }

    public function invoke(AiInvocation $invocation): AiResult
    {
        $this->calls[] = $invocation;
        $outcome = array_shift($this->outcomes);
        if ($outcome instanceof AiProviderException) {
            throw $outcome;
        }
        if ($outcome instanceof AiResult) {
            return $outcome;
        }
        throw new AiProviderException('测试供应商没有剩余结果', AiProviderException::PROVIDER);
    }

    /** @return list<AiInvocation> */
    public function calls(): array
    {
        return $this->calls;
    }
}
