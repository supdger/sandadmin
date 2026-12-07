<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Perf;

use Sandadmin\Domain\Error\ErrorLogger;

/** 压测夹具不落错误日志，避免把磁盘写入计入 HTTP 成本。 */
final class BenchErrorLogger implements ErrorLogger
{
    public function unexpected(\Throwable $error, string $requestId): void
    {
    }
}
