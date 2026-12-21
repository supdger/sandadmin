<?php

declare(strict_types=1);

namespace Sandadmin\CrudMcp\Tests\Emit;

use PHPUnit\Framework\TestCase;
use Sandadmin\CrudMcp\Emit\CandidateBuilder;
use Sandadmin\CrudMcp\Plan\CrudPlanner;
use Sandadmin\CrudMcp\Tests\Plan\PlannerFixture;

final class CandidateBuilderTest extends TestCase
{
    protected function tearDown(): void
    {
        PlannerFixture::cleanup();
    }

    /**
     * @return array<string, mixed>
     */
    private function spec(): array
    {
        return [
            'module' => 'system',
            'resource' => 'mcp_server',
            'title' => 'MCP 服务',
            'run_contract_build' => false,
            'fields' => [
                ['name' => 'name', 'type' => 'string'],
                ['name' => 'port', 'type' => 'integer', 'default' => 8791],
                ['name' => 'enabled', 'type' => 'boolean', 'default' => true],
                ['name' => 'config', 'type' => 'json', 'nullable' => true],
            ],
        ];
    }

    public function testCandidateTreeIsByteDeterministicAndNeverWritesFixtureFiles(): void
    {
        $profile = PlannerFixture::profile();
        $plan = new CrudPlanner()->plan($profile, $this->spec());
        $builder = new CandidateBuilder();
        $first = $builder->build($profile, $plan);
        $second = $builder->build($profile, $plan);

        self::assertSame($first->toArray(), $second->toArray());
        self::assertSame('', $first->rootDir);
        self::assertNotEmpty($first->files);
        self::assertFileDoesNotExist($profile->repoRoot . '/server/plugin/sandadmin/database/migrations/0001_create_mcp_server.sql');
        $summary = $first->contractReport['summary'] ?? [];
        self::assertIsArray($summary);
        self::assertSame(count($first->files), $summary['file_count'] ?? null);
    }

    public function testExactMigrationContractAndIdStrategyFragmentsArePresent(): void
    {
        $profile = PlannerFixture::profile();
        $plan = new CrudPlanner()->plan($profile, $this->spec());
        $tree = new CandidateBuilder()->build($profile, $plan);
        $byPath = [];
        foreach ($tree->files as $file) {
            $byPath[$file->path] = $file;
        }

        $pg = $byPath['server/plugin/sandadmin/database/migrations/0001_create_mcp_server.sql'] ?? null;
        $mysql = $byPath['server/plugin/sandadmin/database/migrations/mysql/0001_create_mcp_server.sql'] ?? null;
        $contract = $byPath['contract/openapi.yaml'] ?? null;
        $strategy = $byPath['server/plugin/sandadmin/database/id-strategy.json'] ?? null;
        self::assertNotNull($pg);
        self::assertNotNull($mysql);
        self::assertNotNull($contract);
        self::assertNotNull($strategy);
        self::assertSame(hash('sha256', (string) $pg->content), $pg->sha256);
        self::assertSame(strlen((string) $pg->content), $pg->bytes);
        self::assertStringContainsString('CREATE TABLE sand_system_mcp_server', (string) $pg->content);
        self::assertStringContainsString('timestamptz(0)', (string) $pg->content);
        self::assertStringContainsString('datetime(0)', (string) $mysql->content);
        self::assertStringContainsString('  /api/admin/v1/mcp-servers:', (string) $contract->content);
        self::assertStringContainsString('system:mcp-server:index', (string) $contract->content);
        self::assertStringContainsString('"sand_system_mcp_server"', (string) $strategy->content);
        self::assertStringContainsString('database_auto_increment', (string) $strategy->content);
        self::assertSame('create', $tree->contractReport['mode'] ?? null);
        $contractReport = $tree->contractReport['contract'] ?? [];
        self::assertIsArray($contractReport);
        self::assertSame('/api/admin/v1/mcp-servers', $contractReport['api_path'] ?? null);
    }


    public function testExistingRouteModuleUsesLexicalInsertionAndKeepsManualEntries(): void
    {
        $profile = PlannerFixture::profile();
        $routeDir = $profile->repoRoot . '/admin-web/src/routes/modules';
        if (!is_dir($routeDir) && !mkdir($routeDir, 0755, true) && !is_dir($routeDir)) {
            self::fail('无法创建路由夹具目录');
        }
        $manualRoute = <<<'TSX'
import type { RouteObject } from 'react-router';

import { PostsPage } from '@/pages/org/posts/PostsPage';

const method = 'POST';
const noticePath = '/data/notice';
const routes: RouteObject[] = [
  { path: '/system/post', element: <PostsPage />, handle: { title: '岗位管理', permission: 'system:post:index' } },
];

export default routes;
TSX;
        file_put_contents($routeDir . '/system.tsx', $manualRoute);
        $localeDir = $profile->repoRoot . '/admin-web/src/i18n/locales/zh-CN';
        if (!is_dir($localeDir) && !mkdir($localeDir, 0755, true) && !is_dir($localeDir)) {
            self::fail('无法创建语言夹具目录');
        }
        file_put_contents($localeDir . '/system.ts', "export default {
  posts: { title: '岗位管理' },
};
");

        $plan = new CrudPlanner()->plan($profile, $this->spec());
        $tree = new CandidateBuilder()->build($profile, $plan);
        $byPath = [];
        foreach ($tree->files as $file) {
            $byPath[$file->path] = $file->content;
        }
        $route = (string) ($byPath['admin-web/src/routes/modules/system.tsx'] ?? '');
        $locale = (string) ($byPath['admin-web/src/i18n/locales/zh-CN/system.ts'] ?? '');

        self::assertStringContainsString("path: '/system/post'", $route);
        self::assertStringContainsString("path: '/system/mcp-servers'", $route);
        self::assertStringContainsString("const method = 'POST';", $route);
        self::assertStringContainsString("const noticePath = '/data/notice';", $route);
        self::assertStringContainsString('mcpServers:', $locale);
        self::assertStringContainsString("posts: { title: '岗位管理' }", $locale);
    }

    public function testDraftTemplatesDoNotOverwriteExistingManualCode(): void
    {
        $profile = PlannerFixture::profile(['server/plugin/sandadmin/database/migrations/0001_create_post.sql']);
        $servicePath = $profile->repoRoot . '/server/plugin/sandadmin/src/Module/System';
        if (!is_dir($servicePath) && !mkdir($servicePath, 0755, true) && !is_dir($servicePath)) {
            self::fail('无法创建手工代码夹具目录');
        }
        $manual = "<?php\n// user_count 手工关联；HTTP POST 不允许误替换\n";
        file_put_contents($servicePath . '/PostService.php', $manual);
        $plan = new CrudPlanner()->plan($profile, [
            'module' => 'system',
            'resource' => 'post',
            'run_contract_build' => false,
            'fields' => [
                ['name' => 'name', 'type' => 'string'],
                ['name' => 'sort', 'type' => 'integer', 'default' => 0],
            ],
        ]);
        $tree = new CandidateBuilder()->build($profile, $plan);

        $seen = false;
        foreach ($tree->files as $file) {
            if (str_ends_with($file->path, 'PostService.php')) {
                $seen = true;
                self::assertSame($manual, $file->content);
            }
        }
        self::assertTrue($seen);
    }
}
