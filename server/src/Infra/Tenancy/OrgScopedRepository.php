<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Tenancy;

use Doctrine\DBAL\Connection;
use Sandadmin\Domain\Tenancy\OrgContextInterface;
use Sandadmin\Domain\Tenancy\OrgSqlIsolation;
use Sandadmin\Http\OrgContextStore;

/**
 * 组织隔离仓储入口：SQL 先过形状门禁，组织参数只能由本类按活动
 * 请求作用域注入；调用方传 org_id、少传/多传位置参数或混用参数风格
 * 都直接拒绝。业务不得绕开本类自行绑定组织号。
 */
final class OrgScopedRepository
{
    /**
     * @param list<string> $scopedTables
     */
    public function __construct(
        private readonly Connection $connection,
        private readonly OrgContextInterface $org,
        private readonly array $scopedTables,
        private readonly ?OrgContextStore $orgContexts = null,
    ) {
    }

    /**
     * @param array<int|string, mixed> $params
     * @return array<string, mixed>|false
     */
    public function fetchAssociative(string $sql, array $params = []): array|false
    {
        return $this->connection->fetchAssociative($sql, $this->bind($sql, $params));
    }

    /**
     * @param array<int|string, mixed> $params
     * @return list<array<string, mixed>>
     */
    public function fetchAll(string $sql, array $params = []): array
    {
        return $this->connection->fetchAllAssociative($sql, $this->bind($sql, $params));
    }

    /** @param array<int|string, mixed> $params */
    public function executeStatement(string $sql, array $params = []): int|string
    {
        return $this->connection->executeStatement($sql, $this->bind($sql, $params));
    }

    /**
     * @param array<array-key, mixed> $params
     * @return array<int<0, max>|string, mixed>
     */
    private function bind(string $sql, array $params): array
    {
        OrgScopeGuard::requireActive($this->org, $this->orgContexts);
        $violations = OrgSqlIsolation::inspect($sql, $this->scopedTables);
        if ($violations !== []) {
            throw new \InvalidArgumentException('组织隔离 SQL 未通过形状校验：' . implode('；', $violations));
        }
        $orgId = $this->org->orgId();
        if ($orgId === null) {
            throw new \InvalidArgumentException('组织仓储缺少组织号');
        }

        if (preg_match('/\borg_id\s*=\s*:org_id/i', $sql) === 1 || self::insertUsesNamedOrg($sql)) {
            return $this->bindNamed($params, $orgId);
        }

        return $this->bindPositional($sql, $params, $orgId);
    }

    /**
     * @param array<array-key, mixed> $params
     * @return array<int<0, max>|string, mixed>
     */
    private function bindNamed(array $params, int $orgId): array
    {
        if (array_key_exists('org_id', $params)) {
            throw new \InvalidArgumentException('org_id 只能由组织仓储注入');
        }
        $bound = [];
        foreach ($params as $key => $value) {
            if (!is_string($key)) {
                throw new \InvalidArgumentException('组织隔离 SQL 不允许混用命名与位置参数');
            }
            $bound[$key] = $value;
        }
        $bound['org_id'] = $orgId;

        return $bound;
    }

    /**
     * @param array<array-key, mixed> $params
     * @return list<mixed>
     */
    private function bindPositional(string $sql, array $params, int $orgId): array
    {
        foreach (array_keys($params) as $key) {
            if (!is_int($key) || $key < 0) {
                throw new \InvalidArgumentException('组织隔离 SQL 不允许混用命名与位置参数');
            }
        }
        if (!array_is_list($params)) {
            throw new \InvalidArgumentException('组织隔离 SQL 参数数量不匹配');
        }
        $all = self::questionPositions($sql);
        $orgPositions = self::orgPredicatePositions($sql);
        $insertPosition = self::insertOrgQuestionPosition($sql);
        if ($insertPosition !== null && !in_array($insertPosition, $orgPositions, true)) {
            $orgPositions[] = $insertPosition;
        }
        sort($orgPositions);
        if ($orgPositions === []) {
            if ($all === []) {
                if ($params !== []) {
                    throw new \InvalidArgumentException('组织隔离 SQL 参数数量不匹配');
                }

                return [];
            }
            throw new \InvalidArgumentException('组织隔离 SQL 缺少由仓储注入的 org_id 参数');
        }
        $expected = count($all) - count($orgPositions);
        if (count($params) !== $expected) {
            throw new \InvalidArgumentException('组织隔离 SQL 参数数量不匹配');
        }

        $bound = [];
        $offset = 0;
        foreach ($all as $position) {
            if (in_array($position, $orgPositions, true)) {
                $bound[] = $orgId;
                continue;
            }
            $bound[] = $params[$offset];
            $offset++;
        }

        return $bound;
    }

    /** @return list<int> */
    private static function questionPositions(string $sql): array
    {
        $positions = [];
        $single = false;
        $double = false;
        $backtick = false;
        $length = strlen($sql);
        for ($index = 0; $index < $length; $index++) {
            $char = $sql[$index];
            if ($char === "'" && !$double && !$backtick) {
                if ($single && ($sql[$index + 1] ?? '') === "'") {
                    $index++;
                    continue;
                }
                $single = !$single;
                continue;
            }
            if ($char === '"' && !$single && !$backtick) {
                $double = !$double;
                continue;
            }
            if ($char === '`' && !$single && !$double) {
                $backtick = !$backtick;
                continue;
            }
            if ($char === '?' && !$single && !$double && !$backtick) {
                $positions[] = $index;
            }
        }

        return $positions;
    }

    /** @return list<int> */
    private static function orgPredicatePositions(string $sql): array
    {
        if (preg_match_all('/\borg_id\s*=\s*\?/i', $sql, $matches, PREG_OFFSET_CAPTURE) === false) {
            return [];
        }
        $positions = [];
        foreach ($matches[0] as [$text, $offset]) {
            $mark = strrpos($text, '?');
            if (is_int($mark)) {
                $positions[] = $offset + $mark;
            }
        }

        return $positions;
    }

    private static function insertUsesNamedOrg(string $sql): bool
    {
        if (preg_match('/\binsert\s+into\s+[^\s(]+\s*\(([^)]*)\)\s*values\s*\(([^)]*)\)/i', $sql, $matches) !== 1) {
            return false;
        }
        $columns = array_map('trim', explode(',', $matches[1]));
        $values = array_map('trim', explode(',', $matches[2]));
        foreach ($columns as $index => $column) {
            if (trim($column, '`"') === 'org_id') {
                return ($values[$index] ?? null) === ':org_id';
            }
        }

        return false;
    }

    private static function insertOrgQuestionPosition(string $sql): ?int
    {
        if (preg_match('/\binsert\s+into\s+[^\s(]+\s*\(([^)]*)\)\s*values\s*\(([^)]*)\)/i', $sql, $matches, PREG_OFFSET_CAPTURE) !== 1) {
            return null;
        }
        [$columnsText] = $matches[1];
        [$valuesText, $valuesOffset] = $matches[2];
        $columns = array_map('trim', explode(',', $columnsText));
        $values = array_map('trim', explode(',', $valuesText));
        $orgIndex = null;
        foreach ($columns as $index => $column) {
            if (trim($column, '`"') === 'org_id') {
                $orgIndex = $index;
                break;
            }
        }
        if (!is_int($orgIndex) || ($values[$orgIndex] ?? null) !== '?') {
            return null;
        }
        $marks = [];
        $searchFrom = 0;
        while (($mark = strpos($valuesText, '?', $searchFrom)) !== false) {
            $marks[] = $mark;
            $searchFrom = $mark + 1;
        }

        $ordinal = 0;
        foreach (array_slice($values, 0, $orgIndex) as $value) {
            $ordinal += substr_count($value, '?');
        }

        return $valuesOffset + ($marks[$ordinal] ?? 0);
    }
}
