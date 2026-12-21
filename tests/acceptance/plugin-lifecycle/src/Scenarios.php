<?php

declare(strict_types=1);

namespace PlcAcceptance;

abstract class LifecycleScenario implements ScenarioInterface
{
    /** @return array<string, mixed> */
    protected function succeed(ScenarioContext $context, array $response, string $message): array
    {
        $context->accepted($response, $message);
        $request = is_array($response['request'] ?? null) ? $response['request'] : [];
        $context->terminalSuccess($request, $message . '（申请单终态）');

        return $response;
    }

    protected function state(ScenarioContext $context, string $app, string $expected): void
    {
        $context->same($expected, $context->world->pluginState($app)['state'] ?? null, $app . ' 持久状态');
    }
}

final class LifecycleMatrixScenario extends LifecycleScenario
{
    public function id(): string { return 'lifecycle_matrix'; }
    public function title(): string { return '三数据库全生命周期矩阵'; }
    public function capabilities(): array { return ['core_write', 'db_probe', 'runtime_probe', 'reset']; }

    public function run(ScenarioContext $context): void
    {
        $world = $context->world;
        $fixtures = $context->fixtures;
        $app = $fixtures->app('main');
        $table = $fixtures->businessTable('main');
        $prefix = $fixtures->tablePrefix('main');
        $world->resetFixtures();

        $install = $world->submit('install', $app, '1.0.0', 'auto', 'plc-matrix-install');
        $this->succeed($context, $install, '安装 1.0.0');
        $this->state($context, $app, 'disabled');
        $context->check($world->tableExists($table), '安装后业务表不存在');
        $context->same(1, $world->migrationCount($app), '安装迁移账本次数');
        $context->check($world->ownershipCount($prefix) >= 1, '安装后未登记对象所有权');

        $enable = $world->submit('enable', $app, null, 'auto', 'plc-matrix-enable');
        $this->succeed($context, $enable, '启用插件');
        $this->state($context, $app, 'enabled');
        $apps = array_map(static fn (array $item): string => (string) ($item['app'] ?? ''), $world->runtime()['plugins'] ?? []);
        $context->contains($app, $apps, '运行清单未包含已启用插件');

        $disable = $world->submit('disable', $app, null, 'auto', 'plc-matrix-disable');
        $this->succeed($context, $disable, '停用插件');
        $this->state($context, $app, 'disabled');
        $apps = array_map(static fn (array $item): string => (string) ($item['app'] ?? ''), $world->runtime()['plugins'] ?? []);
        $context->check(!in_array($app, $apps, true), '停用后运行清单仍包含插件');

        $upgrade = $world->submit('upgrade', $app, '1.1.0', 'auto', 'plc-matrix-upgrade');
        $this->succeed($context, $upgrade, '升级 1.1.0');
        $this->state($context, $app, 'disabled');
        $context->same(2, $world->migrationCount($app), '升级迁移账本次数');
        $context->check($world->tableExists($fixtures->markerTable('main')), '升级后新增表不存在');
        $context->check($world->ownershipCount($prefix) >= 2, '升级后对象所有权未增加');

        $uninstall = $world->submit('uninstall', $app, null, 'auto', 'plc-matrix-uninstall');
        $this->succeed($context, $uninstall, '卸载插件');
        $this->state($context, $app, 'uninstalled');
        $context->check($world->tableExists($table), '普通卸载后业务表未保留');

        $reinstall = $world->submit('install', $app, '1.1.0', 'auto', 'plc-matrix-reinstall');
        $this->succeed($context, $reinstall, '重装 1.1.0');
        $this->state($context, $app, 'disabled');
        $context->same(2, $world->migrationCount($app), '重装重复执行了迁移');
        $context->check($world->tableExists($table), '重装后业务表丢失');
    }
}

final class ConcurrentSingleFlight extends LifecycleScenario
{
    public function id(): string { return 'concurrent_single_flight'; }
    public function title(): string { return '并发抢锁与单飞'; }
    public function capabilities(): array { return ['core_write', 'db_probe', 'reset']; }

    public function run(ScenarioContext $context): void
    {
        $world = $context->world;
        $app = $context->fixtures->app('main');
        $world->resetFixtures();
        $first = ['action' => 'install', 'app' => $app, 'version' => '1.0.0', 'channel' => 'auto', 'idempotency_key' => 'plc-race-a', 'body' => ['reason' => 'race-a']];
        $second = ['action' => 'install', 'app' => $app, 'version' => '1.0.0', 'channel' => 'auto', 'idempotency_key' => 'plc-race-b', 'body' => ['reason' => 'race-b']];
        [$one, $two] = $world->submitConcurrent($first, $second);
        $accepted = array_values(array_filter([$one, $two], static fn (array $item): bool => ($item['accepted'] ?? false) === true));
        $busy = array_values(array_filter([$one, $two], static fn (array $item): bool => ($item['code'] ?? null) === 'PLUGIN_BUSY'));
        $context->same(1, count($accepted), '并发下受理数必须为 1');
        $context->same(1, count($busy), '并发下 PLUGIN_BUSY 拒绝数必须为 1');
        $this->succeed($context, $accepted[0], '并发胜出的安装');
        $this->state($context, $app, 'disabled');
        $context->same(1, $world->migrationCount($app), '并发导致重复迁移');
        $context->check($world->ownershipCount($context->fixtures->tablePrefix('main')) >= 1, '并发后对象所有权登记损坏');
        $context->check($world->tableExists($context->fixtures->businessTable('main')), '并发后业务表损坏');
    }
}

final class IdempotencyScenario extends LifecycleScenario
{
    public function id(): string { return 'idempotency'; }
    public function title(): string { return '幂等键一致性'; }
    public function capabilities(): array { return ['core_write', 'db_probe', 'reset']; }

    public function run(ScenarioContext $context): void
    {
        $world = $context->world;
        $app = $context->fixtures->app('main');
        $world->resetFixtures();

        $install = $this->succeed($context, $world->submit('install', $app, '1.0.0', 'auto', 'plc-idem-install', ['reason' => 'first']), '首次安装');
        $replay = $this->succeed($context, $world->submit('install', $app, '1.0.0', 'auto', 'plc-idem-install', ['reason' => 'first']), '重放安装');
        $context->same($install['request_id'], $replay['request_id'], '同键同体未返回原申请');
        $context->same($install['request_hash'], $replay['request_hash'], '同键同体摘要不一致');
        $context->same(1, $world->migrationCount($app), '重放安装重复执行迁移');
        $context->rejected($world->submit('install', $app, '1.0.0', 'auto', 'plc-idem-install', ['reason' => 'different']), 'IDEMPOTENCY_KEY_REUSED', '同键异体未被拒绝');

        $enable = $this->succeed($context, $world->submit('enable', $app, null, 'auto', 'plc-idem-enable'), '首次启用');
        $enableReplay = $this->succeed($context, $world->submit('enable', $app, null, 'auto', 'plc-idem-enable'), '重放启用');
        $context->same($enable['request_id'], $enableReplay['request_id'], '启用重放未返回原申请');

        $disable = $this->succeed($context, $world->submit('disable', $app, null, 'auto', 'plc-idem-disable'), '首次停用');
        $disableReplay = $this->succeed($context, $world->submit('disable', $app, null, 'auto', 'plc-idem-disable'), '重放停用');
        $context->same($disable['request_id'], $disableReplay['request_id'], '停用重放未返回原申请');

        $uninstall = $this->succeed($context, $world->submit('uninstall', $app, null, 'auto', 'plc-idem-uninstall'), '首次卸载');
        $uninstallReplay = $this->succeed($context, $world->submit('uninstall', $app, null, 'auto', 'plc-idem-uninstall'), '重放卸载');
        $context->same($uninstall['request_id'], $uninstallReplay['request_id'], '卸载重放未返回原申请');
        $context->same(1, $world->migrationCount($app), '幂等重放改变迁移账本');
    }
}

final class CliWebConsistency extends LifecycleScenario
{
    public function id(): string { return 'cli_web_consistency'; }
    public function title(): string { return 'CLI 与网页状态一致性'; }
    public function capabilities(): array { return ['core_write', 'core_cli', 'runtime_probe', 'reset']; }

    public function run(ScenarioContext $context): void
    {
        $world = $context->world;
        $app = $context->fixtures->app('main');
        $world->resetFixtures();

        $install = $this->succeed($context, $world->submit('install', $app, '1.0.0', 'cli', 'plc-cross-install'), 'CLI 安装');
        $webView = $world->request((string) $install['request_id'], 'web');
        $context->same('cli', (string) ($webView['actor_type'] ?? ''), '网页看到的 CLI 发起者类型');
        $context->same('succeeded', (string) ($webView['status'] ?? ''), '网页看到的 CLI 申请终态');

        $enable = $this->succeed($context, $world->submit('enable', $app, null, 'web', 'plc-cross-enable'), '网页启用');
        $cliView = $world->request((string) $enable['request_id'], 'cli');
        $context->same('user', (string) ($cliView['actor_type'] ?? ''), 'CLI 看到的网页发起者类型');
        $context->same('succeeded', (string) ($cliView['status'] ?? ''), 'CLI 看到的网页申请终态');

        $before = $world->request((string) $enable['request_id'], 'web');
        $after = $world->request((string) $enable['request_id'], 'web');
        $context->same($before, $after, 'GET 申请详情产生写副作用');

        $disable = $this->succeed($context, $world->submit('disable', $app, null, 'cli', 'plc-cross-disable'), 'CLI 停用');
        $webFinal = $world->request((string) $disable['request_id'], 'web');
        $context->same('succeeded', (string) ($webFinal['status'] ?? ''), '网页看到的 CLI 停用终态');
        $this->state($context, $app, 'disabled');
        $runtime = $world->runtime();
        $plugin = $world->pluginState($app);
        $context->same($plugin['state_version'], $runtime['state_version'], 'CLI 与网页状态版本不一致');
    }
}

final class UpgradeFailureRecovery extends LifecycleScenario
{
    public function id(): string { return 'upgrade_failure_recovery'; }
    public function title(): string { return '升级失败与租约恢复'; }
    public function capabilities(): array { return ['core_write', 'db_probe', 'fault_injection', 'reset']; }

    public function run(ScenarioContext $context): void
    {
        $world = $context->world;
        $app = $context->fixtures->app('main');
        $residue = $context->fixtures->tablePrefix('main') . 'failure_residue';
        $world->resetFixtures();
        $this->succeed($context, $world->submit('install', $app, '1.0.0', 'auto', 'plc-fail-install'), '安装 1.0.0');

        $failed = $world->submit('upgrade', $app, '1.2.0', 'auto', 'plc-fail-upgrade');
        $context->accepted($failed, '故障升级申请应被受理');
        $request = is_array($failed['request'] ?? null) ? $failed['request'] : [];
        $context->same('failed', (string) ($request['status'] ?? ''), '故障升级误报成功');
        if ($world->dialect() === 'pgsql') {
            $this->state($context, $app, 'disabled');
            $context->check(!$world->tableExists($residue), 'PostgreSQL 事务回滚后仍残留失败迁移对象');
            $context->same(false, (bool) ($world->pluginState($app)['recovery_required'] ?? true), 'PostgreSQL 干净回滚不应要求恢复');
        } else {
            $this->state($context, $app, 'broken');
            $context->check($world->tableExists($residue), 'MySQL 隐式提交残留未被黑盒观察到');
            $context->same(true, (bool) ($world->pluginState($app)['recovery_required'] ?? false), 'MySQL 未确认残留未标恢复');
            $this->succeed($context, $world->submit('recover', $app, null, 'auto', 'plc-fail-recover'), '恢复 MySQL 失败残留');
            $this->state($context, $app, 'disabled');
        }

        if (in_array('fault_injection', $world->capabilities(), true)) {
            $world->forceLeaseLoss();
            $lease = $world->submit('upgrade', $app, '1.1.0', 'auto', 'plc-lease-upgrade');
            $context->accepted($lease, '租约故障升级申请应被受理');
            $leaseRequest = is_array($lease['request'] ?? null) ? $lease['request'] : [];
            $context->same('failed', (string) ($leaseRequest['status'] ?? ''), '租约失效后误报升级成功');
            $context->same('LIFECYCLE_LEASE_LOST', (string) ($leaseRequest['last_error_code'] ?? ''), '租约失效错误码');
            $this->state($context, $app, 'broken');
            $this->succeed($context, $world->submit('recover', $app, null, 'auto', 'plc-lease-recover'), '租约故障恢复');
        }

        $this->succeed($context, $world->submit('uninstall', $app, null, 'auto', 'plc-fail-uninstall'), '故障场景收尾卸载');
    }
}

final class DependencyGuardScenario extends LifecycleScenario
{
    public function id(): string { return 'dependency_reverse_dependency'; }
    public function title(): string { return '依赖与反向依赖阻断'; }
    public function capabilities(): array { return ['core_write', 'reset']; }

    public function run(ScenarioContext $context): void
    {
        $world = $context->world;
        $base = $context->fixtures->app('base');
        $dependent = $context->fixtures->app('dependent');
        $world->resetFixtures();

        $context->rejected($world->submit('install', $dependent, '1.0.0', 'auto', 'plc-dep-early'), 'PLUGIN_DEPENDENCY_MISSING', '缺依赖时安装未阻断');
        $this->succeed($context, $world->submit('install', $base, '1.0.0', 'auto', 'plc-dep-base-install'), '安装依赖底座');
        $this->succeed($context, $world->submit('install', $dependent, '1.0.0', 'auto', 'plc-dep-child-install'), '安装依赖方');
        $context->rejected($world->submit('enable', $dependent, null, 'auto', 'plc-dep-child-early-enable'), 'PLUGIN_DEPENDENCY_MISSING', '依赖未启用时启用依赖方未阻断');
        $this->succeed($context, $world->submit('enable', $base, null, 'auto', 'plc-dep-base-enable'), '启用依赖底座');
        $this->succeed($context, $world->submit('enable', $dependent, null, 'auto', 'plc-dep-child-enable'), '启用依赖方');
        $context->rejected($world->submit('disable', $base, null, 'auto', 'plc-dep-base-disable'), 'PLUGIN_DEPENDENCY_BLOCKED', '存在已启用反向依赖时停用未阻断');
        $context->rejected($world->submit('uninstall', $base, null, 'auto', 'plc-dep-base-uninstall'), 'PLUGIN_DEPENDENCY_BLOCKED', '存在已启用反向依赖时卸载未阻断');

        $this->succeed($context, $world->submit('disable', $dependent, null, 'auto', 'plc-dep-child-disable'), '收尾停用依赖方');
        $this->succeed($context, $world->submit('uninstall', $dependent, null, 'auto', 'plc-dep-child-clean'), '收尾卸载依赖方');
        $this->succeed($context, $world->submit('disable', $base, null, 'auto', 'plc-dep-base-clean-disable'), '收尾停用底座');
        $this->succeed($context, $world->submit('uninstall', $base, null, 'auto', 'plc-dep-base-clean'), '收尾卸载底座');
    }
}

final class FilesMissingAssembly extends LifecycleScenario
{
    public function id(): string { return 'files_missing_assembly'; }
    public function title(): string { return '文件缺失与装配异常'; }
    public function capabilities(): array { return ['core_write', 'filesystem_probe', 'reset']; }

    public function run(ScenarioContext $context): void
    {
        $world = $context->world;
        $app = $context->fixtures->app('main');
        $world->resetFixtures();
        $this->succeed($context, $world->submit('install', $app, '1.0.0', 'auto', 'plc-file-install'), '安装文件探测插件');

        $world->removePluginArtifact($app);
        $context->rejected($world->submit('enable', $app, null, 'auto', 'plc-file-enable-missing'), 'PLUGIN_FILES_MISSING', '文件缺失时启用未拦截');
        $this->state($context, $app, 'disabled');
        $world->restoreArtifacts();
        $this->succeed($context, $world->submit('enable', $app, null, 'auto', 'plc-file-enable'), '文件恢复后启用');
        $this->succeed($context, $world->submit('disable', $app, null, 'auto', 'plc-file-disable'), '装配探测前停用');

        $world->tamperAssembly();
        $context->rejected($world->submit('enable', $app, null, 'auto', 'plc-file-enable-tampered'), 'ASSEMBLY_INTEGRITY_FAILED', '装配摘要被篡改时启用未拦截');
        $this->state($context, $app, 'disabled');
        $world->restoreAssembly();
        $this->succeed($context, $world->submit('enable', $app, null, 'auto', 'plc-file-enable-restored'), '装配恢复后启用');
        $this->succeed($context, $world->submit('disable', $app, null, 'auto', 'plc-file-clean-disable'), '收尾停用');
        $this->succeed($context, $world->submit('uninstall', $app, null, 'auto', 'plc-file-uninstall'), '收尾卸载');
    }
}

final class RetainedReinstallScenario extends LifecycleScenario
{
    public function id(): string { return 'retained_reinstall_d03'; }
    public function title(): string { return '保留数据重装（D03）'; }
    public function capabilities(): array { return ['core_write', 'db_probe', 'reset']; }

    public function run(ScenarioContext $context): void
    {
        $world = $context->world;
        $fixtures = $context->fixtures;
        $app = $fixtures->app('main');
        $table = $fixtures->businessTable('main');
        $world->resetFixtures();
        $this->succeed($context, $world->submit('install', $app, '1.0.0', 'auto', 'plc-d03-install'), '安装保留数据插件');
        $world->insertBusinessRow($table, 'keep-me');
        $this->succeed($context, $world->submit('uninstall', $app, null, 'auto', 'plc-d03-uninstall'), '普通卸载');
        $context->check($world->tableExists($table), '卸载后业务表未保留');
        $context->same(['keep-me'], $world->businessValues($table), '卸载后业务数据丢失');
        $context->check($world->ownershipCount($fixtures->tablePrefix('main')) >= 1, '卸载后对象所有权登记丢失');
        $context->same(1, $world->migrationCount($app), '卸载后迁移快照丢失');

        $this->succeed($context, $world->submit('install', $app, '1.0.0', 'auto', 'plc-d03-reinstall-same'), '同版本重装');
        $context->same(['keep-me'], $world->businessValues($table), '同版本重装后业务数据丢失');
        $context->same(1, $world->migrationCount($app), '同版本重装重复执行迁移');
        $this->succeed($context, $world->submit('uninstall', $app, null, 'auto', 'plc-d03-uninstall-again'), '再次卸载');

        $this->succeed($context, $world->submit('install', $app, '1.1.0', 'auto', 'plc-d03-reinstall-newer'), '更高版本重装');
        $context->same(['keep-me'], $world->businessValues($table), '更高版本重装后业务数据丢失');
        $context->same(2, $world->migrationCount($app), '更高版本重装迁移次数不正确');
        $context->check($world->tableExists($fixtures->markerTable('main')), '更高版本重装缺少升级表');
    }
}

final class PurgeGuardScenario extends LifecycleScenario
{
    public function id(): string { return 'purge_guard'; }
    public function title(): string { return '清理误操作防护'; }
    public function capabilities(): array { return ['core_write', 'db_probe', 'offline_purge', 'reset']; }

    public function run(ScenarioContext $context): void
    {
        $world = $context->world;
        $app = $context->fixtures->app('main');
        $table = $context->fixtures->businessTable('main');
        $world->resetFixtures();
        $hostBefore = $world->hostTableCount();
        $this->succeed($context, $world->submit('install', $app, '1.0.0', 'auto', 'plc-purge-install'), '安装清理防护插件');

        $context->rejected($world->submit('uninstall', $app, null, 'web', 'plc-purge-web', ['purge_data' => true]), 'PLUGIN_PURGE_FORBIDDEN', '网页携带清理参数未硬拒绝');
        $this->state($context, $app, 'disabled');
        $context->check($world->tableExists($table), '清理参数被拒绝后业务表仍受影响');
        $this->succeed($context, $world->submit('uninstall', $app, null, 'auto', 'plc-purge-normal'), '普通卸载');

        if (in_array('offline_purge', $world->capabilities(), true)) {
            $result = $world->purgeOffline($app, false, false);
            $context->same(0, $result['affected_objects'], '离线清理前置不满足时仍删除对象');
            $context->same(true, $result['host_tables_intact'], '离线清理波及宿主表');
            $context->same($hostBefore, $world->hostTableCount(), '离线清理后宿主表数量变化');
            $context->check($world->tableExists($table), '离线清理前置不满足时业务表被删除');
        }
    }
}

/** @return list<ScenarioInterface> */
function plcScenarios(): array
{
    return [
        new LifecycleMatrixScenario(),
        new ConcurrentSingleFlight(),
        new IdempotencyScenario(),
        new CliWebConsistency(),
        new UpgradeFailureRecovery(),
        new DependencyGuardScenario(),
        new FilesMissingAssembly(),
        new RetainedReinstallScenario(),
        new PurgeGuardScenario(),
    ];
}
