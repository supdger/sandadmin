<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Dictionary;

final class DictEntry
{
    public function __construct(
        public readonly string $value,
        public readonly string $label,
        public readonly ?string $parentValue = null,
        public readonly bool $isEnabled = true,
        public readonly int $sort = 0,
    ) {
        self::checkText($value, 'value', 100);
        self::checkText($label, 'label', 100);
        if ($parentValue !== null) {
            self::checkText($parentValue, 'parent_value', 100);
        }
    }

    public function isRoot(): bool
    {
        return $this->parentValue === null || $this->parentValue === '';
    }

    private static function checkText(string $value, string $field, int $maxLength): void
    {
        if ($value === '' || !mb_check_encoding($value, 'UTF-8') || mb_strlen($value, 'UTF-8') > $maxLength) {
            throw DictionaryException::invalid($field, '文本为空、编码非法或超过长度上限');
        }
        if (preg_match('/[\x00-\x1F\x7F]/', $value) === 1) {
            throw DictionaryException::invalid($field, '文本不能包含控制字符');
        }
    }
}
