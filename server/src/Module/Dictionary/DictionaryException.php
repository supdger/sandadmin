<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Dictionary;

use Sandadmin\Application\Error\ErrorText;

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
        return new self(ErrorText::detail('dict_invalid_prefix') . $reason, $field);
    }

    public static function missingType(string $code): self
    {
        return new self(ErrorText::detail('dict_group_missing_prefix') . $code);
    }

    public static function missingValue(string $code, string $value): self
    {
        return new self(ErrorText::detail('dict_prefix') . $code . ErrorText::detail('no_valid_value_infix') . $value, 'value');
    }

    public static function valueTaken(string $value): self
    {
        return new self(ErrorText::detail('dict_value_exists_prefix') . $value, 'value');
    }

    public static function cyclicTree(string $value): self
    {
        return new self(ErrorText::detail('dict_tree_cycle_prefix') . $value, 'parent_value');
    }

    public static function concurrentEdit(string $code): self
    {
        return new self(ErrorText::detail('dict_concurrent_modification_prefix') . $code, 'revision');
    }
}
