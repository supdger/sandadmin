<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Dictionary;

/** 内存字典存储，供测试与开发替身使用；持久化走同一接口替换。 */
final class MemoryDictionaryStore implements DictionaryStore
{
    /** @var array<string, DictType> */
    private array $types = [];

    public function find(string $code): ?DictType
    {
        return $this->types[$code] ?? null;
    }

    public function save(DictType $type): void
    {
        $this->types[$type->code] = $type;
    }

    public function remove(string $code): void
    {
        unset($this->types[$code]);
    }

    public function all(): array
    {
        $types = array_values($this->types);
        usort($types, static fn (DictType $left, DictType $right): int => $left->code <=> $right->code);

        return $types;
    }

    public function clear(): void
    {
        $this->types = [];
    }
}
