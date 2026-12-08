<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Auth;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Query\QueryBuilder;

/**
 * 多角色数据范围求并集后的不可变结果。
 * 列名只接受字母、数字、下划线和点分段；所有编号都走绑定参数，绝不写进 SQL 文本。
 */
final readonly class DataScopeConstraint
{
    private const IDENTIFIER_PATTERN = '/^[A-Za-z_][A-Za-z0-9_]*(?:\.[A-Za-z_][A-Za-z0-9_]*)*$/';
    private const PREFIX_PATTERN = '/^[A-Za-z_][A-Za-z0-9_]*$/';

    /**
     * @param list<int> $ownDeptTreeIds
     * @param list<int> $customDeptIds
     */
    private function __construct(
        public bool $unrestricted,
        public ?int $selfUserId,
        public ?int $ownDeptId,
        public array $ownDeptTreeIds,
        public array $customDeptIds,
    ) {
    }

    public static function deny(): self
    {
        return new self(false, null, null, [], []);
    }

    public static function allowAll(): self
    {
        return new self(true, null, null, [], []);
    }

    /**
     * @param list<int> $ownDeptTreeIds
     * @param list<int> $customDeptIds
     */
    public static function restrict(?int $selfUserId, ?int $ownDeptId, array $ownDeptTreeIds, array $customDeptIds): self
    {
        return new self(
            false,
            self::positiveOrNull($selfUserId, '用户编号'),
            self::positiveOrNull($ownDeptId, '本部门编号'),
            self::positiveIds($ownDeptTreeIds, '下级部门编号'),
            self::positiveIds($customDeptIds, '自定义部门编号'),
        );
    }

    public function isDenied(): bool
    {
        return !$this->unrestricted
            && $this->selfUserId === null
            && $this->ownDeptId === null
            && $this->ownDeptTreeIds === []
            && $this->customDeptIds === [];
    }

    public function allowsUser(int $userId, ?int $deptId): bool
    {
        if ($this->unrestricted) {
            return true;
        }
        if ($this->selfUserId !== null && $userId === $this->selfUserId) {
            return true;
        }

        return $this->allowsDept($deptId);
    }

    public function allowsDept(?int $deptId): bool
    {
        if ($this->unrestricted) {
            return true;
        }
        if ($deptId === null || $deptId <= 0) {
            return false;
        }
        if ($this->ownDeptId !== null && $deptId === $this->ownDeptId) {
            return true;
        }

        return in_array($deptId, $this->ownDeptTreeIds, true)
            || in_array($deptId, $this->customDeptIds, true);
    }

    /**
     * 生成可并入仓储查询的 WHERE 片段。返回的 SQL 只含已校验列名和命名占位符；
     * 没有任何业务值被拼接进去。调用方禁止再把用户输入拼进该片段。
     */
    public function buildCondition(string $userIdColumn, string $deptColumn, string $parameterPrefix = 'data_scope'): DataScopeSql
    {
        $userIdColumn = self::identifier($userIdColumn);
        $deptColumn = self::identifier($deptColumn);
        if (preg_match(self::PREFIX_PATTERN, $parameterPrefix) !== 1) {
            throw new \InvalidArgumentException('数据范围参数前缀非法');
        }
        if ($this->unrestricted) {
            return new DataScopeSql('1=1');
        }
        if ($this->isDenied()) {
            return new DataScopeSql('1=0');
        }

        $parts = [];
        $params = [];
        $types = [];
        if ($this->selfUserId !== null) {
            $key = $parameterPrefix . '_self';
            $parts[] = $userIdColumn . ' = :' . $key;
            $params[$key] = $this->selfUserId;
        }
        if ($this->ownDeptId !== null) {
            $key = $parameterPrefix . '_dept';
            $parts[] = $deptColumn . ' = :' . $key;
            $params[$key] = $this->ownDeptId;
        }
        if ($this->ownDeptTreeIds !== []) {
            $key = $parameterPrefix . '_tree';
            $parts[] = $deptColumn . ' IN (:' . $key . ')';
            $params[$key] = $this->ownDeptTreeIds;
            $types[$key] = ArrayParameterType::INTEGER;
        }
        if ($this->customDeptIds !== []) {
            $key = $parameterPrefix . '_custom';
            $parts[] = $deptColumn . ' IN (:' . $key . ')';
            $params[$key] = $this->customDeptIds;
            $types[$key] = ArrayParameterType::INTEGER;
        }

        return new DataScopeSql('(' . implode(' OR ', $parts) . ')', $params, $types);
    }

    /** 把约束加到 DBAL 查询构造器；数组参数显式按整数数组绑定。 */
    public function applyToQuery(QueryBuilder $queryBuilder, string $userIdColumn, string $deptColumn, string $parameterPrefix = 'data_scope'): void
    {
        $condition = $this->buildCondition($userIdColumn, $deptColumn, $parameterPrefix);
        if ($condition->sql === '1=1') {
            return;
        }
        $queryBuilder->andWhere($condition->sql);
        foreach ($condition->params as $key => $value) {
            $type = $condition->types[$key] ?? null;
            if ($type === null) {
                $queryBuilder->setParameter($key, $value);
            } else {
                $queryBuilder->setParameter($key, $value, $type);
            }
        }
    }

    private static function identifier(string $name): string
    {
        if (preg_match(self::IDENTIFIER_PATTERN, $name) !== 1) {
            throw new \InvalidArgumentException('数据范围列名非法');
        }

        return $name;
    }

    private static function positiveOrNull(?int $id, string $label): ?int
    {
        if ($id === null) {
            return null;
        }
        if ($id <= 0) {
            throw new \InvalidArgumentException($label . '必须是正整数');
        }

        return $id;
    }

    /**
     * @param list<int> $ids
     *
     * @return list<int>
     */
    private static function positiveIds(array $ids, string $label): array
    {
        $result = [];
        foreach ($ids as $id) {
            if ($id <= 0) {
                throw new \InvalidArgumentException($label . '必须是正整数');
            }
            if (!in_array($id, $result, true)) {
                $result[] = $id;
            }
        }

        return $result;
    }
}
