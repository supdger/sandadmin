<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Dictionary;

use Sandadmin\Application\Error\ErrorText;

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
            throw DictionaryException::invalid($field, ErrorText::detail('text_empty_invalid_or_too_long'));
        }
        if (preg_match('/[\x00-\x1F\x7F]/', $value) === 1) {
            throw DictionaryException::invalid($field, ErrorText::detail('text_control_character_forbidden'));
        }
    }
}
