<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Dictionary;

use Sandadmin\Application\Error\ErrorText;

enum DictKind: string
{
    case Enum = 'enum';
    case Tree = 'tree';

    public static function fromName(string $name): self
    {
        return self::tryFrom($name) ?? throw DictionaryException::invalid('kind', ErrorText::detail('dict_kind_enum_tree_only'));
    }
}
