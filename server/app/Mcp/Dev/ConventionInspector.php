<?php

declare(strict_types=1);

// SPDX-License-Identifier: MIT

namespace App\Mcp\Dev;

/** 只读开发规范探针：权限码、字典、菜单、生成区/手写区边界。 */
final class ConventionInspector
{
    public function __construct(private readonly string $repoRoot)
    {
    }

    /** @return array<string, mixed> */
    public function inspect(): array
    {
        return [
            'authoritative_contract' => [
                'openapi' => 'contract/openapi.yaml',
                'conventions' => 'contract/api-conventions.md',
            ],
            'permission_codes' => [
                'shape' => '<域>:<资源>:<动作>',
                'host_domain' => 'system',
                'plugin_domain' => 'sand_<插件词干>',
                'mcp_dev_scope_note' => 'mcp:dev:* 是 MCP 凭据 scope 命名空间，不进权限树',
                'declared_in' => 'contract/openapi.yaml x-permission / x-permissions / x-permission-tree',
            ],
            'dictionary' => [
                'rule' => '业务选项先查字典体系；新增类型和项走既有字典接口，不硬编码进页面。',
                'generated_permission_registry' => 'server/plugin/sandadmin/src/Contract/Generated/PermissionRegistry.php',
            ],
            'menus' => [
                'rule' => '侧栏菜单键由 contract/openapi.yaml x-sidebar-menus 机械生成；运行时菜单只消费注册表。',
                'generated_registry' => 'server/plugin/sandadmin/src/Contract/Generated/PermissionRegistry.php',
            ],
            'generated_vs_manual' => [
                'generated_zone' => [
                    'server/plugin/*/src/Contract/Generated/**',
                    'server/plugin/*/tests/Contract/Generated/**',
                    'server/plugin/*/config/*.generated.*',
                    'admin-web/src/api/v1/contract.generated.ts',
                    'database migration schema-contract.json',
                ],
                'manual_zone' => '除生成区和新增迁移文件以外的源码、文档、配置、契约源文件',
                'hard_rule' => '外部 Agent 严禁手改生成区；写入前必须经过 DevWriteGuard 登记、哈希校验和人工确认。',
                'migration_rule' => '迁移文件只允许新增编号文件；已落盘迁移不可覆盖，根目录为 PostgreSQL 方言，mysql/ 为 MySQL 方言。',
            ],
            'repository_documents' => [
                'agents' => file_exists($this->repoRoot . '/AGENTS.md') ? 'AGENTS.md' : null,
                'api_conventions' => file_exists($this->repoRoot . '/contract/api-conventions.md') ? 'contract/api-conventions.md' : null,
            ],
        ];
    }
}
