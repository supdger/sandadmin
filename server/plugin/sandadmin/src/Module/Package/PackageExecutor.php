<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Package;

use Sandadmin\Contract\Build\ContractBuild;
use Sandadmin\Infra\BuildKind;
use Sandadmin\Infra\File\SafeFs;

/**
 * 离线包安装/升级/卸载执行器（CLI 通道）。顺序：构建闸 → Ed25519 验签
 * → 检查 zip → 安装闸 → journal → 解包暂存 → 落位 → 契约预检 → 迁移执行 → 记账本 → 契约收集。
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
        private readonly ?PluginDatabaseFacts $databaseFacts,
        private readonly string $buildManifest,
        ?PackageTrustStore $trustStore = null,
        private readonly ?PluginMigrationExecutor $migrationExecutor = null,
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

    /**
     * backup 路径先于 rename 写进 journal：进程死在挪文件前后，恢复都能
     * 按 backup 目录是否存在区分「账本未卸+文件该挪回去」与
     * 「账本已卸+文件待删」两种状态。
     * dataPolicy 只影响结果报告：删数据要连库，留给迁移执行器另行执行。
     *
     * @return array{result: string, app: ?string, version: ?string, stage: string, problems: list<string>, sha256_verified: bool, signature_verified: bool, data_removed: bool, error_code: ?string}
     */
    public function uninstall(string $app, string $dataPolicy = 'keep'): array
    {
        if ($this->isLocked()) {
            return $this->fail($app, null, 'gate', ['编译版或生产宿主不执行插件卸载'], false);
        }
        if (!in_array($dataPolicy, self::DATA_POLICIES, true)) {
            return $this->fail($app, null, 'gate', ['数据处理口径必须是 keep|export-delete|delete'], false);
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

        $journal = $this->journal();
        try {
            $id = $journal->begin('uninstall', $app, $dataPolicy, $pluginPath);
        } catch (\Throwable $error) {
            // journal 写不进时按失败报告返回，不把未捕获异常抛给调用方
            return $this->fail($app, $current, 'journal', ['操作中断：' . $error->getMessage()], false);
        }
        $backup = $this->workDir . '/backup-' . $app . '-' . $id;
        $unregistered = false;
        $stage = 'remove';
        $pending = [];
        try {
            $journal->setPaths($id, backup: $backup);
            // 跨根改名经 SafeFs：两端根内限定 + 拒软链，失败显式报错不降级复制
            SafeFs::moveGuarded($pluginPath, $backup, [$this->pluginDir], [$this->workDir]);
            $journal->mark($id, 'removed');
            $this->registry->recordUninstall($app, false);
            $unregistered = true;
            $journal->mark($id, 'unregistered');
            $stage = 'collect';
            $report = ContractBuild::collectPlugins($this->repoRoot);
            if ($report['result'] !== 'ok') {
                $pending = array_merge($report['problems'], $report['conflicts']);
                throw new \RuntimeException(PackageText::message('contract_collect_failed'));
            }
            SafeFs::removeTreeGuarded($backup, [$this->workDir]);
            $journal->mark($id, 'purged');
            $journal->finish($id);

            $problems = [];
            if ($dataPolicy !== 'keep') {
                $problems[] = '已按 ' . $dataPolicy . ' 选择数据处理，但删数据要连库，由迁移执行器另行执行，本次未动插件数据';
            }

            return $this->report('ok', $app, $current, 'done', $problems, false, false, false);
        } catch (\Throwable $error) {
            $problems = array_merge($pending, ['操作中断：' . $error->getMessage()]);
            $restored = true;
            if (is_dir($backup)) {
                try {
                    SafeFs::moveGuarded($backup, $pluginPath, [$this->workDir], [$this->pluginDir]);
                } catch (\Throwable) {
                    $restored = false;
                }
            }
            if (!$restored) {
                $problems[] = '插件目录未能恢复，需人工核查 ' . $pluginPath;
            }
            if ($unregistered) {
                $this->revertRegistry($app, $current, $pluginPath, $problems);
            }
            $journal->finish($id);

            return $this->fail($app, $current, $stage, $problems, false);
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
        $problems = [];
        if (is_file($this->repoRoot . '/contract/openapi.yaml')) {
            $report = ContractBuild::collectPlugins($this->repoRoot);
            if ($report['result'] !== 'ok') {
                $problems = array_merge($report['problems'], $report['conflicts']);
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
        $registered = false;
        $stage = 'extract';
        $pending = [];
        try {
            $this->ensurePluginDir();
            PackageArchive::unpack($zipFile, $seen['payload'], $staged, $manifest, [], $seen['entries']);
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
            $stage = 'collect';
            $precheck = ContractBuild::validatePlugins($this->repoRoot);
            if ($precheck['result'] !== 'ok') {
                $pending = array_merge($precheck['problems'], $precheck['conflicts']);
                throw new \RuntimeException(PackageText::message('contract_collect_failed'));
            }
            $stage = 'migrate';
            if ($manifest->migrations !== null && $this->migrationExecutor !== null) {
                $this->migrationExecutor->apply($manifest, $pluginPath);
                $journal->mark($id, 'migrated');
            }
            $stage = 'register';
            $digest = hash_file('sha256', $pluginPath . '/manifest.json');
            $this->registry->recordInstall($app, $app, $manifest->version, is_string($digest) ? $digest : '');
            $registered = true;
            $journal->mark($id, 'registered');
            $stage = 'collect';
            $report = ContractBuild::collectPlugins($this->repoRoot);
            if ($report['result'] !== 'ok') {
                $pending = array_merge($report['problems'], $report['conflicts']);
                throw new \RuntimeException(PackageText::message('contract_collect_failed'));
            }
            if (is_dir($backup)) {
                SafeFs::removeTreeGuarded($backup, [$this->workDir]);
            }
            $journal->finish($id);

            return $this->report('ok', $app, $manifest->version, 'done', [], $shaOk, $signature['verified'], false);
        } catch (\Throwable $error) {
            $problems = array_merge($pending, ['操作中断：' . $error->getMessage()]);
            $this->undoPlace($id, $app, $pluginPath, $registered, $current, $problems);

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
            } elseif ($current === $manifest->version) {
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
        if ($manifest->migrations !== null) {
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
                $current,
                $installedRequires,
            );
            if (!$compatibility['ok']) {
                $problems = array_merge($problems, $compatibility['problems']);
            }
        }

        return array_values(array_unique($problems));
    }

    /**
     * 安装/升级失败后的原地回滚：文件按 journal 恢复，账本回写原值。
     * @param list<string> $problems
     */
    private function undoPlace(string $id, string $app, string $pluginPath, bool $registered, ?string $current, array &$problems): void
    {
        if ($this->journal()->rollback($id) === null) {
            $problems[] = 'journal 缺失，文件回滚未完成，需人工核查 ' . $pluginPath;
        }
        if (!$registered) {
            return;
        }
        try {
            if ($current === null) {
                // 从未装过的安装回滚记回 uninstalled，行保留与 keep 口径一致
                $this->registry->recordUninstall($app, false);
            } else {
                $digest = is_file($pluginPath . '/manifest.json')
                    ? hash_file('sha256', $pluginPath . '/manifest.json')
                    : false;
                $this->registry->recordInstall($app, $app, $current, is_string($digest) ? $digest : '');
            }
        } catch (\Throwable $error) {
            $problems[] = '账本回写失败：' . $error->getMessage();
        }
    }

    /** @param list<string> $problems */
    private function revertRegistry(string $app, string $current, string $pluginPath, array &$problems): void
    {
        try {
            $digest = is_file($pluginPath . '/manifest.json')
                ? hash_file('sha256', $pluginPath . '/manifest.json')
                : false;
            $this->registry->recordInstall($app, $app, $current, is_string($digest) ? $digest : '');
        } catch (\Throwable $error) {
            $problems[] = '账本回写失败：' . $error->getMessage();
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
        return new PackageJournal($this->workDir, $this->pluginDir);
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
