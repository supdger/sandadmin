<?php

declare(strict_types=1);

namespace Sandadmin\PluginScaffold;

use RuntimeException;

final class PluginScaffolder
{
    /** @return array<string, string> */
    public function create(string $targetDir, PluginDefinition $plugin): array
    {
        if (is_file($targetDir)) {
            throw new RuntimeException('目标路径已是文件：' . $targetDir);
        }
        if (is_dir($targetDir) && (scandir($targetDir) ?: []) !== ['.', '..']) {
            throw new RuntimeException('目标目录必须为空：' . $targetDir);
        }
        if (!is_dir($targetDir) && !mkdir($targetDir, 0755, true) && !is_dir($targetDir)) {
            throw new RuntimeException('无法创建目标目录：' . $targetDir);
        }

        $written = [];
        foreach ($this->buildTemplates($plugin) as $path => $template) {
            $target = rtrim($targetDir, '/') . '/' . $path;
            $parent = dirname($target);
            if (!is_dir($parent) && !mkdir($parent, 0755, true) && !is_dir($parent)) {
                throw new RuntimeException('无法创建目录：' . $parent);
            }
            if (file_put_contents($target, $template) === false) {
                throw new RuntimeException('无法写入文件：' . $target);
            }
            $written[$path] = $target;
        }

        return $written;
    }

    /** @return array<string, string> */
    public function buildTemplates(PluginDefinition $plugin): array
    {
        $titleJson = json_encode($plugin->title, JSON_UNESCAPED_UNICODE);
        if (!is_string($titleJson)) {
            throw new RuntimeException('插件中文名 JSON 编码失败');
        }
        $replace = [
            '{{APP}}' => $plugin->app,
            '{{STEM}}' => $plugin->stem,
            '{{NAMESPACE}}' => $plugin->namespace,
            '{{TITLE}}' => $plugin->title,
            '{{TITLE_JSON}}' => $titleJson,
            '{{RESOURCE}}' => $plugin->resource,
            '{{RESOURCE_CLASS}}' => $plugin->resourceClass,
            '{{RESOURCE_PLURAL}}' => $plugin->resourcePlural,
            '{{TABLE}}' => $plugin->table,
            '{{PERMISSION_DOMAIN}}' => $plugin->permissionDomain,
            '{{DATABASES_JSON}}' => json_encode($plugin->databases, JSON_UNESCAPED_SLASHES),
            '{{YEAR}}' => gmdate('Y'),
        ];

        $templates = [];
        foreach ($this->rawTemplates() as $path => $template) {
            $path = strtr($path, [
                '{{RESOURCE}}' => $plugin->resource,
                '{{RESOURCE_CLASS}}' => $plugin->resourceClass,
                '{{RESOURCE_PLURAL}}' => $plugin->resourcePlural,
                '{{APP}}' => $plugin->app,
            ]);
            $templates[$path] = strtr($template, $replace);
        }

        return $templates;
    }

    /** @return array<string, string> */
    private function rawTemplates(): array
    {
        $manifest = <<<'JSON'
{
  "app": "{{APP}}",
  "version": "0.1.0",
  "license": "MIT",
  "kernel_api_min": "1.0.0",
  "kernel_api_max": "1.999.999",
  "databases": {{DATABASES_JSON}},
  "frontend": {
    "entry": "web/index.tsx",
    "route_prefix": "/plugin/{{APP}}"
  },
  "migrations": {
    "path": "migrations",
    "sequence": [
      "0001_create_{{RESOURCE}}"
    ]
  },
  "menus": [
    {
      "key": "home",
      "path": "/plugin/{{APP}}",
      "title": {{TITLE_JSON}},
      "title_key": "menu.home",
      "permission": "{{PERMISSION_DOMAIN}}:{{RESOURCE}}:read",
      "sort": 100
    }
  ],
  "locales": {
    "backend": "locales",
    "frontend": "web/locales"
  },
  "settings_categories": [],
  "personal_settings_categories": [],
  "search_sources": [],
  "notification_sources": [],
  "cron_tasks": [],
  "file_usages": [],
  "workbench_cards": [],
  "option_groups": []
}

JSON;

        return [
            '.gitignore' => <<<'TEXT'
/vendor/
/node_modules/
/.phpunit.cache/
/dist/
.env

TEXT,
            'plugin.json' => $manifest,
            'manifest.json' => $manifest,
            'LICENSE' => <<<'TEXT'
MIT License

Copyright (c) {{YEAR}} {{TITLE}} contributors

Permission is hereby granted, free of charge, to any person obtaining a copy
of this software and associated documentation files (the "Software"), to deal
in the Software without restriction, including without limitation the rights
to use, copy, modify, merge, publish, distribute, sublicense, and/or sell
copies of the Software, and to permit persons to whom the Software is
furnished to do so, subject to the following conditions:

The above copyright notice and this permission notice shall be included in all
copies or substantial portions of the Software.

THE SOFTWARE IS PROVIDED "AS IS", WITHOUT WARRANTY OF ANY KIND, EXPRESS OR
IMPLIED, INCLUDING BUT NOT LIMITED TO THE WARRANTIES OF MERCHANTABILITY,
FITNESS FOR A PARTICULAR PURPOSE AND NONINFRINGEMENT. IN NO EVENT SHALL THE
AUTHORS OR COPYRIGHT HOLDERS BE LIABLE FOR ANY CLAIM, DAMAGES OR OTHER
LIABILITY, WHETHER IN AN ACTION OF CONTRACT, TORT OR OTHERWISE, ARISING FROM,
OUT OF OR IN CONNECTION WITH THE SOFTWARE OR THE USE OR OTHER DEALINGS IN THE
SOFTWARE.

TEXT,
            'README.md' => <<<'TEXT'
# {{TITLE}}

`{{APP}}` 是 SandAdmin 1.x 插件。骨架按 PackageOps 清单、双库迁移、雪花 bigint 主键、`org_id` 数据隔离、Semi Design 前端挂载和 MIT 许可证生成。

## 开发顺序

1. 先冻结接口、权限码、表结构和错误码，再写业务实现。
2. 后端代码放 `server/src`，测试放 `server/tests`，前端源码放 `web`。
3. PostgreSQL 迁移放 `migrations`，MySQL 8.4 同名迁移放 `migrations/mysql`；每个 `.sql` 必须有同名 `.down.sql`。
4. 打包前补齐真实 `composer.lock` 与 `pnpm-lock.yaml`，生成 CycloneDX SBOM，并由发布流程签名。
5. 用 `sand-plugin-check <插件目录>` 检查规范，再按宿主文档做隔离环境安装验收。

## 权限

- 读取：`{{PERMISSION_DOMAIN}}:{{RESOURCE}}:read`
- 新建：`{{PERMISSION_DOMAIN}}:{{RESOURCE}}:create`

接口统一挂 `/api/admin/v1/plugin/{{APP}}/{{RESOURCE_PLURAL}}`，雪花 ID 在接口里始终按字符串处理。

TEXT,
            'composer.json' => <<<'JSON'
{
  "name": "sandadmin-plugin/{{APP}}",
  "description": "{{TITLE}} SandAdmin 1.x plugin",
  "type": "library",
  "license": "MIT",
  "require": {
    "php": ">=8.4",
    "doctrine/dbal": "^4.2"
  },
  "require-dev": {
    "phpunit/phpunit": "^11.5"
  },
  "autoload": {
    "psr-4": {
      "{{NAMESPACE}}\\": "server/src/"
    }
  },
  "autoload-dev": {
    "psr-4": {
      "{{NAMESPACE}}\\Tests\\": "server/tests/"
    }
  },
  "scripts": {
    "test": "phpunit --testsuite integration"
  }
}

JSON,
            'package.json' => <<<'JSON'
{
  "name": "{{APP}}-web",
  "private": true,
  "version": "0.1.0",
  "type": "module",
  "packageManager": "pnpm@12.16.1",
  "scripts": {
    "test": "vitest run",
    "typecheck": "tsc --noEmit"
  },
  "dependencies": {
    "@douyinfe/semi-icons": "2.104.0",
    "@douyinfe/semi-ui": "2.104.0",
    "react": "19.1.10",
    "react-dom": "19.1.10",
    "react-i18next": "17.1.9",
    "react-router": "7.18.5"
  },
  "devDependencies": {
    "@testing-library/jest-dom": "7.0.1",
    "@testing-library/react": "16.3.3",
    "@types/node": "24.19.2",
    "@types/react": "19.3.0",
    "@types/react-dom": "19.3.0",
    "jsdom": "30.1.3",
    "typescript": "5.9.3",
    "vitest": "4.1.12"
  }
}

JSON,
            'phpunit.xml.dist' => <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<phpunit xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"
         xsi:noNamespaceSchemaLocation="https://schema.phpunit.de/11.5/phpunit.xsd"
         bootstrap="server/tests/bootstrap.php"
         colors="true"
         failOnWarning="true"
         failOnRisky="true"
         cacheDirectory=".phpunit.cache">
    <testsuites>
        <testsuite name="integration">
            <directory>server/tests/Integration</directory>
        </testsuite>
    </testsuites>
    <source>
        <include>
            <directory>server/src</directory>
        </include>
    </source>
</phpunit>

XML,
            'tsconfig.json' => <<<'JSON'
{
  "compilerOptions": {
    "target": "ES2022",
    "useDefineForClassFields": true,
    "lib": ["DOM", "DOM.Iterable", "ES2022"],
    "allowJs": false,
    "skipLibCheck": true,
    "esModuleInterop": true,
    "allowSyntheticDefaultImports": true,
    "strict": true,
    "forceConsistentCasingInFileNames": true,
    "module": "ESNext",
    "moduleResolution": "Bundler",
    "resolveJsonModule": true,
    "isolatedModules": true,
    "noEmit": true,
    "jsx": "react-jsx",
    "baseUrl": ".",
    "paths": {
      "@/*": ["test-support/host/*"]
    }
  },
  "include": ["web"]
}

JSON,
            'contract/openapi.yaml' => <<<'YAML'
openapi: 3.1.0
info:
  title: {{TITLE_JSON}}
  version: 0.1.0
paths:
  /api/admin/v1/plugin/{{APP}}/{{RESOURCE_PLURAL}}:
    get:
      operationId: list{{RESOURCE_CLASS}}
      x-permission: '{{PERMISSION_DOMAIN}}:{{RESOURCE}}:read'
      parameters:
        - name: cursor
          in: query
          schema:
            type: string
      responses:
        '200':
          description: 列表
    post:
      operationId: create{{RESOURCE_CLASS}}
      x-permission: '{{PERMISSION_DOMAIN}}:{{RESOURCE}}:create'
      responses:
        '200':
          description: 已创建

YAML,
            'migrations/0001_create_{{RESOURCE}}.sql' => <<<'SQL'
-- sandadmin 1.x 插件 {{APP}} · 迁移 0001
-- 迁移版本（release_version）：0.1.0；兼容标记：compatible
-- 目标数据库：PostgreSQL 15/17；由内核迁移执行器执行，本文件不写事务语句。
-- 结构变更：新建 {{TABLE}}；雪花 bigint 主键由应用层发号，接口输出字符串。

CREATE TABLE IF NOT EXISTS {{TABLE}} (
    id          bigint          NOT NULL,
    org_id      bigint          NOT NULL,
    title       varchar(200)    NOT NULL,
    state       varchar(32)     NOT NULL DEFAULT 'draft',
    created_by  bigint,
    updated_by  bigint,
    create_time timestamptz(0)  NOT NULL DEFAULT CURRENT_TIMESTAMP,
    update_time timestamptz(0),
    delete_time timestamptz(0),
    CONSTRAINT pk_{{TABLE}} PRIMARY KEY (id),
    CONSTRAINT ck_{{TABLE}}_state CHECK (state IN ('draft', 'submitted', 'approved', 'rejected', 'cancelled'))
);

CREATE INDEX IF NOT EXISTS ix_{{TABLE}}_org_id
    ON {{TABLE}} (org_id, id DESC) WHERE delete_time IS NULL;

COMMENT ON TABLE {{TABLE}} IS '{{TITLE}}记录';
COMMENT ON COLUMN {{TABLE}}.org_id IS '组织隔离号，由 SandIAM 租户上下文解析';

SQL,
            'migrations/0001_create_{{RESOURCE}}.down.sql' => <<<'SQL'
-- sandadmin 1.x 插件 {{APP}} · 迁移 0001 回退
-- 目标数据库：PostgreSQL 15/17；只用于测试库验证和未写入数据窗口的人工应急回退。
-- 删表会丢数据：生产环境不执行本脚本，靠升级前备份恢复。

DROP TABLE IF EXISTS {{TABLE}};

SQL,
            'migrations/mysql/0001_create_{{RESOURCE}}.sql' => <<<'SQL'
-- sandadmin 1.x 插件 {{APP}} · 迁移 0001
-- 迁移版本（release_version）：0.1.0；兼容标记：compatible
-- 目标数据库：MySQL 8.4+；来源结构：PostgreSQL 15+ 同名迁移。
-- 结构变更：新建 {{TABLE}}；雪花 bigint 主键由应用层发号，接口输出字符串。

CREATE TABLE IF NOT EXISTS {{TABLE}} (
    id          bigint       NOT NULL,
    org_id      bigint       NOT NULL,
    title       varchar(200) NOT NULL,
    state       varchar(32)  NOT NULL DEFAULT 'draft',
    created_by  bigint       NULL,
    updated_by  bigint       NULL,
    create_time datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    update_time datetime     NULL,
    delete_time datetime     NULL,
    CONSTRAINT pk_{{TABLE}} PRIMARY KEY (id),
    CONSTRAINT ck_{{TABLE}}_state CHECK (state IN ('draft', 'submitted', 'approved', 'rejected', 'cancelled'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin COMMENT='{{TITLE}}记录';

SET @sand_index_exists := (
    SELECT COUNT(1)
    FROM information_schema.statistics
    WHERE table_schema = DATABASE()
      AND table_name = '{{TABLE}}'
      AND index_name = 'ix_{{TABLE}}_org_id'
);
SET @sand_create_index_sql := IF(
    @sand_index_exists = 0,
    'CREATE INDEX ix_{{TABLE}}_org_id ON {{TABLE}} (org_id, id)',
    'DO 0'
);
PREPARE sand_create_index_stmt FROM @sand_create_index_sql;
EXECUTE sand_create_index_stmt;
DEALLOCATE PREPARE sand_create_index_stmt;

SQL,
            'migrations/mysql/0001_create_{{RESOURCE}}.down.sql' => <<<'SQL'
-- sandadmin 1.x 插件 {{APP}} · 迁移 0001 回退
-- 目标数据库：MySQL 8.4+；只用于测试库验证和未写入数据窗口的人工应急回退。
-- 删表会丢数据：生产环境不执行本脚本，靠升级前备份恢复。

DROP TABLE IF EXISTS {{TABLE}};

SQL,
            'server/src/Controller/{{RESOURCE_CLASS}}Controller.php' => <<<'PHP'
<?php

declare(strict_types=1);

namespace {{NAMESPACE}}\Controller;

use {{NAMESPACE}}\Service\{{RESOURCE_CLASS}}Service;

final class {{RESOURCE_CLASS}}Controller
{
    public function __construct(
        private readonly {{RESOURCE_CLASS}}Service $service,
    ) {
    }

    /** @return array{items: list<array<string, mixed>>, next_cursor: ?string} */
    public function list{{RESOURCE_CLASS}}(string $orgId, ?string $cursor, int $limit): array
    {
        return $this->service->list{{RESOURCE_CLASS}}($orgId, $cursor, $limit);
    }

    /** @return array<string, mixed> */
    public function create{{RESOURCE_CLASS}}(string $orgId, string $title, ?string $actorId): array
    {
        return $this->service->create{{RESOURCE_CLASS}}($orgId, $title, $actorId);
    }
}

PHP,
            'server/src/Service/SnowflakeGenerator.php' => <<<'PHP'
<?php

declare(strict_types=1);

namespace {{NAMESPACE}}\Service;

interface SnowflakeGenerator
{
    /** 返回 64 位雪花号；接口层必须再按字符串输出。 */
    public function next(): string;
}

PHP,
            'server/src/Service/{{RESOURCE_CLASS}}Service.php' => <<<'PHP'
<?php

declare(strict_types=1);

namespace {{NAMESPACE}}\Service;

use InvalidArgumentException;
use {{NAMESPACE}}\Repository\{{RESOURCE_CLASS}}Repository;

final class {{RESOURCE_CLASS}}Service
{
    public function __construct(
        private readonly {{RESOURCE_CLASS}}Repository $repository,
        private readonly SnowflakeGenerator $ids,
    ) {
    }

    /** @return array{items: list<array<string, mixed>>, next_cursor: ?string} */
    public function list{{RESOURCE_CLASS}}(string $orgId, ?string $cursor, int $limit): array
    {
        $this->assertOrg($orgId);
        $safeLimit = max(1, min(100, $limit));
        $items = $this->repository->listByOrg($orgId, $cursor, $safeLimit + 1);
        $hasMore = count($items) > $safeLimit;
        $items = array_slice($items, 0, $safeLimit);
        $last = $items === [] ? null : $items[count($items) - 1];
        $nextCursor = null;
        if ($hasMore && $last !== null) {
            $lastId = $last['id'] ?? null;
            if (is_string($lastId) || is_int($lastId)) {
                $nextCursor = (string) $lastId;
            }
        }

        return [
            'items' => $items,
            'next_cursor' => $nextCursor,
        ];
    }

    /** @return array<string, mixed> */
    public function create{{RESOURCE_CLASS}}(string $orgId, string $title, ?string $actorId): array
    {
        $this->assertOrg($orgId);
        $title = trim($title);
        $titleLength = preg_match_all('/./us', $title);
        if ($title === '' || $titleLength === false || $titleLength > 200) {
            throw new InvalidArgumentException('标题必填、必须是合法 UTF-8 且不能超过 200 字');
        }

        return $this->repository->insert([
            'id' => $this->ids->next(),
            'org_id' => $orgId,
            'title' => $title,
            'state' => 'draft',
            'created_by' => $actorId,
            'updated_by' => $actorId,
        ]);
    }

    private function assertOrg(string $orgId): void
    {
        if (preg_match('/^[1-9][0-9]{0,18}$/', $orgId) !== 1) {
            throw new InvalidArgumentException('组织号非法');
        }
    }
}

PHP,
            'server/src/Repository/{{RESOURCE_CLASS}}Repository.php' => <<<'PHP'
<?php

declare(strict_types=1);

namespace {{NAMESPACE}}\Repository;

interface {{RESOURCE_CLASS}}Repository
{
    /** @return list<array<string, mixed>> */
    public function listByOrg(string $orgId, ?string $cursor, int $limit): array;

    /**
     * @param array<string, mixed> $values
     * @return array<string, mixed>
     */
    public function insert(array $values): array;

    /** @return ?array<string, mixed> */
    public function findInOrg(string $orgId, string $id): ?array;
}

PHP,
            'server/src/Repository/Dbal{{RESOURCE_CLASS}}Repository.php' => <<<'PHP'
<?php

declare(strict_types=1);

namespace {{NAMESPACE}}\Repository;

use Doctrine\DBAL\Connection;
use RuntimeException;

final class Dbal{{RESOURCE_CLASS}}Repository implements {{RESOURCE_CLASS}}Repository
{
    public function __construct(
        private readonly Connection $connection,
        private readonly string $table = '{{TABLE}}',
    ) {
    }

    /** @return list<array<string, mixed>> */
    public function listByOrg(string $orgId, ?string $cursor, int $limit): array
    {
        $query = $this->connection->createQueryBuilder()
            ->select('id', 'org_id', 'title', 'state', 'created_by', 'updated_by', 'create_time', 'update_time', 'delete_time')
            ->from($this->table)
            ->where('org_id = :org_id')
            ->andWhere('delete_time IS NULL')
            ->orderBy('id', 'DESC')
            ->setMaxResults($limit)
            ->setParameter('org_id', $orgId);
        if ($cursor !== null && $cursor !== '') {
            $query->andWhere('id < :cursor')->setParameter('cursor', $cursor);
        }

        $rows = $query->executeQuery()->fetchAllAssociative();

        return array_map(fn (array $row): array => $this->stringifyRow($row), $rows);
    }

    /**
     * @param array<string, mixed> $values
     * @return array<string, mixed>
     */
    public function insert(array $values): array
    {
        $allowed = ['id', 'org_id', 'title', 'state', 'created_by', 'updated_by'];
        $insert = [];
        foreach ($allowed as $field) {
            if (array_key_exists($field, $values)) {
                $insert[$field] = $values[$field];
            }
        }
        foreach (['id', 'org_id', 'title', 'state'] as $field) {
            if (!array_key_exists($field, $insert)) {
                throw new RuntimeException('缺少必填字段：' . $field);
            }
        }
        $this->connection->insert($this->table, $insert);
        $id = self::readId($insert['id'] ?? null, 'id');
        $orgId = self::readId($insert['org_id'] ?? null, 'org_id');
        $saved = $this->findInOrg($orgId, $id);
        if ($saved === null) {
            throw new RuntimeException('写入后未能回读记录');
        }

        return $saved;
    }

    /** @return ?array<string, mixed> */
    public function findInOrg(string $orgId, string $id): ?array
    {
        $row = $this->connection->createQueryBuilder()
            ->select('id', 'org_id', 'title', 'state', 'created_by', 'updated_by', 'create_time', 'update_time', 'delete_time')
            ->from($this->table)
            ->where('org_id = :org_id')
            ->andWhere('id = :id')
            ->andWhere('delete_time IS NULL')
            ->setParameter('org_id', $orgId)
            ->setParameter('id', $id)
            ->executeQuery()
            ->fetchAssociative();

        return is_array($row) ? $this->stringifyRow($row) : null;
    }

    /**
     * 数据库驱动可能把 bigint 返回成 int；仓储出口统一转成接口安全字符串。
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function stringifyRow(array $row): array
    {
        foreach (['id', 'org_id', 'created_by', 'updated_by'] as $field) {
            if (array_key_exists($field, $row) && $row[$field] !== null) {
                $row[$field] = self::readId($row[$field], $field);
            }
        }

        return $row;
    }

    private static function readId(mixed $value, string $field): string
    {
        if (!is_string($value) && !is_int($value)) {
            throw new RuntimeException('字段必须是字符串或整数：' . $field);
        }

        return (string) $value;
    }
}

PHP,
            'server/src/PluginLifecycle.php' => <<<'PHP'
<?php

declare(strict_types=1);

namespace {{NAMESPACE}};

final class PluginLifecycle
{
    /** @return array{can_disable: bool, reasons: list<string>} */
    public function beforeDisable(string $operator): array
    {
        return ['can_disable' => true, 'reasons' => []];
    }

    public function afterEnable(string $operator): void
    {
    }

    public function afterDisable(string $operator): void
    {
    }

    /** @return array{objects: list<string>, results: list<string>} */
    public function transferUser(string $operator, string $fromUser, string $toUser): array
    {
        return ['objects' => [], 'results' => []];
    }
}

PHP,
            'server/tests/bootstrap.php' => <<<'PHP'
<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/vendor/autoload.php';

PHP,
            'server/tests/Integration/{{RESOURCE_CLASS}}RepositoryTest.php' => <<<'PHP'
<?php

declare(strict_types=1);

namespace {{NAMESPACE}}\Tests\Integration;

use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use {{NAMESPACE}}\Repository\Dbal{{RESOURCE_CLASS}}Repository;

final class {{RESOURCE_CLASS}}RepositoryTest extends TestCase
{
    public function testStores{{RESOURCE_CLASS}}WithinOrg(): void
    {
        $url = getenv('SAND_PLUGIN_TEST_DB_URL');
        if (!is_string($url) || $url === '') {
            $this->fail('先配置 SAND_PLUGIN_TEST_DB_URL 指向已执行插件迁移的测试库');
        }
        $connection = DriverManager::getConnection(['url' => $url]);
        $repository = new Dbal{{RESOURCE_CLASS}}Repository($connection);
        $id = (string) random_int(100000000000000000, PHP_INT_MAX - 1000);
        $saved = $repository->insert([
            'id' => $id,
            'org_id' => '1001',
            'title' => '真库测试',
            'state' => 'draft',
            'created_by' => '1',
            'updated_by' => '1',
        ]);

        try {
            self::assertSame($id, $saved['id']);
            self::assertSame('1001', $saved['org_id']);
            self::assertNull($repository->findInOrg('1002', $id));
        } finally {
            $connection->delete('{{TABLE}}', ['id' => $id]);
            $connection->close();
        }
    }
}

PHP,
            'test-support/host/lib/adminClient.ts' => <<<'TS'
export interface AdminRequestOptions {
  query?: Record<string, unknown>;
  idempotencyKey?: string;
}

export function adminGet<T>(path: string, options?: AdminRequestOptions): Promise<T> {
  return Promise.reject(new Error('本地占位：请在宿主内运行真实请求'));
}

export function adminPost<T>(path: string, body?: unknown, options?: AdminRequestOptions): Promise<T> {
  return Promise.reject(new Error('本地占位：请在宿主内运行真实请求'));
}

TS,
            'test-support/host/hooks/useCan.ts' => <<<'TS'
export function useCan(permission: string | string[]): boolean {
  return false;
}

TS,
            'web/types.ts' => <<<'TS'
import type { RouteObject } from 'react-router';

export interface PluginModule {
  code: string;
  routes: RouteObject[];
  permission?: string | string[];
  locales?: Record<string, Record<string, unknown>>;
}

TS,
            'web/index.tsx' => <<<'TSX'
import { createElement, lazy } from 'react';
import type { RouteObject } from 'react-router';

import zhCN from './locales/zh-CN';
import type { PluginModule } from './types';

const routes: RouteObject[] = [
  { index: true, element: createElement(lazy(() => import('./pages/{{RESOURCE_CLASS}}Page'))) },
];

const pluginModule: PluginModule = {
  code: '{{APP}}',
  permission: '{{PERMISSION_DOMAIN}}:{{RESOURCE}}:read',
  routes,
  locales: { 'zh-CN': zhCN },
};

export default pluginModule;

TSX,
            'web/locales/zh-CN.ts' => <<<'TS'
export default {
  menu: {
    home: '{{TITLE}}',
  },
  page: {
    title: '{{TITLE}}',
    empty: '暂无记录',
    create: '新建记录',
    forbidden: '没有查看权限',
  },
} as const;

TS,
            'web/api/{{RESOURCE}}Api.ts' => <<<'TS'
import { adminGet, adminPost } from '@/lib/adminClient';

export interface {{RESOURCE_CLASS}}Item {
  id: string;
  org_id: string;
  title: string;
  state: 'draft' | 'submitted' | 'approved' | 'rejected' | 'cancelled';
  create_time: string;
  update_time: string | null;
}

export interface {{RESOURCE_CLASS}}List {
  items: {{RESOURCE_CLASS}}Item[];
  next_cursor: string | null;
}

export function list{{RESOURCE_CLASS}}(cursor?: string): Promise<{{RESOURCE_CLASS}}List> {
  return adminGet<{{RESOURCE_CLASS}}List>('/plugin/{{APP}}/{{RESOURCE_PLURAL}}', {
    query: { cursor },
  });
}

export function create{{RESOURCE_CLASS}}(title: string, idempotencyKey?: string): Promise<{{RESOURCE_CLASS}}Item> {
  return adminPost<{{RESOURCE_CLASS}}Item>('/plugin/{{APP}}/{{RESOURCE_PLURAL}}', { title }, { idempotencyKey });
}

TS,
            'web/components/PermissionGuard.tsx' => <<<'TSX'
import type { ReactNode } from 'react';

import { useCan } from '@/hooks/useCan';

interface PermissionGuardProps {
  permission: string | string[];
  fallback?: ReactNode;
  children: ReactNode;
}

export function PermissionGuard({ permission, fallback = null, children }: PermissionGuardProps) {
  const allowed = useCan(permission);
  if (!allowed) {
    return <>{fallback}</>;
  }

  return <>{children}</>;
}

TSX,
            'web/pages/{{RESOURCE_CLASS}}Page.tsx' => <<<'TSX'
import { useEffect, useState } from 'react';

import { Button, Card, Space, Table, Typography } from '@douyinfe/semi-ui';
import { useTranslation } from 'react-i18next';

import { list{{RESOURCE_CLASS}}, type {{RESOURCE_CLASS}}Item } from '../api/{{RESOURCE}}Api';
import { PermissionGuard } from '../components/PermissionGuard';

export default function {{RESOURCE_CLASS}}Page() {
  const { t } = useTranslation('plugin-{{APP}}');
  const [items, setItems] = useState<{{RESOURCE_CLASS}}Item[]>([]);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);

  useEffect(() => {
    let active = true;
    list{{RESOURCE_CLASS}}()
      .then((result) => {
        if (active) {
          setItems(result.items);
          setError(null);
        }
      })
      .catch((cause: unknown) => {
        if (active) {
          setError(cause instanceof Error ? cause.message : '加载失败');
        }
      })
      .finally(() => {
        if (active) {
          setLoading(false);
        }
      });
    return () => {
      active = false;
    };
  }, []);

  const columns = [
    { title: 'ID', dataIndex: 'id' },
    { title: '标题', dataIndex: 'title' },
    { title: '状态', dataIndex: 'state' },
    { title: '创建时间', dataIndex: 'create_time' },
  ];

  return (
    <PermissionGuard permission="{{PERMISSION_DOMAIN}}:{{RESOURCE}}:read" fallback={<Typography.Text>{t('page.forbidden')}</Typography.Text>}>
      <Card
        title={t('page.title')}
        headerExtraContent={(
          <PermissionGuard permission="{{PERMISSION_DOMAIN}}:{{RESOURCE}}:create">
            <Button theme="solid" type="primary">{t('page.create')}</Button>
          </PermissionGuard>
        )}
      >
        <Space vertical align="start" spacing="medium" style={{ width: '100%' }}>
          {error ? <Typography.Text type="danger">{error}</Typography.Text> : null}
          <Table rowKey="id" columns={columns} dataSource={items} loading={loading} pagination={false} empty={t('page.empty')} />
        </Space>
      </Card>
    </PermissionGuard>
  );
}

TSX,
            'web/pages/{{RESOURCE_CLASS}}Page.test.tsx' => <<<'TSX'
import { render, screen } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';

import {{RESOURCE_CLASS}}Page from './{{RESOURCE_CLASS}}Page';

vi.mock('../api/{{RESOURCE}}Api', () => ({
  list{{RESOURCE_CLASS}}: vi.fn(async () => ({
    items: [
      {
        id: '1',
        org_id: '1001',
        title: '示例记录',
        state: 'draft',
        create_time: '2026-01-01 00:00:00',
        update_time: null,
      },
    ],
    next_cursor: null,
  })),
}));

vi.mock('@/hooks/useCan', () => ({
  useCan: () => true,
}));

describe('{{RESOURCE_CLASS}}Page', () => {
  it('renders list rows', async () => {
    render(<{{RESOURCE_CLASS}}Page />);
    expect(await screen.findByText('示例记录')).toBeTruthy();
  });
});

TSX,
            'vitest.config.ts' => <<<'TS'
import { fileURLToPath } from 'node:url';

import { defineConfig } from 'vitest/config';

export default defineConfig({
  resolve: {
    alias: {
      '@': fileURLToPath(new URL('./test-support/host', import.meta.url)),
      '@douyinfe/semi-icons': fileURLToPath(new URL('./node_modules/@douyinfe/semi-icons/lib/es/index.js', import.meta.url)),
      '@douyinfe/semi-ui': fileURLToPath(new URL('./node_modules/@douyinfe/semi-ui/lib/es/index.js', import.meta.url)),
    },
  },
  test: {
    environment: 'jsdom',
    setupFiles: ['./test-support/setup.ts'],
    css: false,
    server: {
      deps: {
        inline: [/@douyinfe/, /lottie-web/],
      },
    },
  },
});

TS,
            'test-support/setup.ts' => <<<'TS'
import '@testing-library/jest-dom/vitest';

if (typeof HTMLCanvasElement !== 'undefined') {
  const makeContextStub = (): object => {
    const target: Record<string | symbol, unknown> = {};
    return new Proxy(target, {
      get(current, property) {
        if (!(property in current)) {
          current[property] = () => makeContextStub();
        }
        return current[property];
      },
      set(current, property, value) {
        current[property] = value;
        return true;
      },
    });
  };
  (HTMLCanvasElement.prototype as { getContext: unknown }).getContext = () => makeContextStub();
}

const zeroRect = {
  x: 0,
  y: 0,
  top: 0,
  right: 0,
  bottom: 0,
  left: 0,
  width: 0,
  height: 0,
  toJSON: () => ({}),
} as DOMRect;

const emptyRects = {
  length: 0,
  item: () => null,
  [Symbol.iterator]: function* () {},
} as unknown as DOMRectList;

if (typeof Range !== 'undefined') {
  if (typeof Range.prototype.getBoundingClientRect !== 'function') {
    Range.prototype.getBoundingClientRect = () => zeroRect;
  }
  if (typeof Range.prototype.getClientRects !== 'function') {
    Range.prototype.getClientRects = () => emptyRects;
  }
}

if (typeof window !== 'undefined' && typeof window.matchMedia !== 'function') {
  Object.defineProperty(window, 'matchMedia', {
    configurable: true,
    writable: true,
    value: (query: string): MediaQueryList => ({
      matches: false,
      media: query,
      onchange: null,
      addListener: () => {},
      removeListener: () => {},
      addEventListener: () => {},
      removeEventListener: () => {},
      dispatchEvent: () => false,
    }) as MediaQueryList,
  });
}

if (typeof globalThis.ResizeObserver !== 'function') {
  class ResizeObserverStub implements ResizeObserver {
    observe(): void {}
    unobserve(): void {}
    disconnect(): void {}
  }
  Object.defineProperty(globalThis, 'ResizeObserver', {
    value: ResizeObserverStub,
    configurable: true,
    writable: true,
  });
}

TS,
        ];
    }
}
