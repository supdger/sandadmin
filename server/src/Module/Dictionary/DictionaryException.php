<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Dictionary;

final class DictionaryException extends \RuntimeException
{
    private function __construct(
        string $message,
        public readonly ?string $field = null,
    ) {
        parent::__construct($message);
    }

    public static function invalid(string $field, string $reason): self
    {
        return new self('数据字典不合法：' . $reason, $field);
    }

    public static function missingType(string $code): self
    {
        return new self('数据字典分组不存在：' . $code);
    }

    public static function missingValue(string $code, string $value): self
    {
        return new self('数据字典 ' . $code . ' 没有合法值 ' . $value, 'value');
    }

    public static function valueTaken(string $value): self
    {
        return new self('数据字典值已存在：' . $value, 'value');
    }

    public static function cyclicTree(string $value): self
    {
        return new self('数据字典树存在循环引用：' . $value, 'parent_value');
    }

    public static function concurrentEdit(string $code): self
    {
        return new self('数据字典已被并发修改，请重试：' . $code, 'revision');
    }
}
