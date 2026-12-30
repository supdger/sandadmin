<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Migration\Exception;

/**
 * 单份迁移执行失败：账本已记 failed，后续执行一律拒绝。
 * PG 下该迁移已整体回滚；MySQL 下 DDL 隐式提交，库中可能残留半成品结构。
 */
final class MigrationFailedException extends MigrationException
{
    public function __construct(
        string $message = '',
        int $code = 0,
        ?\Throwable $previous = null,
        public readonly bool $commitUnknown = false,
    ) {
        parent::__construct($message, $code, $previous);
    }
}
