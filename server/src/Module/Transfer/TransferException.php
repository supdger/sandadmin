<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Transfer;

use Sandadmin\Application\Error\ErrorText;

final class TransferException extends \RuntimeException
{
    private function __construct(
        string $message,
        public readonly ?int $parseLine = null,
    ) {
        parent::__construct($message);
    }

    public static function invalidFormat(string $format): self
    {
        return new self(ErrorText::detail('import_format_unsupported_prefix') . $format);
    }

    public static function invalidStream(): self
    {
        return new self(ErrorText::detail('import_export_readable_writable_stream_required'));
    }

    public static function quotaBytes(int $limit): self
    {
        return new self(ErrorText::detail('import_size_quota_exceeded_prefix') . $limit . ErrorText::detail('bytes_suffix'));
    }

    public static function quotaRows(int $limit): self
    {
        return new self(ErrorText::detail('import_rows_quota_exceeded_prefix') . $limit . ErrorText::detail('rows_suffix'));
    }

    public static function quotaIssues(int $limit): self
    {
        return new self(ErrorText::detail('import_issues_quota_exceeded_prefix') . $limit . ErrorText::detail('issues_suffix'));
    }

    public static function parseFailed(int $line, string $reason): self
    {
        return new self(ErrorText::detail('line_prefix') . $line . ErrorText::detail('line_parse_failed_infix') . $reason, $line);
    }

    public static function orgMismatch(): self
    {
        return new self(ErrorText::detail('export_task_source_org_mismatch'));
    }

    public static function noColumns(): self
    {
        return new self(ErrorText::detail('export_columns_required'));
    }

    public static function badValue(string $field, string $reason): self
    {
        return new self(ErrorText::detail('field_prefix') . $field . ErrorText::detail('invalid_suffix') . $reason);
    }
}
