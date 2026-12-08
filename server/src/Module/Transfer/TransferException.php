<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Transfer;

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
        return new self('不支持的导入格式：' . $format);
    }

    public static function invalidStream(): self
    {
        return new self('导入导出必须使用可读取或可写入的流');
    }

    public static function quotaBytes(int $limit): self
    {
        return new self('导入大小超过配额 ' . $limit . ' 字节');
    }

    public static function quotaRows(int $limit): self
    {
        return new self('导入行数超过配额 ' . $limit . ' 行');
    }

    public static function quotaIssues(int $limit): self
    {
        return new self('导入错误明细超过配额 ' . $limit . ' 条');
    }

    public static function parseFailed(int $line, string $reason): self
    {
        return new self('第 ' . $line . ' 行解析失败：' . $reason, $line);
    }

    public static function orgMismatch(): self
    {
        return new self('导出任务与数据来源不属于同一组织');
    }

    public static function noColumns(): self
    {
        return new self('没有可导出的列');
    }

    public static function badValue(string $field, string $reason): self
    {
        return new self('字段 ' . $field . ' 不合法：' . $reason);
    }
}
