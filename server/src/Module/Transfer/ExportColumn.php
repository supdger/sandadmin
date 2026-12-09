<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Transfer;

use Sandadmin\Application\Error\ErrorText;

final class ExportColumn
{
    public function __construct(
        public readonly string $key,
        public readonly string $label,
        public readonly ?string $permission = null,
        public readonly bool $isSensitive = false,
    ) {
        if (preg_match('/\A[a-z][a-z0-9_]{0,63}\z/', $key) !== 1) {
            throw TransferException::badValue($key, ErrorText::detail('export_column_snake_case_required'));
        }
        if ($label === '' || !mb_check_encoding($label, 'UTF-8') || mb_strlen($label, 'UTF-8') > 100) {
            throw TransferException::badValue($key, ErrorText::detail('export_column_title_empty_or_too_long'));
        }
        if ($permission !== null && preg_match('/\A[a-z][a-z0-9_]*(?::[a-z][a-z0-9_]*){2}\z/', $permission) !== 1) {
            throw TransferException::badValue($key, ErrorText::detail('export_column_permission_format_invalid'));
        }
    }
}
