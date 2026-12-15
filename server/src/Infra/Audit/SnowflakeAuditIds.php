<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Audit;

use Sandadmin\Domain\Audit\AuditIdGeneratorInterface;
use Sandadmin\Infra\Id\SnowflakeRuntime;

/** 审计事件雪花发号：复用 worker 启动期挂载的共享发号器，不自建第二实例。 */
final class SnowflakeAuditIds implements AuditIdGeneratorInterface
{
    public function nextId(): string
    {
        return (string) SnowflakeRuntime::next();
    }
}
