<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Module\Org;

use PHPUnit\Framework\TestCase;
use Sandadmin\Module\Org\OrgException;
use Sandadmin\Module\Org\RoleService;
use Sandadmin\Tests\Support\Disconnected;

/** 角色列表查询参数必须先校验，非法值不能悄悄变成默认值进 SQL。 */
final class RoleSearchValidationTest extends TestCase
{
    private function roles(): RoleService
    {
        return Disconnected::make(RoleService::class);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function invalidQueries(): iterable
    {
        yield '非数字页码' => [['page' => 'abc'], 'page'];
        yield '小数页码' => [['page' => '1.5'], 'page'];
        yield '零页码' => [['page' => '0'], 'page'];
        yield '小数分页大小' => [['page_size' => '20.5'], 'page_size'];
        yield '过大分页大小' => [['page_size' => '101'], 'page_size'];
        yield '超长搜索词' => [['keyword' => str_repeat('长', 65)], 'keyword'];
        yield '数组搜索词' => [['keyword' => ['管理员']], 'keyword'];
        yield '非法状态' => [['status' => 'locked'], 'status'];
    }

    /**
     * @param array<string, mixed> $query
     *
     * @dataProvider invalidQueries
     */
    public function testRejectsInvalidQueryBeforeStorage(array $query, string $field): void
    {
        try {
            $this->roles()->search($query);
            self::fail('非法查询条件应被拒绝');
        } catch (OrgException $error) {
            self::assertSame(422, $error->status);
            self::assertArrayHasKey($field, $error->fields);
        }
    }
}
