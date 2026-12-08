<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Dictionary;

use Doctrine\DBAL\Connection;
use Sandadmin\Infra\Db\SqlDialect;
use Sandadmin\Module\Dictionary\DictEntry;
use Sandadmin\Module\Dictionary\DictKind;
use Sandadmin\Module\Dictionary\DictionaryException;
use Sandadmin\Module\Dictionary\DictionaryStore;
use Sandadmin\Module\Dictionary\DictType;

/** 双库字典存储；kind 与 parent_value 列见候选迁移草案，未迁移时 fail-closed。 */
final class DbalDictionaryStore implements DictionaryStore
{
    private ?SqlDialect $dialect = null;

    public function __construct(private readonly Connection $connection)
    {
    }

    public function find(string $code): ?DictType
    {
        $type = $this->connection->fetchAssociative(
            'SELECT id, code, name, kind, revision FROM sand_system_dict_type WHERE code = :code',
            ['code' => $code],
        );
        if ($type === false) {
            return null;
        }
        $typeId = $this->rowInt($type['id'] ?? null);
        $rows = $this->connection->fetchAllAssociative(
            'SELECT label, value, parent_value, status, sort FROM sand_system_dict_item'
            . ' WHERE type_id = :type_id ORDER BY sort, value',
            ['type_id' => $typeId],
        );
        $entries = [];
        foreach ($rows as $row) {
            $parent = $row['parent_value'] ?? null;
            $entries[] = new DictEntry(
                $this->rowString($row['value'] ?? null),
                $this->rowString($row['label'] ?? null),
                is_string($parent) && $parent !== '' ? $parent : null,
                $this->rowInt($row['status'] ?? 2) === 1,
                $this->rowInt($row['sort'] ?? 0),
            );
        }

        return new DictType(
            $this->rowString($type['code'] ?? null),
            $this->rowString($type['name'] ?? null),
            DictKind::fromName($this->rowString($type['kind'] ?? 'enum')),
            $entries,
            $this->rowInt($type['revision'] ?? 1),
        );
    }

    public function save(DictType $type): void
    {
        $this->checkLengths($type);
        $this->connection->transactional(function () use ($type): void {
            $current = $this->findTypeRow($type->code);
            if ($current === null) {
                if ($type->revision !== 0) {
                    throw DictionaryException::concurrentEdit($type->code);
                }
                $inserted = $this->dialect()->insertAndReturn(
                    $this->connection,
                    'INSERT INTO sand_system_dict_type (code, name, kind, revision) VALUES (:code, :name, :kind, 1)',
                    ['code' => $type->code, 'name' => $type->name, 'kind' => $type->kind->value],
                    'sand_system_dict_type',
                    ['id'],
                );
                $typeId = $this->rowInt($inserted['id'] ?? null);
            } else {
                $typeId = $current['id'];
                $affectedRows = (int) $this->connection->executeStatement(
                    'UPDATE sand_system_dict_type SET name = :name, kind = :kind, revision = revision + 1,'
                    . ' update_time = CURRENT_TIMESTAMP WHERE id = :id AND revision = :revision',
                    [
                        'name' => $type->name,
                        'kind' => $type->kind->value,
                        'id' => $typeId,
                        'revision' => $type->revision,
                    ],
                );
                if ($affectedRows !== 1) {
                    throw DictionaryException::concurrentEdit($type->code);
                }
            }
            $this->saveEntries($typeId, $type);
        });
    }

    public function remove(string $code): void
    {
        $this->connection->executeStatement('DELETE FROM sand_system_dict_type WHERE code = :code', ['code' => $code]);
    }

    public function all(): array
    {
        $rows = $this->connection->fetchAllAssociative('SELECT code FROM sand_system_dict_type ORDER BY code');
        $types = [];
        foreach ($rows as $row) {
            $type = $this->find($this->rowString($row['code'] ?? null));
            if ($type !== null) {
                $types[] = $type;
            }
        }

        return $types;
    }

    private function saveEntries(int $typeId, DictType $type): void
    {
        $rows = $this->connection->fetchAllAssociative(
            'SELECT id, value FROM sand_system_dict_item WHERE type_id = :type_id',
            ['type_id' => $typeId],
        );
        $existing = [];
        foreach ($rows as $row) {
            $existing[$this->rowString($row['value'] ?? null)] = $this->rowInt($row['id'] ?? null);
        }
        $keep = [];
        foreach ($type->entries() as $entry) {
            $keep[$entry->value] = true;
            $params = [
                'label' => $entry->label,
                'parent_value' => $entry->parentValue,
                'status' => $entry->isEnabled ? 1 : 2,
                'sort' => $entry->sort,
                'type_id' => $typeId,
                'value' => $entry->value,
            ];
            if (isset($existing[$entry->value])) {
                $params['id'] = $existing[$entry->value];
                $this->connection->executeStatement(
                    'UPDATE sand_system_dict_item SET label = :label, parent_value = :parent_value,'
                    . ' status = :status, sort = :sort, update_time = CURRENT_TIMESTAMP WHERE id = :id',
                    $params,
                );
                continue;
            }
            $this->connection->executeStatement(
                'INSERT INTO sand_system_dict_item (type_id, label, value, parent_value, status, sort)'
                . ' VALUES (:type_id, :label, :value, :parent_value, :status, :sort)',
                $params,
            );
        }
        foreach ($existing as $value => $id) {
            if (!isset($keep[$value])) {
                $this->connection->executeStatement('DELETE FROM sand_system_dict_item WHERE id = :id', ['id' => $id]);
            }
        }
    }

    /** @return array{id: int, revision: int}|null */
    private function findTypeRow(string $code): ?array
    {
        $row = $this->connection->fetchAssociative(
            'SELECT id, revision FROM sand_system_dict_type WHERE code = :code',
            ['code' => $code],
        );
        if ($row === false) {
            return null;
        }

        return [
            'id' => $this->rowInt($row['id'] ?? null),
            'revision' => $this->rowInt($row['revision'] ?? null),
        ];
    }

    private function checkLengths(DictType $type): void
    {
        if (mb_strlen($type->name, 'UTF-8') > 20) {
            throw DictionaryException::invalid('name', '当前表结构分组名称最多 20 个字');
        }
        foreach ($type->entries() as $entry) {
            if (mb_strlen($entry->label, 'UTF-8') > 20 || mb_strlen($entry->value, 'UTF-8') > 64) {
                throw DictionaryException::invalid('value', '当前表结构选项名称最多 20 个字、值最多 64 字符');
            }
        }
    }

    private function rowString(mixed $value): string
    {
        if (!is_string($value) && !is_numeric($value)) {
            throw new \RuntimeException('数据库返回了非法字符串列');
        }

        return (string) $value;
    }

    private function rowInt(mixed $value): int
    {
        if (!is_int($value) && !is_numeric($value)) {
            throw new \RuntimeException('数据库返回了非法数字列');
        }

        return (int) $value;
    }

    private function dialect(): SqlDialect
    {
        return $this->dialect ??= SqlDialect::fromConnection($this->connection);
    }
}
