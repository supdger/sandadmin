<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Transfer;

final class ExportTask
{
    public function __construct(
        public readonly string $id,
        public readonly string $orgKey,
        public readonly string $kind,
        public readonly ExportState $state,
    ) {
        if (preg_match('/\A[A-Za-z0-9][A-Za-z0-9._-]{0,62}\z/', $orgKey) !== 1) {
            throw TransferException::badValue('org_key', '组织标识格式非法');
        }
        if (!self::isSnowflake($id)) {
            throw TransferException::badValue('task', '任务标识必须是雪花数字');
        }
        if (preg_match('/\A[a-z][a-z0-9_]{0,63}\z/', $kind) !== 1) {
            throw TransferException::badValue('task', '任务类型必须是小写蛇形');
        }
    }

    public static function isSnowflake(string $id): bool
    {
        if (preg_match('/\A[1-9]\d{0,18}\z/', $id) !== 1) {
            return false;
        }

        return filter_var($id, FILTER_VALIDATE_INT) !== false;
    }
}
