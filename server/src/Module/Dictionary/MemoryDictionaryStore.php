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
        $current = $this->types[$type->code] ?? null;
        if ($current === null) {
            if ($type->revision !== 0) {
                throw DictionaryException::concurrentEdit($type->code);
            }
            $this->types[$type->code] = $type->withRevision(1);
            return;
        }
        if ($current->revision !== $type->revision) {
            throw DictionaryException::concurrentEdit($type->code);
        }
        $this->types[$type->code] = $type->withRevision($current->revision + 1);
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
