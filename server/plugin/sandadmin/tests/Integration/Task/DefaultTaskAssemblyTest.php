<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Integration\Task;

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Sandadmin\Application\Plugin\PluginAssemblyInitializer;
use Sandadmin\Application\Plugin\PluginStateWriter;
use Sandadmin\Task\TaskRun;
use Sandadmin\Task\TaskRuntime;
use Sandadmin\Tests\Integration\Support\PgTaskCase;
use Sandadmin\Tests\Support\DefaultAssembly;
use Sandadmin\Tests\Support\TaskRunFixture;

/**
 * 默认任务装配（不注入任何处理器）的归属认领回归；宿主工厂在进程内 memoize，故独立进程运行。
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class DefaultTaskAssemblyTest extends PgTaskCase
{
    private const PLUGIN = 'sand-default-task';

    public function testDefaultAssemblyClaimsOnlyOwnedAndEnabledTasks(): void
    {
        $configDir = sys_get_temp_dir() . '/sand-task-config-' . getmypid();
        mkdir($configDir);
        // webman 只装载带 app.php 的配置目录。
        file_put_contents($configDir . '/app.php', '<?php return [];');
        file_put_contents($configDir . '/task.php', "<?php return ['plugin_task_handlers' => ['sand_default.sync' => ["
            . "'plugin' => '" . self::PLUGIN . "', 'handler' => new \\Sandadmin\\Tests\\Support\\RecordingPluginTaskHandler()]]];");
        \Webman\Config::load(dirname(__DIR__, 3) . '/config', ['route', 'container'], 'plugin.sandadmin');
        \Webman\Config::load($configDir, [], 'plugin.sandadmin');
        unlink($configDir . '/task.php');
        unlink($configDir . '/app.php');
        rmdir($configDir);
        self::assertArrayHasKey(
            'sand_default.sync',
            \Sandadmin\Application\Plugin\PluginExecutionCatalog::resolveTaskHandlers((array) config('plugin.sandadmin.task')),
        );

        $registry = DefaultAssembly::registry((string) getenv('SAND_TEST_DB_URL'));
        $registry->freezeHostExecutionAssembly();
        $connection = $registry->host();
        $writer = new PluginStateWriter($connection);
        $previous = $writer->currentAssemblyRelease();
        $connection->executeStatement('DELETE FROM sand_system_plugin WHERE code = ?', [self::PLUGIN]);
        $connection->executeStatement(
            'INSERT INTO sand_system_plugin (code, name, version, host_constraint, manifest_sha256, state)'
            . " VALUES (?, 'default task', '1.0.0', '^1.0', ?, 'disabled')",
            [self::PLUGIN, str_repeat('a', 64)],
        );
        try {
            // 存量升级口径：指针回到迁移初值后由部署期首次发布补齐。
            $connection->executeStatement("UPDATE sand_system_plugin_runtime_state SET assembly_release_id = '' WHERE id = 1");
            self::assertTrue(PluginAssemblyInitializer::initialize($connection));
            self::assertFalse(PluginAssemblyInitializer::initialize($connection));
            self::assertSame(
                $registry->executionCatalog()?->releaseId(),
                $writer->currentAssemblyRelease(),
            );

            // 制品升级后旧代次不能继续占着活动指针：部署收尾必须切到当前制品代次。
            $connection->executeStatement(
                "UPDATE sand_system_plugin_runtime_state SET assembly_release_id = 'before-artifact-upgrade' WHERE id = 1",
            );
            self::assertTrue(PluginAssemblyInitializer::initialize($connection));
            self::assertSame(
                $registry->executionCatalog()?->releaseId(),
                $writer->currentAssemblyRelease(),
            );

            $runtime = TaskRuntime::fromRegistry($registry, [], 'default-assembly');
            self::store()->insert(TaskRunFixture::make(type: 'sand_orphan.sync', createdBy: self::$userId));
            self::store()->insert(TaskRunFixture::make(type: 'sand_default.sync', createdBy: self::$userId));
            self::assertNull($runtime->executor->tick(), '无归属与已停用插件的任务都不得认领');

            $connection->executeStatement("UPDATE sand_system_plugin SET state = 'enabled' WHERE code = ?", [self::PLUGIN]);
            $done = $runtime->executor->tick();
            self::assertInstanceOf(TaskRun::class, $done);
            self::assertSame('sand_default.sync', $done->type);
            self::assertSame(['plugin' => self::PLUGIN], $done->result, (string) $done->errorMessage);
            self::assertNull($runtime->executor->tick(), '缺归属绑定的任务类型永远不认领');
        } finally {
            $connection->executeStatement('DELETE FROM sand_system_task_run');
            $connection->executeStatement('DELETE FROM sand_system_plugin WHERE code = ?', [self::PLUGIN]);
            $connection->executeStatement(
                'UPDATE sand_system_plugin_runtime_state SET assembly_release_id = ? WHERE id = 1',
                [$previous],
            );
        }
    }
}
