<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Transfer;

use Sandadmin\Application\Error\ErrorText;

final class ExportTask
{
    public function __construct(
        public readonly string $id,
        public readonly string $orgKey,
        public readonly string $kind,
        public readonly ExportState $state,
    ) {
        if (preg_match('/\A[A-Za-z0-9][A-Za-z0-9._-]{0,62}\z/', $orgKey) !== 1) {
            throw TransferException::badValue('org_key', ErrorText::detail('org_key_format_illegal'));
        }
        if (!self::isSnowflake($id)) {
            throw TransferException::badValue('task', ErrorText::detail('task_id_snowflake_required'));
        }
        if (preg_match('/\A[a-z][a-z0-9_]{0,63}\z/', $kind) !== 1) {
            throw TransferException::badValue('task', ErrorText::detail('task_type_snake_case_required'));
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
