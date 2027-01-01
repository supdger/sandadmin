<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Package;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Sandadmin\Contract\Build\ContractBuild;
use Sandadmin\Infra\BuildKind;
use Sandadmin\Infra\File\SafeFs;

/**
 * 离线包安装/升级/卸载执行器（CLI 通道）。顺序：构建闸 → Ed25519 验签
 * → 检查 zip → 安装闸 → journal → 解包暂存 → 落位 → 契约预检 → 迁移执行 → 记账本 → 契约收集。
 * 验签在解包前，拒绝零副作用；失败回滚，进程中断由 journal 恢复。
 * 迁移一旦改过库就不再回退文件：保留新版与 journal，由 recover 前滚，结案前拒绝其他包操作。
 * signature_verified 真验签通过才为 true，未签名放行（仅未编译版 +
 * 显式 allowUnsigned）为 false。buildManifest 是构建清单路径，缺失或
 * 非 development 都按编译制品拒绝。
 *
 * @phpstan-import-type PendingMigration from PackageJournal
 * @phpstan-type MigrationState array{applied: list<string>, open: bool, target: string}
 */
final class PackageExecutor
{
    private const DATA_POLICIES = ['keep', 'export-delete', 'delete'];

    private readonly PackageTrustStore $trustStore;

    public function __construct(
        private readonly PluginRegistry $registry,
        private readonly string $repoRoot,
        private readonly string $pluginDir,
        private readonly string $workDir,
        private readonly ?PluginDatabaseFacts $databaseFacts,
        private readonly string $buildManifest,
        ?PackageTrustStore $trustStore = null,
        private readonly ?PluginMigrationExecutor $migrationExecutor = null,
    ) {
        $this->trustStore = $trustStore ?? PackageTrustStore::forRepo($repoRoot, $buildManifest);
    }

    /** 插件兼容性按账本实际连接的数据库判断；不是 PostgreSQL 或 MySQL 返回 null。 */
    public static function databaseDriver(Connection $connection): ?string
    {
        $platform = $connection->getDatabasePlatform();
        if ($platform instanceof AbstractMySQLPlatform) {
            return 'mysql';
        }

        return $platform instanceof PostgreSQLPlatform ? 'pgsql' : null;
    }

    /** @return array{result: string, app: ?string, version: ?string, stage: string, problems: list<string>, sha256_verified: bool, signature_verified: bool, data_removed: bool, error_code: ?string} */
    public function install(
        string $zipFile,
        ?string $sha256,
        ?string $signatureFile = null,
        bool $allowUnsigned = false,
    ): array {
        return $this->applyPackage($zipFile, $sha256, $signatureFile, $allowUnsigned, 'install');
    }

    /** @return array{result: string, app: ?string, version: ?string, stage: string, problems: list<string>, sha256_verified: bool, signature_verified: bool, data_removed: bool, error_code: ?string} */
    public function upgrade(
        string $zipFile,
        ?string $sha256,
        ?string $signatureFile = null,
        bool $allowUnsigned = false,
    ): array {
        return $this->applyPackage($zipFile, $sha256, $signatureFile, $allowUnsigned, 'upgrade');
    }

    /** @return array{result: string, app: ?string, version: ?string, stage: string, problems: list<string>, sha256_verified: bool, signature_verified: bool, data_removed: bool, error_code: ?string} */
    public function enable(string $app): array
    {
        if (preg_match('/^[a-z0-9]+(-[a-z0-9]+)*$/', $app) !== 1) {
            return $this->fail($app, null, 'gate', [PackageText::message('executor_enable_invalid_app')], false);
        }
        try {
            $lock = PackageLifecycleLock::acquire($this->workDir, $this->pluginDir);
        } catch (\Throwable $error) {
            return $this->fail($app, null, 'journal', [PackageText::message('cli_operation_interrupted', ['message' => $error->getMessage()])], false);
        }
        $version = null;
        $stage = 'gate';
        try {
            $blocked = $this->pendingBlock($app);
            if ($blocked !== null) {
                return $this->fail($app, null, $blocked['stage'], $blocked['stage'] === 'journal'
                    ? [PackageText::message('executor_enable_pending_journal')]
                    : $blocked['problems'], false);
            }
            $snapshot = $this->registry->snapshot($app);
            if ($snapshot === null || $snapshot->state === 'uninstalled') {
                return $this->fail($app, null, 'gate', [PackageText::message('executor_plugin_not_installed', ['app' => $app])], false);
            }
            $version = $snapshot->version;
            if (!in_array($snapshot->state, ['disabled', 'enabled', 'installed'], true)) {
                return $this->fail($app, $version, 'gate', [PackageText::message('executor_enable_state_invalid', ['app' => $app])], false);
            }
            if (!is_dir($this->pluginDir)) {
                return $this->fail($app, $version, 'gate', [PackageText::message('executor_enable_plugin_dir_missing', ['app' => $app])], false);
            }
            $manifestPath = SafeFs::open($this->pluginDir)->resolve($app . '/manifest.json');
            $raw = is_file($manifestPath) ? file_get_contents($manifestPath) : false;
            $parsed = is_string($raw) ? PluginPackageManifest::parse($raw) : null;
            $manifest = $parsed['manifest'] ?? null;
            if (!$manifest instanceof PluginPackageManifest
                || $manifest->app !== $app || $manifest->version !== $version
                || !hash_equals($snapshot->manifestSha256, hash('sha256', is_string($raw) ? $raw : ''))) {
                return $this->fail($app, $version, 'gate', [PackageText::message('executor_enable_manifest_mismatch', ['app' => $app])], false);
            }
            $problems = $this->gateProblems('enable', $manifest, $version, dirname($manifestPath));
            foreach ($manifest->requires as $dependency => $range) {
                if ($this->registry->enabledVersion($dependency) === null) {
                    $problems[] = PackageText::message('executor_enable_dependency_disabled', ['app' => $dependency]);
                }
            }
            if ($problems !== []) {
                return $this->fail($app, $version, 'gate', $problems, false);
            }
            $stage = 'collect';
            $report = ContractBuild::check($this->repoRoot, $this->pluginDir);
            if ($report['result'] !== 'ok') {
                return $this->fail($app, $version, 'collect', array_merge($report['problems'], $report['mismatches']), false);
            }
            $stage = 'enable';
            $this->registry->recordEnable($app, $snapshot->stateVersion);
            if ($this->registry->enabledVersion($app) !== $version) {
                return $this->fail($app, $version, 'enable', [PackageText::message('executor_enable_state_changed', ['app' => $app])], false);
            }

            return $this->report('ok', $app, $version, 'done', [], false, false, false);
        } catch (\Throwable $error) {
            return $this->fail($app, $version, $stage, [PackageText::message('executor_enable_failed', ['message' => $error->getMessage()])], false);
        } finally {
            $lock->release();
        }
    }

    /**
     * 动作前账本快照与 backup 路径先于 rename 写进 journal：契约收集通过并
     * 落盘 committed 之前，失败或进程中断一律回滚目录与动作前启停状态；
     * committed 之后只向前清备份，未结案一律报失败。
     * dataPolicy 只影响结果报告：删数据要连库，留给迁移执行器另行执行。
     *
     * @return array{result: string, app: ?string, version: ?string, stage: string, problems: list<string>, sha256_verified: bool, signature_verified: bool, data_removed: bool, error_code: ?string}
     */
    public function uninstall(string $app, string $dataPolicy = 'keep'): array
    {
        try {
            $lock = PackageLifecycleLock::acquire($this->workDir, $this->pluginDir);
        } catch (\Throwable $error) {
            return $this->fail($app, null, 'journal', [PackageText::message('cli_operation_interrupted', ['message' => $error->getMessage()])], false);
        }
        try {
            return $this->uninstallLocked($app, $dataPolicy);
        } finally {
            $lock->release();
        }
    }

    /** @return array{result: string, app: ?string, version: ?string, stage: string, problems: list<string>, sha256_verified: bool, signature_verified: bool, data_removed: bool, error_code: ?string} */
    private function uninstallLocked(string $app, string $dataPolicy): array
    {
        if ($this->isLocked()) {
            return $this->fail($app, null, 'gate', ['编译版或生产宿主不执行插件卸载'], false);
        }
        if (!in_array($dataPolicy, self::DATA_POLICIES, true)) {
            return $this->fail($app, null, 'gate', ['数据处理口径必须是 keep|export-delete|delete'], false);
        }
        $blocked = $this->pendingBlock($app);
        if ($blocked !== null) {
            return $this->fail($app, null, $blocked['stage'], $blocked['problems'], false);
        }
        $current = $this->registry->installedVersion($app);
        if ($current === null) {
            return $this->fail($app, null, 'gate', ['插件未安装：' . $app], false);
        }
        $pluginPath = $this->pluginDir . '/' . $app;
        if (!is_dir($pluginPath)) {
            return $this->fail($app, $current, 'gate', ['插件有安装记录但运行目录缺失：' . $pluginPath], false);
        }

        $installedRequires = PluginInstalledManifests::requires($this->pluginDir, $this->registry->installedVersions());
        if ($installedRequires === null) {
            return $this->fail($app, $current, 'gate', [PackageText::message('installed_requires_unavailable')], false);
        }
        $reverseCheck = PluginCompatibility::checkReverseDependencies($app, $installedRequires);
        if (!$reverseCheck['ok']) {
            return $this->fail($app, $current, 'gate', $reverseCheck['problems'], false);
        }

        $snapshot = $this->registry->snapshot($app);
        if ($snapshot === null) {
            return $this->fail($app, $current, 'gate', [PackageText::message('executor_registry_row_missing', ['app' => $app])], false);
        }
        $journal = $this->journal();
        try {
            $id = $journal->begin('uninstall', $app, $dataPolicy, $pluginPath, $snapshot);
        } catch (\Throwable $error) {
            // journal 写不进时按失败报告返回，不把未捕获异常抛给调用方
            return $this->fail($app, $current, 'journal', ['操作中断：' . $error->getMessage()], false);
        }
        $backup = $this->workDir . '/backup-' . $app . '-' . $id;
        $committed = false;
        $stage = 'remove';
        $pending = [];
        try {
            $journal->setPaths($id, backup: $backup);
            // 跨根改名经 SafeFs：两端根内限定 + 拒软链，失败显式报错不降级复制
            SafeFs::moveGuarded($pluginPath, $backup, [$this->pluginDir], [$this->workDir]);
            $journal->mark($id, 'removed');
            $this->registry->recordUninstall($app, false);
            $stage = 'collect';
            $report = ContractBuild::collectPlugins($this->repoRoot, $this->pluginDir);
            if ($report['result'] !== 'ok') {
                $pending = array_merge($report['problems'], $report['conflicts']);
                throw new \RuntimeException(PackageText::message('contract_collect_failed'));
            }
            $stage = 'commit';
            $journal->mark($id, 'committed');
            $committed = true;
            SafeFs::removeTreeGuarded($backup, [$this->workDir]);
            $journal->mark($id, 'purged');
            $journal->finish($id);
            if ($journal->isPending($id)) {
                throw new \RuntimeException(PackageText::message('journal_not_closed'));
            }

            $problems = [];
            if ($dataPolicy !== 'keep') {
                $problems[] = '已按 ' . $dataPolicy . ' 选择数据处理，但删数据要连库，由迁移执行器另行执行，本次未动插件数据';
            }

            return $this->report('ok', $app, $current, 'done', $problems, false, false, false);
        } catch (\Throwable $error) {
            $problems = array_merge($pending, ['操作中断：' . $error->getMessage()]);
            if (!$committed) {
                try {
                    // 回滚方向落盘后才许动目录和账本；写不进就原样留给 recover
                    $journal->mark($id, 'rollback');
                    $note = $journal->rollback($id);
                    if ($journal->isPending($id) && $note !== null) {
                        $problems[] = $note;
                    }
                } catch (\Throwable $journalError) {
                    $problems[] = PackageText::message('journal_rollback_mark_failed', ['message' => $journalError->getMessage()]);
                }
                // 收集通过后才失败的，生成物里已没有本插件，按恢复后的目录重收
                if ($stage === 'commit') {
                    ContractBuild::collectPlugins($this->repoRoot, $this->pluginDir);
                }
            }
            if ($journal->isPending($id)) {
                $problems[] = PackageText::message('journal_retained', ['id' => $id]);
            }

            return $this->fail($app, $current, $stage, array_values(array_unique($problems)), false);
        }
    }

    /**
     * 恢复被中断的操作：库没被改过的回滚目录与账本，改过的前滚到新版；
     * 清掉无 journal 的暂存与备份残留，再重跑契约收集让生成物与目录现状一致。
     * 有任一操作无法结案即返回 failed，journal 与材料保留。
     *
     * @return array{result: string, app: ?string, version: ?string, stage: string, problems: list<string>, notes: list<string>, sha256_verified: bool, signature_verified: bool, data_removed: bool, error_code: ?string}
     */
    public function recover(): array
    {
        try {
            $lock = PackageLifecycleLock::acquire($this->workDir, $this->pluginDir);
        } catch (\Throwable $error) {
            return [
                'result' => 'failed',
                'app' => null,
                'version' => null,
                'stage' => 'recover',
                'problems' => [PackageText::message('cli_operation_interrupted', ['message' => $error->getMessage()])],
                'notes' => [],
                'sha256_verified' => false,
                'signature_verified' => false,
                'data_removed' => false,
                'error_code' => null,
            ];
        }
        try {
            return $this->recoverLocked();
        } finally {
            $lock->release();
        }
    }

    /** @return array{result: string, app: ?string, version: ?string, stage: string, problems: list<string>, notes: list<string>, sha256_verified: bool, signature_verified: bool, data_removed: bool, error_code: ?string} */
    private function recoverLocked(): array
    {
        // 有宿主契约时，安装/升级日志要等契约也回到同一代才结案
        $collect = is_file($this->repoRoot . '/contract/openapi.yaml')
            ? fn (): bool => ContractBuild::collectPlugins($this->repoRoot, $this->pluginDir)['result'] === 'ok'
            : null;
        $journal = new PackageJournal($this->workDir, $this->pluginDir, $this->registry, $collect);
        $notes = [];
        $pendingIds = $journal->pendingIds();
        if ($pendingIds !== []
            && $this->registry instanceof MemoryPluginRegistry
            && !$this->registry->isPersistent()) {
            // 无库占位账本不能证明真实登记状态；锁内再确认到 journal 时只保留现场。
            return [
                'result' => 'failed',
                'app' => null,
                'version' => null,
                'stage' => 'config',
                'problems' => [PackageText::message('operation_ledger_unavailable')],
                'notes' => $notes,
                'sha256_verified' => false,
                'signature_verified' => false,
                'data_removed' => false,
                'error_code' => null,
            ];
        }
        foreach ($pendingIds as $id) {
            $migration = $journal->pendingMigration($id);
            $notes[] = $migration === null
                ? $journal->recoverEntry($id)
                : $this->settleMigration($journal, $id, $migration, true);
        }
        $leftovers = glob($this->workDir . '/staged-*');
        if ($leftovers !== false) {
            foreach ($leftovers as $dir) {
                // 落位前中断时，暂存目录可能是尚未结案操作的唯一新版副本。
                if (!is_dir($dir) || $journal->isPending(substr(basename($dir), strlen('staged-')))) {
                    continue;
                }
                try {
                    SafeFs::removeTreeGuarded($dir, [$this->workDir]);
                    $notes[] = '清掉无 journal 的暂存目录 ' . $dir;
                } catch (\Throwable $error) {
                    $notes[] = '暂存目录清理失败需人工核查 ' . $dir . '：' . $error->getMessage();
                }
            }
        }
        // 无 journal 的隔离目录同属残留：验签前中断的唯一遗物
        $isolations = glob($this->workDir . '/iso-*');
        if ($isolations !== false) {
            foreach ($isolations as $dir) {
                if (!is_dir($dir)) {
                    continue;
                }
                try {
                    SafeFs::removeTreeGuarded($dir, [$this->workDir]);
                    $notes[] = '清掉中断操作的隔离目录 ' . $dir;
                } catch (\Throwable $error) {
                    $notes[] = '隔离目录清理失败需人工核查 ' . $dir . '：' . $error->getMessage();
                }
            }
        }
        $materials = glob($this->workDir . '/material-*');
        if ($materials !== false) {
            foreach ($materials as $dir) {
                if (!is_dir($dir) || $journal->isPending(substr(basename($dir), strlen('material-')))) {
                    continue;
                }
                try {
                    SafeFs::removeTreeGuarded($dir, [$this->workDir]);
                    $notes[] = PackageText::message('material_dir_purged', ['path' => $dir]);
                } catch (\Throwable $error) {
                    $notes[] = PackageText::message('material_cleanup_failed', ['path' => $dir, 'message' => $error->getMessage()]);
                }
            }
        }
        $this->recoverOrphanBackups($notes);
        $problems = array_map(
            static fn (string $id): string => PackageText::message('journal_retained', ['id' => $id]),
            $journal->pendingIds(),
        );
        if (is_file($this->repoRoot . '/contract/openapi.yaml')) {
            $report = ContractBuild::collectPlugins($this->repoRoot, $this->pluginDir);
            if ($report['result'] !== 'ok') {
                $problems = array_merge($problems, $report['problems'], $report['conflicts']);
            }
        }

        return [
            'result' => $problems === [] ? 'ok' : 'failed',
            'app' => null,
            'version' => null,
            'stage' => 'recover',
            'problems' => $problems,
            'notes' => $notes,
            'sha256_verified' => false,
            'signature_verified' => false,
            'data_removed' => false,
            'error_code' => null,
        ];
    }

    /**
     * 同名未结案操作先按日志收敛，收不掉就拦；任何插件的迁移改过库还没结案时，
     * 新版文件先于库结构落位，其他包操作一并拦住。
     *
     * @return ?array{stage: string, problems: list<string>}
     */
    private function pendingBlock(string $app): ?array
    {
        $journal = $this->journal();
        foreach ($journal->pendingIds() as $id) {
            if ($journal->pendingMigration($id) !== null) {
                return ['stage' => 'recover', 'problems' => [PackageText::message('operation_pending')]];
            }
        }
        $pending = $journal->settleApp($app);

        return $pending === [] ? null : ['stage' => 'journal', 'problems' => array_map(
            static fn (string $id): string => PackageText::message('journal_retained', ['id' => $id]),
            $pending,
        )];
    }

    /**
     * 迁移已开跑的操作按数据库事实定方向：未结案意图一律保留；意图结案且账本
     * 精确回到基线即承认恢复点已还原并回滚，账本前进只能前滚到新版。
     *
     * @param PendingMigration $migration
     */
    private function settleMigration(PackageJournal $journal, string $id, array $migration, bool $forward): string
    {
        $app = $migration['app'];
        if ($this->isLocked()) {
            return PackageText::message('operation_compiled_recovery_retained', ['app' => $app]);
        }
        if ($this->migrationExecutor === null) {
            return PackageText::message('operation_executor_required', ['app' => $app]);
        }
        $target = $migration['target'];
        if ($target === null || preg_match('/\A[0-9a-f]{64}\z/', $target) !== 1) {
            return PackageText::message('operation_target_unverified', ['app' => $app]);
        }
        $note = PackageText::message('operation_retained', ['app' => $app]);
        try {
            $before = $this->migrationExecutor->ledgerState($app, function (array $state) use ($migration, $target, $app, $journal, $id, $forward, &$note): void {
                $baseline = $migration['baseline'];
                $problem = self::migrationProblem($app, $target, $baseline, $state);
                if ($problem !== null) {
                    $note = $problem;
                    return;
                }
                if ($migration['committed']) {
                    $consistency = $this->committedMigrationProblem($migration, $state);
                    $note = $consistency ?? ($journal->rollback($id, $target) ?? PackageText::message('operation_journal_lost', ['id' => $id]));
                } elseif ($state['applied'] === $baseline) {
                    $note = $journal->rollback($id, $target) ?? PackageText::message('operation_journal_lost', ['id' => $id]);
                } elseif ($forward) {
                    // 前滚交给 upgrade 重新取锁、核对原目标，不能在查账锁内嵌套执行。
                    $note = null;
                }
            });
        } catch (\Throwable $error) {
            return PackageText::message('operation_state_unreadable', ['app' => $app, 'message' => $error->getMessage()]);
        }

        return $note ?? $this->rollForward($journal, $id, $migration, $this->migrationExecutor, $before);
    }

    /**
     * @param list<string> $baseline
     * @param MigrationState $state
     */
    private static function migrationProblem(string $app, string $target, array $baseline, array $state): ?string
    {
        if ($state['target'] !== $target) {
            return PackageText::message('operation_target_unverified', ['app' => $app]);
        }
        if ($state['open']) {
            return PackageText::message('operation_migration_open', ['app' => $app]);
        }
        if (array_slice($state['applied'], 0, count($baseline)) !== $baseline) {
            return PackageText::message('operation_ledger_unconfirmed', ['app' => $app]);
        }

        return null;
    }

    /**
     * committed 只表示“提交决定已落盘”，不证明数据库仍保存那次提交。
     * 结案前在迁移锁内同时核对插件登记行、清单摘要与迁移账本版本；原库被恢复回
     * 迁移前恢复点时三者必然不齐，必须保留 journal，而不能凭插件目录存在清案。
     *
     * @param PendingMigration $migration
     * @param MigrationState $state
     */
    private function committedMigrationProblem(array $migration, array $state): ?string
    {
        $app = $migration['app'];
        try {
            $row = $this->registry->snapshot($app);
        } catch (\Throwable) {
            $row = null;
        }
        $versions = $migration['required_versions'] ?? PackageMigrationMaterial::migrationVersions($migration['materials']);
        if ($row === null || $versions === null || !hash_equals($migration['digest'], $row->manifestSha256)) {
            return PackageText::message('operation_committed_inconsistent', ['app' => $app]);
        }
        foreach (array_values(array_unique(array_merge($migration['baseline'], $versions))) as $version) {
            if (!in_array($version, $state['applied'], true)) {
                return PackageText::message('operation_committed_inconsistent', ['app' => $app]);
            }
        }

        return null;
    }

    /**
     * 迁移释放锁会断开连接。插件账本写入必须重新核准原库，并在持有迁移锁的同一 session 内执行。
     *
     * @param MigrationState $before
     * @param \Closure(): void $write
     */
    private function writeRegistryLocked(PluginMigrationExecutor $executor, string $app, array $before, \Closure $write): void
    {
        $executor->ledgerState($app, function (array $state) use ($app, $before, $write): void {
            $problem = self::migrationProblem($app, $before['target'], $before['applied'], $state);
            if ($problem !== null) {
                throw new RegistryWritePrecheckException($problem);
            }
            $write->__invoke();
        });
    }

    /**
     * 登记与迁移账本使用同一受保护 session，避免锁释放后的重连写入异库账本。
     *
     * @param MigrationState $before
     */
    private function registerMigrated(PluginMigrationExecutor $executor, PluginPackageManifest $manifest, string $digest, array $before): void
    {
        $app = $manifest->app;
        $this->writeRegistryLocked($executor, $app, $before, function () use ($app, $manifest, $digest): void {
            $this->registry->recordInstall($app, $app, $manifest->version, $digest);
        });
    }

    /**
     * 迁移已改过库：用保留的新版材料补齐迁移、登记与契约产物。
     *
     * @param PendingMigration $migration
     * @param MigrationState $before
     */
    private function rollForward(PackageJournal $journal, string $id, array $migration, PluginMigrationExecutor $executor, array $before): string
    {
        $app = $migration['app'];
        $pluginPath = $this->pluginDir . '/' . $app;
        $raw = is_file($pluginPath . '/manifest.json') ? file_get_contents($pluginPath . '/manifest.json') : false;
        $manifest = is_string($raw) && hash('sha256', $raw) === $migration['digest'] ? PluginPackageManifest::parse($raw)['manifest'] : null;
        if ($manifest === null || $manifest->app !== $app || $manifest->migrations === null) {
            return PackageText::message('operation_material_missing', ['app' => $app]);
        }
        $materialRoot = $this->workDir . '/material-' . $id;
        $forwardError = null;
        $cleanupError = null;
        $settled = null;
        try {
            PackageMigrationMaterial::assertVerified($manifest, $migration['materials']);
            PackageMigrationMaterial::assertLiveMatches($pluginPath, $manifest, $migration['materials']);
            if (is_dir($materialRoot)) {
                SafeFs::removeTreeGuarded($materialRoot, [$this->workDir]);
            }
            PackageMigrationMaterial::write($materialRoot, $raw, $migration['materials']);
            $executor->apply($manifest, $materialRoot, $before['target']);
            $this->registerMigrated($executor, $manifest, $migration['digest'], $before);
            $report = ContractBuild::collectPlugins($this->repoRoot, $this->pluginDir);
            if ($report['result'] !== 'ok') {
                throw new \RuntimeException(implode('；', array_merge($report['problems'], $report['conflicts'])));
            }
            $journal->mark($id, 'committed');
            $this->writeRegistryLocked($executor, $app, $before, function () use ($journal, $id, $before, &$settled): void {
                $settled = $journal->rollback($id, $before['target']);
            });
        } catch (\Throwable $error) {
            $forwardError = $error;
        } finally {
            if (is_dir($materialRoot)) {
                try {
                    SafeFs::removeTreeGuarded($materialRoot, [$this->workDir]);
                } catch (\Throwable $error) {
                    $cleanupError = $error;
                }
            }
        }
        if ($forwardError instanceof \Throwable) {
            return PackageText::message('operation_forward_failed', ['app' => $app, 'message' => $forwardError->getMessage()]);
        }
        if ($cleanupError instanceof \Throwable) {
            return PackageText::message('operation_forward_failed', ['app' => $app, 'message' => $cleanupError->getMessage()]);
        }
        if ($settled === null) {
            return PackageText::message('operation_journal_lost', ['id' => $id]);
        }
        if ($journal->isPending($id)) {
            return PackageText::message('operation_forward_failed', ['app' => $app, 'message' => $settled]);
        }

        return PackageText::message('operation_forwarded', ['app' => $app, 'version' => $manifest->version]);
    }

    private function manifestDigest(string $pluginPath): string
    {
        $digest = is_file($pluginPath . '/manifest.json') ? hash_file('sha256', $pluginPath . '/manifest.json') : false;

        return is_string($digest) ? $digest : '';
    }

    /**
     * 扫无 journal 对应的 backup-<app>-<id> 孤儿目录：插件目录缺失就挪回去，
     * 还在就是已完成操作的残留，直接清掉。有 journal 的不算孤儿，
     * journal rollback 自己会处理（含解析不了留下的人工核查件）。
     *
     * @param list<string> $notes
     */
    private function recoverOrphanBackups(array &$notes): void
    {
        $leftovers = glob($this->workDir . '/backup-*');
        if ($leftovers === false) {
            return;
        }
        foreach ($leftovers as $dir) {
            if (!is_dir($dir)) {
                continue;
            }
            // 目录名 backup-<app>-<kind>-<hex12>：app 自带连字符，从尾巴拆 journal id
            if (!preg_match('/^backup-(.+)-((?:install|upgrade|uninstall)-[0-9a-f]{12})$/', basename($dir), $match)) {
                continue;
            }
            if (is_file($this->workDir . '/' . $match[2] . '.json')) {
                continue;
            }
            $pluginPath = $this->pluginDir . '/' . $match[1];
            if (is_dir($pluginPath)) {
                try {
                    SafeFs::removeTreeGuarded($dir, [$this->workDir]);
                    $notes[] = '清掉已完成操作的遗留备份 ' . $dir;
                } catch (\Throwable $error) {
                    $notes[] = '遗留备份清理失败需人工核查 ' . $dir . '：' . $error->getMessage();
                }
                continue;
            }
            try {
                SafeFs::moveGuarded($dir, $pluginPath, [$this->workDir], [$this->pluginDir]);
                $notes[] = '恢复孤儿备份 ' . $dir . ' 到 ' . $pluginPath;
            } catch (\Throwable $error) {
                $notes[] = '孤儿备份恢复失败，需人工核查 ' . $dir . '：' . $error->getMessage();
            }
        }
    }

    /**
     * 顺序：编译闸 → 隔离复制 → 副本验签 → 副本 inspect → 安装闸 → journal
     * → 副本解包暂存 → 落位 → 契约预检 → 迁移 → 记账 → 契约收集 → 清隔离目录。
     * TOCTOU 消解：zip 先流式拷入本操作独占的 iso-<hex> 隔离目录，之后
     * 验签/检查/解包只操作隔离副本，原路径不再使用；验签失败零载荷写入，
     * 隔离副本随清理回收，清理失败如实进 problems 不吞掉。
     *
     * @return array{result: string, app: ?string, version: ?string, stage: string, problems: list<string>, sha256_verified: bool, signature_verified: bool, data_removed: bool, error_code: ?string}
     */
    private function applyPackage(
        string $zipFile,
        ?string $sha256,
        ?string $signatureFile,
        bool $allowUnsigned,
        string $kind,
    ): array {
        try {
            $lock = PackageLifecycleLock::acquire($this->workDir, $this->pluginDir);
        } catch (\Throwable $error) {
            return $this->fail(null, null, 'journal', [PackageText::message('cli_operation_interrupted', ['message' => $error->getMessage()])], false);
        }
        try {
            return $this->applyPackageLocked($zipFile, $sha256, $signatureFile, $allowUnsigned, $kind);
        } finally {
            $lock->release();
        }
    }

    /** @return array{result: string, app: ?string, version: ?string, stage: string, problems: list<string>, sha256_verified: bool, signature_verified: bool, data_removed: bool, error_code: ?string} */
    private function applyPackageLocked(
        string $zipFile,
        ?string $sha256,
        ?string $signatureFile,
        bool $allowUnsigned,
        string $kind,
    ): array {
        if ($this->isLocked()) {
            return $this->fail(null, null, 'gate', ['编译版或生产宿主不执行插件安装与升级'], false);
        }
        try {
            $isolation = $this->isolatePackage($zipFile);
        } catch (\Throwable $error) {
            return $this->fail(null, null, 'isolate', ['操作中断：' . $error->getMessage()], false);
        }
        try {
            $result = $this->applyIsolated($isolation . '/package.zip', $sha256, $signatureFile, $allowUnsigned, $kind);
        } catch (\Throwable $error) {
            $result = $this->fail(null, null, 'isolate', ['操作中断：' . $error->getMessage()], false);
        }
        try {
            SafeFs::removeTreeGuarded($isolation, [$this->workDir]);
        } catch (\Throwable $cleanup) {
            $result['problems'][] = '隔离目录清理失败需人工核查 ' . $isolation . '：' . $cleanup->getMessage();
        }

        return $result;
    }

    /** 包流式拷入本操作独占隔离目录，返回隔离目录绝对路径。 */
    private function isolatePackage(string $zipFile): string
    {
        if (!is_file($zipFile)) {
            throw new \RuntimeException('安装包不存在：' . $zipFile);
        }
        $safe = SafeFs::open($this->workDir);
        $name = 'iso-' . bin2hex(random_bytes(6));
        $safe->makeDir($name, 0700);
        $source = fopen($zipFile, 'rb');
        if ($source === false) {
            throw new \RuntimeException('无法读取安装包：' . $zipFile);
        }
        try {
            $safe->writeStream($name . '/package.zip', $source, 0600);
        } finally {
            fclose($source);
        }

        return $safe->root() . '/' . $name;
    }

    /** @return array{result: string, app: ?string, version: ?string, stage: string, problems: list<string>, sha256_verified: bool, signature_verified: bool, data_removed: bool, error_code: ?string} */
    private function applyIsolated(
        string $zipFile,
        ?string $sha256,
        ?string $signatureFile,
        bool $allowUnsigned,
        string $kind,
    ): array {
        // 同一份隔离副本按固定顺序准入：可信预期摘要 → Ed25519 验签 → 严格 D02 结构检查。
        // 摘要不符先拒绝，不进入验签/解包；验签失败零载荷写入。
        $shaOk = $this->shaMatches($zipFile, $sha256);
        if ($sha256 !== null && !$shaOk) {
            return $this->fail(null, null, 'sha256', [PackageText::message('supply_sha256_mismatch')], false);
        }
        $signature = PackageSignature::checkPackage($zipFile, $signatureFile, $this->trustStore->load(), $allowUnsigned);
        if ($signature['problems'] !== []) {
            return $this->fail(null, null, 'signature', $signature['problems'], $shaOk);
        }
        $seen = PackageArchive::inspectStandardRelease($zipFile, $sha256);
        if ($seen['manifest'] === null || $seen['payload'] === null || !isset($seen['entries'])) {
            // inspect 命中的结构化拒因（如带 migrations 的包）透传成 error_code，
            // 其余问题为 null；install/upgrade 共用此路，两边同时生效
            return $this->fail(null, null, 'inspect', $seen['problems'], $shaOk, $seen['error_code']);
        }
        $manifest = $seen['manifest'];
        $app = $manifest->app;
        $pluginPath = $this->pluginDir . '/' . $app;
        $blocked = $this->pendingBlock($app);
        if ($blocked !== null) {
            return $this->fail($app, $manifest->version, $blocked['stage'], $blocked['problems'], $shaOk);
        }
        $current = $this->registry->installedVersion($app);
        $problems = $this->gateProblems($kind, $manifest, $current, $pluginPath);
        if ($problems !== []) {
            return $this->fail($app, $manifest->version, 'gate', $problems, $shaOk);
        }

        // 在替换文件前取基线。锁忙、连接异常或已有未结案意图时，运行目录保持原样。
        // 账本快照必须在同一个核验过目标库的迁移锁会话内读取：迁移锁释放会断开
        // 连接，快照若在会话外读，重连可能落到另一个库，异库快照会在恢复时覆写原库账本。
        $state = null;
        $snapshotted = false;
        $snapshot = null;
        if ($manifest->migrations !== null && $this->migrationExecutor !== null) {
            try {
                $state = $this->migrationExecutor->ledgerState($app, function () use ($app, &$snapshot, &$snapshotted): void {
                    $snapshot = $this->registry->snapshot($app);
                    $snapshotted = true;
                });
            } catch (\Throwable $error) {
                return $this->fail($app, $manifest->version, 'migrate', [
                    PackageText::message('operation_state_unreadable', ['app' => $app, 'message' => $error->getMessage()]),
                ], $shaOk);
            }
            if ($state['open']) {
                return $this->fail($app, $manifest->version, 'migrate', [
                    PackageText::message('operation_migration_open', ['app' => $app]),
                ], $shaOk);
            }
        }

        if (!$snapshotted) {
            $snapshot = $this->registry->snapshot($app);
        }
        $upgradeSnapshot = null;
        if ($kind === 'upgrade') {
            if (!$snapshot instanceof PluginSnapshot || !in_array($snapshot->state, ['enabled', 'installed', 'disabled'], true)) {
                return $this->fail($app, $manifest->version, 'gate', [
                    PackageText::message('registry_restore_conflict', ['app' => $app]),
                ], $shaOk);
            }
            $upgradeSnapshot = $snapshot;
        }

        $journal = $this->journal();
        try {
            $id = $journal->begin($kind, $app, 'keep', $pluginPath, $snapshot);
            // 迁移目标与基线在写账本之前就落盘：否则解压失败等早期回滚没有
            // 目标指纹可核验，重连异库时会误判已还原并删掉 journal，原库
            // 插件就此卡在 upgrading。清单摘要等暂存后由后面的 markMigrating 补写。
            if ($state !== null) {
                $journal->markMigrating($id, '', $state['applied'], $state['target']);
            }
        } catch (\Throwable $error) {
            return $this->fail($app, $manifest->version, 'journal', ['操作中断：' . $error->getMessage()], $shaOk);
        }
        $staged = $this->workDir . '/staged-' . $id;
        $backup = $this->workDir . '/backup-' . $app . '-' . $id;
        $materialRoot = $this->workDir . '/material-' . $id;
        $collected = false;
        $stage = 'extract';
        $pending = [];
        try {
            $this->ensurePluginDir();
            if ($upgradeSnapshot !== null) {
                // 先落盘再写账本：两步之间中断时，恢复凭它认出 upgrading 是本次写入的
                $journal->mark($id, 'upgrade_prepared');
                if ($state !== null) {
                    $writeStarted = false;
                    try {
                        $this->writeRegistryLocked($this->migrationExecutor, $app, $state, function () use ($app, $upgradeSnapshot, &$writeStarted): void {
                            $writeStarted = true;
                            $this->registry->beginUpgrade($app, $upgradeSnapshot);
                        });
                    } catch (\Throwable $error) {
                        if ($writeStarted && !$error instanceof PluginRegistryConflictException) {
                            throw $error;
                        }
                        // 条件更新未命中或写入闭包尚未调用时，本操作只有 journal 这一处副作用；
                        // 绝不能走普通 rollback 把另一进程已占有的 upgrading 状态写回旧快照。
                        return $this->fail($app, $manifest->version, $stage, $this->abandonUpgrade($journal, $id, $error), $shaOk);
                    }
                } else {
                    try {
                        $this->registry->beginUpgrade($app, $upgradeSnapshot);
                    } catch (PluginRegistryConflictException $error) {
                        return $this->fail($app, $manifest->version, $stage, $this->abandonUpgrade($journal, $id, $error), $shaOk);
                    }
                }
                $journal->mark($id, 'upgrading');
            }
            PackageArchive::unpack($zipFile, $seen['payload'], $staged, $manifest, [], $seen['entries']);
            $journal->setPaths($id, staged: $staged);
            $journal->mark($id, 'staged');
            if ($state !== null) {
                $materials = PackageMigrationMaterial::capture($staged, $manifest);
                PackageMigrationMaterial::assertVerified($manifest, $materials);
                $manifestRaw = file_get_contents($staged . '/manifest.json');
                if (!is_string($manifestRaw)) {
                    throw new \RuntimeException(PackageText::message('operation_material_missing', ['app' => $app]));
                }
                PackageMigrationMaterial::write($materialRoot, $manifestRaw, $materials);
                $driver = $this->databaseFacts?->driver;
                $directory = $driver === null ? null : ($manifest->migrations->directories[$driver] ?? null);
                $requiredVersions = $directory === null ? null : PackageMigrationMaterial::migrationVersions($materials, $directory);
                if ($requiredVersions === null) {
                    throw new \RuntimeException(PackageText::message('operation_material_missing', ['app' => $app]));
                }
                $journal->markMigrating($id, $this->manifestDigest($staged), $state['applied'], $state['target'], $materials, $requiredVersions);
            }
            $stage = 'place';
            if ($kind === 'upgrade' && is_dir($pluginPath)) {
                $journal->setPaths($id, backup: $backup);
                // 跨根改名经 SafeFs：两端根内限定 + 拒软链，失败显式报错不降级复制
                SafeFs::moveGuarded($pluginPath, $backup, [$this->pluginDir], [$this->workDir]);
                $journal->mark($id, 'backup');
            }
            SafeFs::moveGuarded($staged, $pluginPath, [$this->workDir], [$this->pluginDir]);
            $journal->mark($id, 'placed');
            $stage = 'collect';
            $precheck = ContractBuild::validatePlugins($this->repoRoot, $this->pluginDir);
            if ($precheck['result'] !== 'ok') {
                $pending = array_merge($precheck['problems'], $precheck['conflicts']);
                throw new \RuntimeException(PackageText::message('contract_collect_failed'));
            }
            $stage = 'migrate';
            $placedDigest = $this->manifestDigest($pluginPath);
            if ($state !== null) {
                $journal->mark($id, 'migration_invoked');
                try {
                    $this->migrationExecutor->apply($manifest, $materialRoot, $state['target']);
                } catch (\Sandadmin\Infra\Migration\Exception\ZeroWriteProof $error) {
                    // 执行器能证明连迁移意图都没有写入时，才允许把“库仍在基线”解释为未动过。
                    $journal->mark($id, 'migration_untouched');
                    throw $error;
                }
                $journal->mark($id, 'migrated');
                $stage = 'register';
                $this->registerMigrated($this->migrationExecutor, $manifest, $placedDigest, $state);
            } else {
                $stage = 'register';
                $this->registry->recordInstall($app, $app, $manifest->version, $placedDigest);
            }
            $journal->markRegistered($id, $placedDigest);
            $stage = 'collect';
            $report = ContractBuild::collectPlugins($this->repoRoot, $this->pluginDir);
            if ($report['result'] !== 'ok') {
                $pending = array_merge($report['problems'], $report['conflicts']);
                throw new \RuntimeException(PackageText::message('contract_collect_failed'));
            }
            $collected = true;
            // 提交决定落盘后只向前清备份，中断恢复不得再回滚
            $journal->mark($id, 'committed');
        } catch (\Throwable $error) {
            $problems = array_merge($pending, ['操作中断：' . $error->getMessage()]);
            $this->undoPlace($id, $pluginPath, $problems);
            if (!$journal->isPending($id) && is_dir($materialRoot)) {
                try {
                    SafeFs::removeTreeGuarded($materialRoot, [$this->workDir]);
                } catch (\Throwable $cleanup) {
                    $problems[] = PackageText::message('material_cleanup_failed', ['path' => $materialRoot, 'message' => $cleanup->getMessage()]);
                }
            }
            if ($collected) {
                $report = ContractBuild::collectPlugins($this->repoRoot, $this->pluginDir);
                $problems = array_merge($problems, $report['problems'], $report['conflicts']);
            }

            return $this->fail($app, $manifest->version, $stage, $problems, $shaOk);
        }
        if ($upgradeSnapshot !== null) {
            try {
                $closeDigest = $this->manifestDigest($pluginPath);
                if ($state !== null) {
                    $this->writeRegistryLocked($this->migrationExecutor, $app, $state, function () use ($app, $upgradeSnapshot, $manifest, $closeDigest): void {
                        $this->registry->finishUpgrade($app, $upgradeSnapshot, $manifest->version, $closeDigest);
                    });
                } else {
                    $this->registry->finishUpgrade($app, $upgradeSnapshot, $manifest->version, $closeDigest);
                }
            } catch (\Throwable $error) {
                return $this->fail($app, $manifest->version, 'finish', [
                    PackageText::message('upgrade_close_failed', ['app' => $app, 'message' => $error->getMessage()]),
                ], $shaOk);
            }
        }
        try {
            if (is_dir($backup)) {
                SafeFs::removeTreeGuarded($backup, [$this->workDir]);
            }
            if (is_dir($materialRoot)) {
                SafeFs::removeTreeGuarded($materialRoot, [$this->workDir]);
            }
            $journal->finish($id);
        } catch (\Throwable $error) {
            return $this->fail($app, $manifest->version, 'cleanup', [
                PackageText::message('cli_operation_interrupted', ['message' => $error->getMessage()]),
                PackageText::message('journal_retained', ['id' => $id]),
            ], $shaOk);
        }

        return $this->report('ok', $app, $manifest->version, 'done', [], $shaOk, $signature['verified'], false);
    }

    /**
     * 确认本次没有写入账本时清掉日志。先记下「未占有」，
     * 日志万一删不掉，后续恢复也不会拿旧快照覆盖别人的 upgrading。
     *
     * @return list<string>
     */
    private function abandonUpgrade(PackageJournal $journal, string $id, \Throwable $error): array
    {
        $problems = [$error->getMessage()];
        try {
            $journal->mark($id, 'upgrade_unclaimed');
        } catch (\Throwable $markError) {
            $problems[] = PackageText::message('cli_operation_interrupted', ['message' => $markError->getMessage()]);
        }
        $journal->finish($id);
        if ($journal->isPending($id)) {
            $problems[] = PackageText::message('journal_retained', ['id' => $id]);
        }

        return $problems;
    }

    private function ensurePluginDir(): void
    {
        if (is_dir($this->pluginDir)) {
            return;
        }
        if (!mkdir($this->pluginDir, 0755, true) && !is_dir($this->pluginDir)) {
            throw new \RuntimeException('无法创建插件目录：' . $this->pluginDir);
        }
        chmod($this->pluginDir, 0755);
    }

    /**
     * @return list<string>
     */
    private function gateProblems(string $kind, PluginPackageManifest $manifest, ?string $current, string $pluginPath): array
    {
        $problems = [];
        $app = $manifest->app;
        if ($kind === 'install') {
            if ($current !== null) {
                $problems[] = '插件已安装：' . $app . ' ' . $current;
            }
            if (is_dir($pluginPath)) {
                $problems[] = '插件目录已存在，不静默覆盖：' . $pluginPath;
            }
        } else {
            if ($current === null) {
                $problems[] = '插件未安装，无法升级：' . $app;
            } elseif ($kind === 'upgrade' && $current === $manifest->version) {
                $problems[] = '目标版本与已装版本相同，不算升级：' . $current;
            }
            if ($current !== null && !is_dir($pluginPath)) {
                $problems[] = '插件有安装记录但运行目录缺失：' . $pluginPath;
            }
        }
        $installedVersions = $this->registry->installedVersions();
        $installedRequires = [];
        if ($kind === 'upgrade' && $current !== null) {
            $loadedRequires = PluginInstalledManifests::requires($this->pluginDir, $installedVersions);
            if ($loadedRequires === null) {
                $problems[] = PackageText::message('installed_requires_unavailable');
            } else {
                $installedRequires = $loadedRequires;
            }
        }
        // 启用不执行迁移：结构在安装/升级时已补齐，未结案的在前面已拦下
        if ($kind !== 'enable' && $manifest->migrations !== null) {
            if ($this->migrationExecutor === null) {
                $problems[] = PackageText::message('migration_executor_unavailable');
            } else {
                $problems = array_merge($problems, $this->migrationExecutor->preflight($manifest));
            }
        }
        if ($this->databaseFacts === null) {
            $problems[] = PackageText::message('db_facts_unavailable');
        } else {
            $compatibility = PluginCompatibility::evaluate(
                $manifest,
                $this->databaseFacts->driver,
                $this->databaseFacts->serverVersion,
                $this->databaseFacts->extensions,
                $installedVersions,
                $this->registry->occupiedApps(),
                $kind === 'enable' ? null : $current,
                $installedRequires,
            );
            if (!$compatibility['ok']) {
                $problems = array_merge($problems, $compatibility['problems']);
            }
        }

        return array_values(array_unique($problems));
    }

    /**
     * 安装/升级失败后的原地回滚，与中断恢复走同一条 journal 路径；迁移已改过库的不回滚。
     * @param list<string> $problems
     */
    private function undoPlace(string $id, string $pluginPath, array &$problems): void
    {
        $journal = $this->journal();
        $migration = $journal->pendingMigration($id);
        $note = $migration === null ? $journal->rollback($id) : $this->settleMigration($journal, $id, $migration, false);
        if ($note === null) {
            $problems[] = 'journal 缺失，文件回滚未完成，需人工核查 ' . $pluginPath;
        } elseif ($journal->isPending($id)) {
            $problems[] = $note;
        }
    }

    /** 生命周期闸只看构建清单：development 之外的缺失、坏 JSON 与取值都按编译制品拒绝。 */
    private function isLocked(): bool
    {
        return BuildKind::compiledForFile($this->buildManifest);
    }

    private function shaMatches(string $zipFile, ?string $sha256): bool
    {
        if ($sha256 === null || !is_file($zipFile)) {
            return false;
        }
        $digest = hash_file('sha256', $zipFile);

        return is_string($digest) && hash_equals(strtolower($sha256), $digest);
    }

    private function journal(): PackageJournal
    {
        return new PackageJournal($this->workDir, $this->pluginDir, $this->registry);
    }

    /**
     * @param list<string> $problems
     * @return array{result: string, app: ?string, version: ?string, stage: string, problems: list<string>, sha256_verified: bool, signature_verified: bool, data_removed: bool, error_code: ?string}
     */
    private function report(string $result, ?string $app, ?string $version, string $stage, array $problems, bool $shaOk, bool $sigOk, bool $dataRemoved, ?string $errorCode = null): array
    {
        return [
            'result' => $result,
            'app' => $app,
            'version' => $version,
            'stage' => $stage,
            'problems' => $problems,
            'sha256_verified' => $shaOk,
            'signature_verified' => $sigOk,
            'data_removed' => $dataRemoved,
            'error_code' => $errorCode,
        ];
    }

    /**
     * @param list<string> $problems
     * @return array{result: string, app: ?string, version: ?string, stage: string, problems: list<string>, sha256_verified: bool, signature_verified: bool, data_removed: bool, error_code: ?string}
     */
    private function fail(?string $app, ?string $version, string $stage, array $problems, bool $shaOk, ?string $errorCode = null): array
    {
        return $this->report('failed', $app, $version, $stage, $problems, false, false, false, $errorCode);
    }
}
