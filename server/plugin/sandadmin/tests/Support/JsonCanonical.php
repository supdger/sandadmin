<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Support;

/**
 * json 列（pgsql jsonb / mysql json）都不保证保留写入键序；集成断言先
 * 规范化关联数组键序，列表顺序仍按业务语义参与比较。
 */
final class JsonCanonical
{
    public static function canonicalize(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        $canonical = [];
        foreach ($value as $key => $item) {
            $canonical[$key] = self::canonicalize($item);
        }
        if (!array_is_list($canonical)) {
            ksort($canonical);
        }

        return $canonical;
    }
}
