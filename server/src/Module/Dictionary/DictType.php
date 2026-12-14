<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Dictionary;

use Sandadmin\Application\Error\ErrorText;

final class DictType
{
    /** @var array<string, DictEntry> */
    private array $entries = [];

    /**
     * @param list<DictEntry> $entries
     */
    public function __construct(
        public readonly string $code,
        public readonly string $name,
        public readonly DictKind $kind,
        array $entries = [],
        public readonly int $revision = 0,
    ) {
        if ($revision < 0) {
            throw DictionaryException::invalid('revision', ErrorText::detail('dict_version_negative_forbidden'));
        }
        if (preg_match('/\A[a-z][a-z0-9_]{0,63}\z/', $code) !== 1) {
            throw DictionaryException::invalid('code', ErrorText::detail('group_code_snake_case_required'));
        }
        if ($name === '' || !mb_check_encoding($name, 'UTF-8') || mb_strlen($name, 'UTF-8') > 100) {
            throw DictionaryException::invalid('name', ErrorText::detail('group_name_empty_invalid_or_too_long'));
        }
        foreach ($entries as $entry) {
            if (isset($this->entries[$entry->value])) {
                throw DictionaryException::valueTaken($entry->value);
            }
            $this->entries[$entry->value] = $entry;
        }
        $this->checkShape();
    }

    /** @return list<DictEntry> */
    public function entries(): array
    {
        $entries = array_values($this->entries);
        usort($entries, static function (DictEntry $left, DictEntry $right): int {
            if ($left->sort !== $right->sort) {
                return $left->sort <=> $right->sort;
            }

            return strcmp($left->value, $right->value);
        });

        return $entries;
    }

    public function find(string $value): ?DictEntry
    {
        return $this->entries[$value] ?? null;
    }

    public function withEntry(DictEntry $entry): self
    {
        $entries = $this->entries;
        $entries[$entry->value] = $entry;

        return new self($this->code, $this->name, $this->kind, array_values($entries), $this->revision);
    }

    public function withoutEntry(string $value): self
    {
        $entries = $this->entries;
        unset($entries[$value]);

        return new self($this->code, $this->name, $this->kind, array_values($entries), $this->revision);
    }

    public function withRevision(int $revision): self
    {
        return new self($this->code, $this->name, $this->kind, $this->entries(), $revision);
    }

    private function checkShape(): void
    {
        foreach ($this->entries as $entry) {
            if ($this->kind === DictKind::Enum && !$entry->isRoot()) {
                throw DictionaryException::invalid('parent_value', ErrorText::detail('enum_dict_parent_forbidden'));
            }
            if ($this->kind === DictKind::Tree && !$entry->isRoot() && !isset($this->entries[(string) $entry->parentValue])) {
                throw DictionaryException::invalid('parent_value', ErrorText::detail('parent_value_missing'));
            }
        }
        foreach (array_keys($this->entries) as $value) {
            $seen = [$value => true];
            $cursor = $value;
            while (($entry = $this->entries[$cursor] ?? null) !== null && !$entry->isRoot()) {
                $cursor = (string) $entry->parentValue;
                if (isset($seen[$cursor])) {
                    throw DictionaryException::cyclicTree($value);
                }
                $seen[$cursor] = true;
            }
        }
    }
}
