<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Package;

use Sandadmin\Contract\Build\ContractBuild;
use Sandadmin\Contract\KernelApi\KernelApiVersion;
use Sandadmin\Infra\BuildKind;
use Sandadmin\Infra\File\SafeFs;

/**
 * 离线包安装/升级/卸载执行器（CLI 通道）。顺序：构建闸 → Ed25519 验签
 * → 检查 zip → 安装闸 → journal → 解包暂存 → 落位 → 记账本 → 契约收集。
 * 验签在解包前，拒绝零副作用；失败回滚，进程中断由 journal 恢复。
 * signature_verified 真验签通过才为 true，未签名放行（仅未编译版 +
 * 显式 allowUnsigned）为 false。buildManifest 是构建清单路径，缺失或
 * 非 development 都按编译制品拒绝。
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
        private readonly string $dbDriver,
        private readonly string $buildManifest,
        ?PackageTrustStore $trustStore = null,
    ) {
        $this->trustStore = $trustStore ?? PackageTrustStore::forRepo($repoRoot, $buildManifest);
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
            $lock = PackageLifecycleLock::acquire($this->workDir);
        } catch (\Throwable $error) {
            return $this->fail($app, null, 'journal', [PackageText::message('cli_operation_interrupted', ['message' => $error->getMessage()])], false);
        }
        $version = null;
        $stage = 'gate';
        try {
            if ($this->journal()->settleApp($app) !== []) {
                return $this->fail($app, null, 'journal', [PackageText::message('executor_enable_pending_journal')], false);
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
            $lock = PackageLifecycleLock::acquire($this->workDir);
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
        $pending = $this->journal()->settleApp($app);
        if ($pending !== []) {
            return $this->fail($app, null, 'journal', array_map(
                static fn (string $id): string => PackageText::message('journal_retained', ['id' => $id]),
                $pending,
            ), false);
        }
        $current = $this->registry->installedVersion($app);
        if ($current === null) {
            return $this->fail($app, null, 'gate', ['插件未安装：' . $app], false);
        }
        $pluginPath = $this->pluginDir . '/' . $app;
        if (!is_dir($pluginPath)) {
            return $this->fail($app, $current, 'gate', ['插件有安装记录但运行目录缺失：' . $pluginPath], false);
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
                throw new \RuntimeException('插件契约收集未通过');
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
     * 恢复被中断的操作：回滚未完结 journal、清掉无 journal 的暂存与备份残留，
     * 再重跑契约收集让生成物与目录现状一致。
     *
     * @return array{result: string, app: ?string, version: ?string, stage: string, problems: list<string>, notes: list<string>, sha256_verified: bool, signature_verified: bool, data_removed: bool, error_code: ?string}
     */
    public function recover(): array
    {
        try {
            $lock = PackageLifecycleLock::acquire($this->workDir);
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
        $notes = $this->journal()->recoverPending();
        $leftovers = glob($this->workDir . '/staged-*');
        if ($leftovers !== false) {
            foreach ($leftovers as $dir) {
                if (!is_dir($dir)) {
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
        $this->recoverOrphanBackups($notes);
        $problems = array_map(
            static fn (string $id): string => PackageText::message('journal_retained', ['id' => $id]),
            $this->journal()->pendingIds(),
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
     * → 副本解包暂存 → 落位 → 记账 → 契约收集 → 清隔离目录。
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
            $lock = PackageLifecycleLock::acquire($this->workDir);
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
        $shaOk = $this->shaMatches($zipFile, $sha256);
        if ($this->isLocked()) {
            return $this->fail(null, null, 'gate', ['编译版或生产宿主不执行插件安装与升级'], $shaOk);
        }
        try {
            $isolation = $this->isolatePackage($zipFile);
        } catch (\Throwable $error) {
            return $this->fail(null, null, 'isolate', ['操作中断：' . $error->getMessage()], $shaOk);
        }
        try {
            $result = $this->applyIsolated($isolation . '/package.zip', $sha256, $signatureFile, $allowUnsigned, $kind, $shaOk);
        } catch (\Throwable $error) {
            $result = $this->fail(null, null, 'isolate', ['操作中断：' . $error->getMessage()], $shaOk);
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
        bool $shaOk,
    ): array {
        // 先验签再解包：此时 zip 目录项都还没解析、零载荷写入，
        // 编译版闸在前面已整体拒绝，allowUnsigned 的口子进不了生产
        $signature = PackageSignature::checkPackage($zipFile, $signatureFile, $this->trustStore->load(), $allowUnsigned);
        if ($signature['problems'] !== []) {
            return $this->fail(null, null, 'signature', $signature['problems'], $shaOk);
        }
        $seen = PackageArchive::inspect($zipFile, $sha256);
        if ($seen['manifest'] === null || $seen['payload'] === null) {
            // inspect 命中的结构化拒因（如带 migrations 的包）透传成 error_code，
            // 其余问题为 null；install/upgrade 共用此路，两边同时生效
            return $this->fail(null, null, 'inspect', $seen['problems'], $shaOk, $seen['error_code']);
        }
        $manifest = $seen['manifest'];
        $app = $manifest->app;
        $pluginPath = $this->pluginDir . '/' . $app;
        $pendingJournals = $this->journal()->settleApp($app);
        if ($pendingJournals !== []) {
            return $this->fail($app, $manifest->version, 'journal', array_map(
                static fn (string $id): string => PackageText::message('journal_retained', ['id' => $id]),
                $pendingJournals,
            ), $shaOk);
        }
        $current = $this->registry->installedVersion($app);
        $problems = $this->gateProblems($kind, $manifest, $current, $pluginPath);
        if ($problems !== []) {
            return $this->fail($app, $manifest->version, 'gate', $problems, $shaOk);
        }

        $journal = $this->journal();
        try {
            $id = $journal->begin($kind, $app, 'keep', $pluginPath);
        } catch (\Throwable $error) {
            return $this->fail($app, $manifest->version, 'journal', ['操作中断：' . $error->getMessage()], $shaOk);
        }
        $staged = $this->workDir . '/staged-' . $id;
        $backup = $this->workDir . '/backup-' . $app . '-' . $id;
        $snapshot = null;
        $registered = false;
        $stage = 'extract';
        $pending = [];
        try {
            $this->ensurePluginDir();
            PackageArchive::unpack($zipFile, $seen['payload'], $staged, $manifest);
            $journal->setPaths($id, staged: $staged);
            $journal->mark($id, 'staged');
            $stage = 'place';
            if ($kind === 'upgrade' && is_dir($pluginPath)) {
                $journal->setPaths($id, backup: $backup);
                // 跨根改名经 SafeFs：两端根内限定 + 拒软链，失败显式报错不降级复制
                SafeFs::moveGuarded($pluginPath, $backup, [$this->pluginDir], [$this->workDir]);
                $journal->mark($id, 'backup');
            }
            SafeFs::moveGuarded($staged, $pluginPath, [$this->workDir], [$this->pluginDir]);
            $journal->mark($id, 'placed');
            $stage = 'register';
            $digest = hash_file('sha256', $pluginPath . '/manifest.json');
            $snapshot = $this->registry->snapshot($app);
            $this->registry->recordInstall($app, $app, $manifest->version, is_string($digest) ? $digest : '');
            $registered = true;
            $journal->mark($id, 'registered');
            $stage = 'collect';
            $report = ContractBuild::collectPlugins($this->repoRoot, $this->pluginDir);
            if ($report['result'] !== 'ok') {
                $pending = array_merge($report['problems'], $report['conflicts']);
                throw new \RuntimeException('插件契约收集未通过');
            }
            if (is_dir($backup)) {
                SafeFs::removeTreeGuarded($backup, [$this->workDir]);
            }
            $journal->finish($id);

            return $this->report('ok', $app, $manifest->version, 'done', [], $shaOk, $signature['verified'], false);
        } catch (\Throwable $error) {
            $problems = array_merge($pending, ['操作中断：' . $error->getMessage()]);
            $this->undoPlace($id, $app, $pluginPath, $registered, $snapshot, $problems);

            return $this->fail($app, $manifest->version, $stage, $problems, $shaOk);
        }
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
        if (!KernelApiVersion::satisfies($manifest->kernelApiMin, $manifest->kernelApiMax)) {
            $problems[] = '插件要求 kernel_api ' . $manifest->kernelApiMin . '~' . $manifest->kernelApiMax
                . '，当前宿主 ' . KernelApiVersion::CURRENT;
        }
        if (!in_array($this->dbDriver, $manifest->databases, true)) {
            $problems[] = '插件不支持目标数据库 ' . $this->dbDriver . '（声明：' . implode(',', $manifest->databases) . '）';
        }
        $installed = $this->registry->installedVersions();
        foreach ($manifest->requires as $dep => $range) {
            $ends = explode(',', $range);
            $depMin = trim($ends[0]);
            $depMax = trim($ends[1] ?? '');
            $depVersion = $installed[$dep] ?? null;
            if ($depVersion === null) {
                $problems[] = '依赖插件未安装：' . $dep . '（要求 ' . $range . '）';
            } elseif (!KernelApiVersion::isSemver($depVersion)
                || KernelApiVersion::compare($depVersion, $depMin) < 0
                || KernelApiVersion::compare($depVersion, $depMax) > 0) {
                $problems[] = '依赖插件 ' . $dep . ' 版本 ' . $depVersion . ' 不在区间 ' . $range;
            }
        }

        return $problems;
    }

    /**
     * 安装/升级失败后的原地回滚：文件按 journal 恢复，账本按操作前快照写回，启停不变。
     * @param list<string> $problems
     */
    private function undoPlace(string $id, string $app, string $pluginPath, bool $registered, ?PluginSnapshot $snapshot, array &$problems): void
    {
        if ($this->journal()->rollback($id) === null) {
            $problems[] = 'journal 缺失，文件回滚未完成，需人工核查 ' . $pluginPath;
        }
        if (!$registered) {
            return;
        }
        if ($snapshot === null) {
            try {
                // 从未登记过的安装回滚记成 uninstalled，行保留与 keep 口径一致
                $this->registry->recordUninstall($app, false);
            } catch (\Throwable $error) {
                $problems[] = '账本回写失败：' . $error->getMessage();
            }

            return;
        }
        $this->revertRegistry($app, $snapshot, $problems);
    }

    /** @param list<string> $problems */
    private function revertRegistry(string $app, PluginSnapshot $snapshot, array &$problems): bool
    {
        try {
            $this->registry->restore($app, $snapshot);
            $restored = $this->registry->snapshot($app);
            if ($restored !== null && self::sameSnapshot($restored, $snapshot)) {
                return true;
            }
            $problems[] = PackageText::message('executor_registry_restore_verify_failed', ['app' => $app]);

            return false;
        } catch (\Throwable $error) {
            $problems[] = '账本回写失败：' . $error->getMessage();

            return false;
        }
    }

    private static function sameSnapshot(PluginSnapshot $left, PluginSnapshot $right): bool
    {
        return $left->name === $right->name
            && $left->version === $right->version
            && $left->manifestSha256 === $right->manifestSha256
            && $left->state === $right->state
            && $left->desiredState === $right->desiredState
            && $left->uninstallTime === $right->uninstallTime;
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
