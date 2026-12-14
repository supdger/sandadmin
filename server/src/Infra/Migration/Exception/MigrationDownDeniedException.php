<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Migration\Exception;

/**
 * down 门禁拒绝：固定文案用于运维告警与自动化断言，不带连接串或目标凭据。
 */
final class MigrationDownDeniedException extends MigrationException
{
    public const MESSAGE = 'MIGRATION_DOWN_DENIED：当前环境或目标未经隔离测试验证，禁止执行 down';

    public function __construct(?\Throwable $previous = null)
    {
        parent::__construct(self::MESSAGE, 0, $previous);
    }
}
