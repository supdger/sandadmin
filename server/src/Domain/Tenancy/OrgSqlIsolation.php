<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Tenancy;

/**
 * 组织隔离 SQL 形状检查。它是静态门禁的保守判官：只放行明确的
 * 当前组织等值参数条件，无法证明安全的形状一律判红，不靠运行时兜底。
 */
final class OrgSqlIsolation
{
    private const SAFE_ORG_PREDICATE = '/(?:^|\W)org_id\s*=\s*(?:\?|:org_id)(?=\W|$)/';

    /**
     * @param list<string> $scopedTables 含 org_id 的表名（小写蛇形，不带引号）
     * @return list<string>
     */
    public static function inspect(string $sql, array $scopedTables = []): array
    {
        $normalized = self::normalizeSql($sql);
        $mentionsOrg = preg_match('/\borg_id\b/', $normalized) === 1;
        $scopedReferences = self::scopedTableReferenceCount($normalized, $scopedTables);
        $referencesScopedTable = $scopedReferences > 0;
        if (!$mentionsOrg && !$referencesScopedTable) {
            return [];
        }
        if (!self::isSql($normalized)) {
            return self::looksLikeSqlFragment($normalized, $mentionsOrg, $referencesScopedTable)
                ? ['组织隔离 SQL 不允许拆成分段拼接，必须保留完整可校验语句']
                : [];
        }

        $violations = [];
        if ($referencesScopedTable && !$mentionsOrg) {
            $violations[] = '访问组织隔离表但没有 org_id 条件';
        }
        foreach (self::dangerousPatterns() as $pattern => $message) {
            if (preg_match($pattern, $normalized) === 1) {
                $violations[] = $message;
            }
        }
        if (preg_match('/\bunion(?:\s+all)?\b/', $normalized) === 1) {
            $violations[] = '组织隔离 SQL 不允许 UNION 绕过逐支校验';
        }
        if (preg_match('/\bor\b/', $normalized) === 1) {
            $violations[] = '组织隔离条件不允许被 OR 分支旁路';
        }
        if (self::mixesOrgParameterStyles($normalized)) {
            $violations[] = '组织隔离 SQL 不允许混用命名与位置组织参数';
        }
        if (self::changesOrgColumn($normalized)) {
            $violations[] = '组织隔离 UPDATE 不允许改写 org_id 归属列';
        }

        if (preg_match('/^\s*insert\b/', $normalized) === 1) {
            if (preg_match('/\binsert\s+into\b[\s\S]*\bselect\b/', $normalized) === 1) {
                $violations[] = '组织隔离 INSERT 不允许 INSERT SELECT 搬运数据';
            }
            if (preg_match('/\bvalues\b[\s\S]*\)\s*,\s*\(/', $normalized) === 1) {
                $violations[] = '组织隔离 INSERT 不允许静态门禁无法逐行核验的多行 VALUES';
            }
            if (!self::hasInsertOrgValue($normalized)) {
                $violations[] = '组织隔离 INSERT 必须用参数写入 org_id';
            }
        } else {
            $safePredicates = self::safeOrgPredicateCount($normalized);
            if ($safePredicates === 0) {
                $violations[] = '组织隔离读写必须有 org_id = ? 或 org_id = :org_id 参数条件';
            } elseif ($referencesScopedTable && $safePredicates < $scopedReferences) {
                $violations[] = 'JOIN 或子查询里的每处组织表引用都必须各有一条当前组织等值参数条件';
            }
        }

        return array_values(array_unique($violations));
    }

    /** @return array<string, string> */
    private static function dangerousPatterns(): array
    {
        return [
            '/\borg_id\s+is\s+(?:not\s+)?null\b/' => 'org_id IS NULL/IS NOT NULL 属于跨组织放行分支',
            '/\borg_id\s*(?:<>|!=)/' => 'org_id 反向不等条件会纳入其他组织',
            '/\borg_id\s+(?:not\s+)?in\s*\(/' => 'org_id IN/NOT IN 不能证明只含当前组织',
            '/\borg_id\s+(?:not\s+)?between\b/' => 'org_id 范围条件会跨组织',
            '/\borg_id\s*(?:<|>|<=|>=)/' => 'org_id 范围条件会跨组织',
            '/\borg_id\s*=\s*(?:null|[-+]?\d+|\'[^\']*\'|"[^"]*")/' => 'org_id 不允许绑定字面量，必须绑定当前组织参数',
        ];
    }

    /** @param list<string> $scopedTables */
    private static function scopedTableReferenceCount(string $sql, array $scopedTables): int
    {
        $count = 0;
        foreach ($scopedTables as $table) {
            $table = strtolower(trim($table));
            if ($table === '' || preg_match('/^[a-z][a-z0-9_]*$/', $table) !== 1) {
                continue;
            }
            $pattern = '/\b(?:from|join|update|into)\s+(?:only\s+)?(?:["`]?[a-z][a-z0-9_]*["`]?\.)?["`]?'
                . preg_quote($table, '/') . '["`]?(?=\s|$|[,;()])/';
            $matched = preg_match_all($pattern, $sql);
            if (is_int($matched)) {
                $count += $matched;
            }
        }

        return $count;
    }

    private static function safeOrgPredicateCount(string $sql): int
    {
        $count = preg_match_all(self::SAFE_ORG_PREDICATE, $sql);

        return is_int($count) ? $count : 0;
    }

    private static function mixesOrgParameterStyles(string $sql): bool
    {
        return preg_match('/(?:^|\W)org_id\s*=\s*\?(?=\W|$)/', $sql) === 1
            && preg_match('/(?:^|\W)org_id\s*=\s*:org_id(?=\W|$)/', $sql) === 1;
    }

    private static function changesOrgColumn(string $sql): bool
    {
        if (preg_match('/^\s*update\b[\s\S]*?\bset\b([\s\S]*?)(?:\bwhere\b|$)/', $sql, $matches) !== 1) {
            return false;
        }

        return preg_match('/(?:^|\W)org_id\s*=/', $matches[1]) === 1;
    }

    private static function hasInsertOrgValue(string $sql): bool
    {
        if (preg_match('/\binsert\s+into\s+[^\s(]+\s*\(([^)]*)\)\s*values\s*\(([^)]*)\)/', $sql, $matches) !== 1) {
            return false;
        }
        $columns = array_map('trim', explode(',', $matches[1]));
        $values = array_map('trim', explode(',', $matches[2]));
        $position = array_search('org_id', array_map(static fn (string $column): string => trim($column, '`"'), $columns), true);
        if (!is_int($position) || !array_key_exists($position, $values)) {
            return false;
        }

        return $values[$position] === '?' || $values[$position] === ':org_id';
    }

    private static function looksLikeSqlFragment(string $sql, bool $mentionsOrg, bool $referencesScopedTable): bool
    {
        if ($mentionsOrg && preg_match('/\b(?:select|insert|update|delete|where|and|or|join|set|values|from)\b|\borg_id\s*(?:=|<|>|!|is\b|(?:not\s+)?in\b|between\b)/', $sql) === 1) {
            return true;
        }

        return $referencesScopedTable && preg_match('/\b(?:select|insert|update|delete|where|join|from|into)\b/', $sql) === 1;
    }

    private static function normalizeSql(string $sql): string
    {
        $withoutBlockComments = preg_replace('~/\*.*?\*/~s', ' ', $sql);
        $withoutLineComments = preg_replace('~(--|#)[^\r\n]*~', ' ', $withoutBlockComments ?? $sql);
        $whitespace = preg_replace('/\s+/', ' ', $withoutLineComments ?? $sql);

        return strtolower(trim($whitespace ?? $sql));
    }

    private static function isSql(string $sql): bool
    {
        return preg_match('/^\s*(select|insert|update|delete|with)\b/', $sql) === 1;
    }
}
