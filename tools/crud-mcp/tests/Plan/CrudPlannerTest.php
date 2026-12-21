<?php

declare(strict_types=1);

namespace Sandadmin\CrudMcp\Tests\Plan;

use PHPUnit\Framework\TestCase;
use Sandadmin\CrudMcp\Contract\CrudMcpException;
use Sandadmin\CrudMcp\Plan\CrudPlanner;
use Sandadmin\CrudMcp\Plan\PlanPayload;

final class CrudPlannerTest extends TestCase
{
    protected function tearDown(): void
    {
        PlannerFixture::cleanup();
    }

    /**
     * @param array<string, mixed> $extra
     *
     * @return array<string, mixed>
     */
    private function spec(array $extra = []): array
    {
        return array_merge([
            'module' => 'system',
            'resource' => 'mcp_server',
            'title' => 'MCP 服务',
            'run_contract_build' => false,
            'fields' => [
                ['name' => 'name', 'type' => 'string', 'nullable' => false],
                ['name' => 'port', 'type' => 'integer', 'default' => 8791],
                ['name' => 'enabled', 'type' => 'boolean', 'default' => true],
                ['name' => 'config', 'type' => 'json', 'nullable' => true],
            ],
        ], $extra);
    }

    public function testCreatePlanIsDeterministicAndCarriesPayload(): void
    {
        $profile = PlannerFixture::profile();
        $planner = new CrudPlanner();
        $first = $planner->plan($profile, $this->spec());
        $second = $planner->plan($profile, $this->spec());

        self::assertSame($first->toArray(), $second->toArray());
        self::assertSame('system', $first->module);
        self::assertSame('mcp_server', $first->resource);
        self::assertFalse($first->runContractBuild);
        self::assertNotEmpty($first->writeSet);
        self::assertContains('contract/openapi.yaml', $first->writeSet);
        self::assertContains('server/plugin/sandadmin/database/id-strategy.json', $first->writeSet);
        self::assertContains('server/plugin/sandadmin/database/migrations/0001_create_mcp_server.sql', $first->writeSet);
        self::assertContains('server/plugin/sandadmin/database/migrations/mysql/0001_create_mcp_server.down.sql', $first->writeSet);

        $payload = null;
        foreach ($first->files as $file) {
            $payload ??= PlanPayload::decode($file->reason);
        }
        self::assertIsArray($payload);
        self::assertSame('create', $payload['mode'] ?? null);
        self::assertSame(1, $payload['sequence'] ?? null);
    }


    public function testUnrelatedGeneratedContractTestsAreReadOnlyBaselines(): void
    {
        $profile = PlannerFixture::profile();
        $dir = $profile->repoRoot . '/server/plugin/sandadmin/tests/Contract/Generated';
        if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) {
            self::fail('无法创建生成契约测试夹具目录');
        }
        file_put_contents($dir . '/AiContractTest.php', "<?php
// unrelated
");
        $plan = new CrudPlanner()->plan($profile, $this->spec(['run_contract_build' => true]));
        $path = 'server/plugin/sandadmin/tests/Contract/Generated/AiContractTest.php';

        self::assertArrayHasKey($path, $plan->readSet);
        self::assertNotContains($path, $plan->writeSet);
    }

    public function testNoopWhenTableAndApiAlreadyCoverFields(): void
    {
        $profile = PlannerFixture::profile(['server/plugin/sandadmin/database/migrations/0001_create_post.sql']);
        $plan = new CrudPlanner()->plan($profile, $this->spec([
            'resource' => 'post',
            'fields' => [['name' => 'name', 'type' => 'string']],
        ]));

        self::assertSame([], $plan->writeSet);
        self::assertSame([], $plan->files);
    }

    public function testExtendWhenTableMissesField(): void
    {
        $profile = PlannerFixture::profile(['server/plugin/sandadmin/database/migrations/0001_create_post.sql']);
        $plan = new CrudPlanner()->plan($profile, $this->spec([
            'resource' => 'post',
            'fields' => [
                ['name' => 'name', 'type' => 'string'],
                ['name' => 'sort', 'type' => 'integer', 'default' => 0],
            ],
        ]));

        self::assertNotEmpty($plan->writeSet);
        self::assertContains('server/plugin/sandadmin/database/migrations/0002_add_post_fields.sql', $plan->writeSet);
    }


    public function testExtendRequiredFieldWithoutDefaultIsHardBlocked(): void
    {
        $profile = PlannerFixture::profile(['server/plugin/sandadmin/database/migrations/0001_create_post.sql']);

        $this->expectException(CrudMcpException::class);
        $this->expectExceptionMessage('避免破坏已有数据行');
        new CrudPlanner()->plan($profile, $this->spec([
            'resource' => 'post',
            'fields' => [
                ['name' => 'name', 'type' => 'string'],
                ['name' => 'summary', 'type' => 'string'],
            ],
        ]));
    }

    public function testDuplicateCreateMigrationIsHardBlocked(): void
    {
        $profile = PlannerFixture::profile(['server/plugin/sandadmin/database/migrations/0001_create_mcp_server.sql']);

        $this->expectException(CrudMcpException::class);
        $this->expectExceptionMessage('重复创建');
        new CrudPlanner()->plan($profile, $this->spec());
    }


    public function testOverlappingMigrationNameDoesNotBlockChildResource(): void
    {
        $profile = PlannerFixture::profile(['server/plugin/sandadmin/database/migrations/0001_create_post.sql']);
        $plan = new CrudPlanner()->plan($profile, $this->spec([
            'resource' => 'post_category',
            'fields' => [['name' => 'name', 'type' => 'string']],
        ]));

        self::assertContains('server/plugin/sandadmin/database/migrations/0002_create_post_category.sql', $plan->writeSet);
    }

    public function testIdStrategyMismatchIsHardBlocked(): void
    {
        $profile = PlannerFixture::profile(['server/plugin/sandadmin/database/migrations/0001_create_post.sql']);
        $idPath = $profile->repoRoot . '/server/plugin/sandadmin/database/id-strategy.json';
        $decoded = json_decode((string) file_get_contents($idPath), true);
        self::assertIsArray($decoded);
        $tables = $decoded['tables'] ?? [];
        self::assertIsArray($tables);
        $tables['sand_system_post'] = [
            'physical_key' => 'snowflake_bigint',
            'write_strategy' => 'application_snowflake',
            'target_strategy' => 'application_snowflake',
            'writers' => [],
            'cutover_gate' => 'none',
        ];
        $decoded['tables'] = $tables;
        file_put_contents($idPath, json_encode($decoded, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");

        $this->expectException(CrudMcpException::class);
        $this->expectExceptionMessage('物理主键');
        new CrudPlanner()->plan($profile, $this->spec([
            'resource' => 'post',
            'fields' => [['name' => 'name', 'type' => 'string']],
        ]));
    }



    public function testMissingIdStrategyRowIsHardBlockedAsDrift(): void
    {
        $profile = PlannerFixture::profile(['server/plugin/sandadmin/database/migrations/0001_create_post.sql']);
        $idPath = $profile->repoRoot . '/server/plugin/sandadmin/database/id-strategy.json';
        $decoded = json_decode((string) file_get_contents($idPath), true);
        self::assertIsArray($decoded);
        $tables = $decoded['tables'] ?? [];
        self::assertIsArray($tables);
        unset($tables['sand_system_post']);
        $decoded['tables'] = $tables;
        file_put_contents($idPath, json_encode($decoded, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "
");

        $this->expectException(CrudMcpException::class);
        $this->expectExceptionMessage('编号登记只有一侧存在');
        new CrudPlanner()->plan($profile, $this->spec([
            'resource' => 'post',
            'fields' => [['name' => 'name', 'type' => 'string']],
        ]));
    }

    public function testOrphanIdStrategyRowIsHardBlockedAsDrift(): void
    {
        $profile = PlannerFixture::profile();
        $idPath = $profile->repoRoot . '/server/plugin/sandadmin/database/id-strategy.json';
        $decoded = json_decode((string) file_get_contents($idPath), true);
        self::assertIsArray($decoded);
        $tables = $decoded['tables'] ?? [];
        self::assertIsArray($tables);
        $tables['sand_system_mcp_server'] = [
            'physical_key' => 'int_auto_increment',
            'write_strategy' => 'database_auto_increment',
            'target_strategy' => 'database_auto_increment',
            'writers' => [],
            'cutover_gate' => 'none',
        ];
        $decoded['tables'] = $tables;
        file_put_contents($idPath, json_encode($decoded, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "
");

        $this->expectException(CrudMcpException::class);
        $this->expectExceptionMessage('编号登记只有一侧存在');
        new CrudPlanner()->plan($profile, $this->spec());
    }


    public function testPermissionHyphenColonCollisionIsHardBlocked(): void
    {
        $profile = PlannerFixture::profile();
        $path = $profile->repoRoot . '/contract/openapi.yaml';
        $source = (string) file_get_contents($path);
        $source = str_replace(
            '  - {key: system:post, title: 岗位管理, icon: post, path: /system/post}',
            '  - {key: system:post, title: 岗位管理, icon: post, path: /system/post}' . "
" . '  - {key: system:post:category, title: 旧分类, icon: post, path: /system/post-category}',
            $source,
        );
        file_put_contents($path, $source);

        $this->expectException(CrudMcpException::class);
        $this->expectExceptionMessage('权限资源段冒号/连字符归一');
        new CrudPlanner()->plan($profile, $this->spec([
            'resource' => 'post_category',
            'fields' => [['name' => 'name', 'type' => 'string']],
        ]));
    }

    public function testDependencyClosureAddsTransitiveServiceFilesToReadSet(): void
    {
        $profile = PlannerFixture::profile();
        $dir = $profile->repoRoot . '/server/plugin/sandadmin/src/Module/System';
        if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) {
            self::fail('无法创建依赖夹具目录');
        }
        file_put_contents($dir . '/ProviderService.php', "<?php
use Sandadmin\Module\System\CredentialService;
");
        file_put_contents($dir . '/CredentialService.php', "<?php
final class CredentialService {}
");

        $plan = new CrudPlanner()->plan($profile, $this->spec([
            'depends_on' => ['provider'],
        ]));

        self::assertArrayHasKey('server/plugin/sandadmin/src/Module/System/ProviderService.php', $plan->readSet);
        self::assertArrayHasKey('server/plugin/sandadmin/src/Module/System/CredentialService.php', $plan->readSet);
    }

    public function testForcedModeMismatchIsBlocked(): void
    {
        $profile = PlannerFixture::profile();

        $this->expectException(CrudMcpException::class);
        $this->expectExceptionMessage('指定模式');
        new CrudPlanner()->plan($profile, $this->spec(['mode' => 'noop']));
    }
}
