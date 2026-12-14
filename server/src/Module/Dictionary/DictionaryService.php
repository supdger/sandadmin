<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Dictionary;

use Sandadmin\Application\Error\ErrorText;

final class DictionaryService
{
    public function __construct(private readonly DictionaryStore $store)
    {
    }

    public function createType(string $code, string $name, DictKind $kind): DictType
    {
        if ($this->store->find($code) !== null) {
            throw DictionaryException::invalid('code', ErrorText::detail('group_code_exists'));
        }
        $type = new DictType($code, $name, $kind);
        $this->store->save($type);

        return $type;
    }

    public function putType(string $code, string $name, DictKind $kind): DictType
    {
        $type = $this->requireType($code);
        $type = new DictType($code, $name, $kind, $type->entries(), $type->revision);
        $this->store->save($type);

        return $type;
    }

    public function createEntry(string $code, DictEntry $entry): DictType
    {
        $type = $this->requireType($code);
        if ($type->find($entry->value) !== null) {
            throw DictionaryException::valueTaken($entry->value);
        }
        $type = $type->withEntry($entry);
        $this->store->save($type);

        return $type;
    }

    public function putEntry(string $code, DictEntry $entry): DictType
    {
        $type = $this->requireType($code)->withEntry($entry);
        $this->store->save($type);

        return $type;
    }

    public function removeEntry(string $code, string $value): DictType
    {
        $type = $this->requireType($code);
        if ($type->find($value) === null) {
            throw DictionaryException::missingValue($code, $value);
        }
        $type = $type->withoutEntry($value);
        $this->store->save($type);

        return $type;
    }

    public function removeType(string $code): void
    {
        $this->requireType($code);
        $this->store->remove($code);
    }

    public function assertValue(string $code, string $value): void
    {
        $type = $this->requireType($code);
        $entry = $type->find($value);
        if ($entry === null || !$entry->isEnabled || !$this->chainEnabled($type, $entry)) {
            throw DictionaryException::missingValue($code, $value);
        }
    }

    /** @param list<string> $values */
    public function assertValues(string $code, array $values): void
    {
        foreach ($values as $value) {
            $this->assertValue($code, $value);
        }
    }

    /** @return list<string> */
    public function values(string $code): array
    {
        $type = $this->requireType($code);
        $values = [];
        foreach ($type->entries() as $entry) {
            if ($entry->isEnabled && $this->chainEnabled($type, $entry)) {
                $values[] = $entry->value;
            }
        }

        return $values;
    }

    /**
     * 树形输出按 sort 与 value 排序；枚举字典也返回一层根节点。
     *
     * @return list<DictNode>
     */
    public function tree(string $code): array
    {
        return $this->buildTree($this->requireType($code), null);
    }

    private function requireType(string $code): DictType
    {
        return $this->store->find($code) ?? throw DictionaryException::missingType($code);
    }

    private function chainEnabled(DictType $type, DictEntry $entry): bool
    {
        $cursor = $entry;
        while (!$cursor->isRoot()) {
            $parent = $type->find((string) $cursor->parentValue);
            if ($parent === null || !$parent->isEnabled) {
                return false;
            }
            $cursor = $parent;
        }

        return true;
    }

    /** @return list<DictNode> */
    private function buildTree(DictType $type, ?string $parentValue): array
    {
        $nodes = [];
        foreach ($type->entries() as $entry) {
            $sameLevel = $parentValue === null ? $entry->isRoot() : $entry->parentValue === $parentValue;
            if (!$sameLevel) {
                continue;
            }
            $nodes[] = new DictNode(
                $entry->value,
                $entry->label,
                $entry->sort,
                $this->buildTree($type, $entry->value),
            );
        }

        return $nodes;
    }
}
