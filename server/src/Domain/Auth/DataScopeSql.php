<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Auth;

use Doctrine\DBAL\ArrayParameterType;

/**
 * 一段只含内部固定列名和绑定占位符的查询约束。
 * params 只存整数或整数数组；调用方必须按 types 绑定数组参数。
 */
final readonly class DataScopeSql
{
    /**
     * @param array<string, int|list<int>> $params
     * @param array<string, ArrayParameterType> $types
     */
    public function __construct(
        public string $sql,
        public array $params = [],
        public array $types = [],
    ) {
        if ($sql === '') {
            throw new \InvalidArgumentException('数据范围约束不能为空');
        }
    }
}
