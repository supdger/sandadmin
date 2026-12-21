<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Application\Plugin;

use Sandadmin\Domain\Plugin\SnowflakeIdGeneratorInterface;
use Sandadmin\Infra\Id\SnowflakeRuntime;

/** 宿主受控雪花发号服务实现：默认委托宿主进程雪花运行时，并允许测试注入替代发号器。 */
final readonly class SnowflakeIdService implements SnowflakeIdGeneratorInterface
{
    /** @param ?\Closure(): int $provider */
    public function __construct(private ?\Closure $provider = null)
    {
    }

    public function nextId(): int
    {
        if ($this->provider instanceof \Closure) {
            return ($this->provider)();
        }

        return SnowflakeRuntime::next();
    }

    public function nextIdString(): string
    {
        return (string) $this->nextId();
    }
}
