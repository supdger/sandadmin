<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Contract;

use PHPUnit\Framework\TestCase;
use Sandadmin\Domain\Mcp\ToolTier;
use Sandadmin\Infra\Mcp\Biz\BizDispatch;
use Sandadmin\Infra\Mcp\Biz\BusinessCatalog;

/**
 * 业务 MCP 工具登记表 ↔ contract/openapi.yaml 的机械对齐。
 * 登记表手写（契约 x-mcp 未落地前），本测试保证逐行不漂：
 * route+method 必须命中契约里的真实接口，权限码与错误码必须和契约
 * 完全一致，路径参数必须进入工具 input schema，派发表权限与登记权限一致。
 */
final class McpBusinessToolsTest extends TestCase
{
    public function testHostContractParsesClean(): void
    {
        $doc = ContractAssertions::parseHostDoc();
        self::assertSame([], $doc['problems'], implode("\n", $doc['problems']));
    }

    public function testEveryToolMapsToContractOperation(): void
    {
        $doc = ContractAssertions::parseHostDoc();
        $operations = [];
        foreach ($doc['operations'] as $operation) {
            $operations[$operation['method'] . ' ' . $operation['path']] = $operation;
        }

        $dispatched = BizDispatch::permissionOptions();
        foreach (BusinessCatalog::entries() as $entry) {
            $key = $entry['method'] . ' ' . $entry['route'];
            self::assertArrayHasKey($key, $operations, $entry['name'] . ' 的 ' . $key . ' 不在契约里');
            $operation = $operations[$key];
            self::assertSame($entry['permissions'], $operation['permission_codes'], $entry['name'] . ' 权限码与契约不一致');
            self::assertSame($entry['errors'], $operation['error_codes'], $entry['name'] . ' 错误码与契约不一致');
            self::assertPathParametersDeclared($entry, $operation['parameters']);
            if ($entry['tier'] === ToolTier::Read) {
                self::assertSame('GET', $entry['method'], $entry['name'] . ' 只读档必须映射 GET');
            }
            if ($entry['tier'] === ToolTier::HighRisk) {
                self::assertNotSame('GET', $entry['method'], $entry['name'] . ' 高危档不能映射只读接口');
                self::assertArrayNotHasKey($entry['operation'], $dispatched, $entry['name'] . ' 高危档不得进派发表');
            } else {
                self::assertSame($entry['permissions'], $dispatched[$entry['operation']] ?? null, $entry['name'] . ' 派发权限不一致');
            }
        }
    }

    public function testCrudCoverageInventoryIsComplete(): void
    {
        $expected = [
            'depts_create',
            'depts_delete',
            'depts_delete_check',
            'depts_tree',
            'depts_update',
            'dicts_create',
            'dicts_delete',
            'dicts_index',
            'dicts_item_create',
            'dicts_item_delete',
            'dicts_item_status',
            'dicts_item_update',
            'dicts_items_sort',
            'dicts_show',
            'dicts_update',
            'menus_create_group',
            'menus_create_link',
            'menus_delete',
            'menus_move',
            'menus_reset',
            'menus_tree',
            'menus_update',
            'menus_visible',
            'permission_tree',
            'posts_create',
            'posts_delete',
            'posts_index',
            'posts_update',
            'roles_copy',
            'roles_create',
            'roles_delete',
            'roles_index',
            'roles_permissions',
            'roles_save_permissions',
            'roles_show',
            'roles_status',
            'roles_update',
            'users_assign_roles',
            'users_create',
            'users_delete',
            'users_disable_check',
            'users_export',
            'users_index',
            'users_reset_password',
            'users_show',
            'users_status',
            'users_update',
        ];
        $got = [];
        foreach (BusinessCatalog::entries() as $entry) {
            $got[] = $entry['operation'];
        }
        sort($got);

        self::assertSame($expected, $got, 'CRUD 工具盘点与登记清单不一致');
    }

    public function testToolNamesDoNotCollideWithContractTools(): void
    {
        $doc = ContractAssertions::parseHostDoc();
        $declared = [];
        foreach ($doc['mcp_tools'] as $tool) {
            $declared[$tool['name']] = true;
        }
        foreach (BusinessCatalog::entries() as $entry) {
            self::assertArrayNotHasKey($entry['name'], $declared, $entry['name'] . ' 与契约 x-mcp-tools 撞名');
        }
    }

    /**
     * @param array{name: string, input: array<string, mixed>} $entry
     * @param list<array{name: string, in: string, required: bool}>  $parameters
     */
    private static function assertPathParametersDeclared(array $entry, array $parameters): void
    {
        $properties = $entry['input']['properties'] ?? [];
        if ($properties instanceof \stdClass) {
            $properties = [];
        }
        self::assertIsArray($properties, $entry['name'] . ' input.properties 形状不正确');
        $required = $entry['input']['required'] ?? [];
        self::assertIsArray($required, $entry['name'] . ' input.required 形状不正确');
        foreach ($parameters as $parameter) {
            if ($parameter['in'] !== 'path' || $parameter['required'] !== true) {
                continue;
            }
            $name = $parameter['name'];
            self::assertArrayHasKey($name, $properties, $entry['name'] . ' 未声明路径参数 ' . $name);
            self::assertContains($name, $required, $entry['name'] . ' 路径参数未必填 ' . $name);
            $schema = $properties[$name] ?? [];
            self::assertIsArray($schema, $entry['name'] . ' 路径参数 schema 形状不正确');
            self::assertSame('string', $schema['type'] ?? null, $entry['name'] . ' 路径参数类型必须是 string');
        }
    }
}
