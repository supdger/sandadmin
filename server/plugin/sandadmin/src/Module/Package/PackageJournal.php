<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Package;

use Sandadmin\Infra\File\SafeFs;

/**
 * 插件操作的失败恢复 journal：工作目录下一操作一 JSON，记步骤、路径、动作前账本快照，以及申请号、fence 与文件/迁移/装配回执。
 * committed（契约收集已通过）且没有 rollback 只向前清备份；其余先持久化 rollback 再把目录、
 * 账本、契约恢复到动作前同一代，任一步无法确认就保留 journal。
 * 有未确认残留（如 MySQL DDL 已隐式提交）的 journal 不自动动目录和账本，也不结案。
 *
 * @phpstan-type JournalEntry array{kind: string, app: string, data_policy: string, steps: list<string>, staged: ?string, backup: ?string, plugin: ?string, registry_snapshot: mixed, ledger_version: ?int, operation_id: mixed, directory_fingerprint: mixed, request_public_id: ?string, fence_token: ?int, release_id: ?string, previous_release_id: ?string, migration_boundary: mixed, migration_receipts: list<array<string, mixed>>, file_receipts: list<array<string, mixed>>, assembly_receipt: ?array<string, mixed>, unconfirmed_residue: list<string>, digest: ?string}
 * @phpstan-type JournalOutcome array{status: string, notes: list<string>, problems: list<string>, entry: ?JournalEntry}
 */
final class PackageJournal
{
    public function __construct(
        private readonly string $workDir,
        private readonly ?string $pluginDir = null,
        private readonly ?PluginRegistry $registry = null,
        private readonly ?\Closure $collectContracts = null,
        private readonly ?LifecycleLease $lease = null,
        private readonly ?\Closure $closeRequest = null,
    ) {
    }

    public function begin(string $kind, string $app, string $dataPolicy, string $plugin, ?PluginSnapshot $registrySnapshot = null): string
    {
        // 工作目录即登记根：创建/解析失败（含被同名文件占位）在这里抛出
        SafeFs::open($this->workDir);
        $id = $kind . '-' . bin2hex(random_bytes(6));
        $this->write($id, [
            'kind' => $kind,
            'app' => $app,
            'data_policy' => $dataPolicy,
            'steps' => [],
            'staged' => null,
            'backup' => null,
            'plugin' => $plugin,
            'registry_snapshot' => self::encodeSnapshot($registrySnapshot),
            'ledger_version' => null,
            'operation_id' => $id,
            'directory_fingerprint' => self::directoryFingerprint($plugin),
            'request_public_id' => null,
            'fence_token' => null,
            'release_id' => null,
            'previous_release_id' => null,
            'migration_boundary' => null,
            'migration_receipts' => [],
            'file_receipts' => [],
            'assembly_receipt' => null,
            'unconfirmed_residue' => [],
            'digest' => null,
        ]);

        return $id;
    }

    public function bindRequest(string $id, ?string $requestPublicId, ?int $fenceToken): void
    {
        $data = $this->require($id);
        $data['request_public_id'] = $requestPublicId;
        $data['fence_token'] = $fenceToken;
        $this->write($id, $data);
    }

    /** 每写一次账本就登记写后的代次；恢复据此确认账本仍属于本操作。 */
    public function recordLedger(string $id, int $stateVersion): void
    {
        $data = $this->require($id);
        $data['ledger_version'] = $stateVersion;
        $this->write($id, $data);
    }

    public function recordFileStep(string $id, string $action, string $path, string $status, ?string $sha256 = null): void
    {
        $data = $this->require($id);
        $data['file_receipts'][] = ['action' => $action, 'path' => $path, 'status' => $status, 'sha256' => $sha256];
        if ($status === 'unknown') {
            $data['unconfirmed_residue'][] = 'file:' . $action . ':' . $path;
        }
        $this->write($id, $data);
    }

    /** @param ?array{database: string, versions: list<string>} $boundary 迁移前该库已应用的版本；读不出为 null */
    public function recordBoundary(string $id, ?array $boundary): void
    {
        $data = $this->require($id);
        $data['migration_boundary'] = $boundary;
        $this->write($id, $data);
    }

    public function recordMigration(string $id, MigrationReceipt $receipt): void
    {
        $data = $this->require($id);
        $data['migration_receipts'][] = $receipt->toArray();
        if ($receipt->unconfirmedResidue) {
            $data['unconfirmed_residue'][] = 'migration:' . $receipt->namespace . ':' . $receipt->batchId;
        }
        $this->write($id, $data);
    }

    public function recordAssembly(string $id, AssemblyReceipt $receipt): void
    {
        $data = $this->require($id);
        $data['release_id'] = $receipt->releaseId;
        $data['previous_release_id'] = $receipt->previousReleaseId;
        $data['assembly_receipt'] = $receipt->toArray();
        $this->write($id, $data);
    }

    /** 登记无法自动核实的残留，此后恢复只报告、不改现场。 */
    public function markUnconfirmed(string $id, string $detail): void
    {
        $data = $this->require($id);
        if (!in_array($detail, $data['unconfirmed_residue'], true)) {
            $data['unconfirmed_residue'][] = $detail;
            $this->write($id, $data);
        }
    }

    /** @return ?JournalEntry 不存在或损坏返回 null */
    public function readEntry(string $id): ?array
    {
        return $this->read($id);
    }

    /** 步骤必须真落盘：journal 读不出时抛错，不许当作已记。 */
    public function mark(string $id, string $step): void
    {
        $data = $this->require($id);
        $data['steps'][] = $step;
        $this->write($id, $data);
    }

    /** 登记步骤与新清单摘要一次落盘；committed 后恢复启停要按这份摘要核对新版文件。 */
    public function markRegistered(string $id, string $digest): void
    {
        $data = $this->require($id);
        $data['digest'] = $digest;
        if (!in_array('registered', $data['steps'], true)) {
            $data['steps'][] = 'registered';
        }
        $this->write($id, $data);
    }

    /** @return JournalEntry */
    private function require(string $id): array
    {
        return $this->read($id) ?? throw new \RuntimeException(PackageText::message('journal_unreadable', ['file' => $this->fileOf($id)]));
    }

    /** journal 文件还在即操作未结案。 */
    public function isPending(string $id): bool
    {
        return is_file($this->fileOf($id));
    }

    /** @return list<string> 仍未结案的 journal id */
    public function pendingIds(): array
    {
        return array_map(
            static fn (string $file): string => basename($file, '.json'),
            glob($this->workDir . '/*.json') ?: [],
        );
    }

    /** 只收敛同名操作；读不出的日志不能证明属于别的插件，一并阻止后续写入。
     * @return list<string> 仍未结案的日志
     */
    public function settleApp(string $app): array
    {
        $pending = [];
        foreach ($this->pendingIds() as $id) {
            $data = $this->read($id);
            if ($data !== null && $data['app'] !== $app) {
                continue;
            }
            if ($data !== null && $data['kind'] === 'uninstall') {
                $this->rollback($id);
            }
            if ($this->isPending($id)) {
                $pending[] = $id;
            }
        }

        return $pending;
    }

    public function setPaths(string $id, ?string $staged = null, ?string $backup = null, ?string $plugin = null): void
    {
        $data = $this->read($id);
        if ($data === null) {
            return;
        }
        if ($staged !== null) {
            $data['staged'] = $staged;
        }
        if ($backup !== null) {
            $data['backup'] = $backup;
        }
        if ($plugin !== null) {
            $data['plugin'] = $plugin;
        }
        $this->write($id, $data);
    }

    public function finish(string $id): bool
    {
        $file = $this->fileOf($id);
        if (!is_file($file)) {
            return true;
        }
        try {
            SafeFs::open($this->workDir)->removeFile(basename($file));

            return true;
        } catch (\Throwable $error) {
            // 删不掉会在下次 recover 重放同一 journal，必须上报不能吞掉
            error_log('journal 清理失败 ' . $file . ' ' . $error::class . ': ' . $error->getMessage());

            return false;
        }
    }

    /**
     * 按 journal 记的已完成步骤回滚文件系统，返回恢复记录；
     * journal 不存在或解析不了返回 null。
     */
    public function rollback(string $id): ?string
    {
        $outcome = $this->rollbackDetailed($id);
        if ($outcome['entry'] === null) {
            return null;
        }

        return $outcome['notes'] === [] ? 'journal ' . $id . ' 无文件遗留' : implode('；', $outcome['notes']);
    }

    /**
     * rolled_back 表示已结案；retained 表示现场或归属暂时对不上、可再次恢复；
     * recovery_required 表示有未确认残留或日志清不掉；另有 missing 与 unparseable。
     *
     * @return JournalOutcome
     */
    public function rollbackDetailed(string $id): array
    {
        $data = $this->read($id);
        if ($data === null) {
            $missing = !$this->isPending($id);

            return [
                'status' => $missing ? 'missing' : 'unparseable',
                'notes' => [],
                'problems' => $missing ? [] : [PackageText::message('journal_unparseable', ['file' => $this->fileOf($id)])],
                'entry' => null,
            ];
        }
        if ($data['unconfirmed_residue'] !== []) {
            $problems = array_map(
                static fn (string $residue): string => PackageText::message('journal_residue_unconfirmed', ['residue' => $residue]),
                $data['unconfirmed_residue'],
            );
            $retained = PackageText::message('journal_retained', ['id' => $id]);

            return ['status' => 'recovery_required', 'notes' => [...$problems, $retained], 'problems' => [...$problems, $retained], 'entry' => $data];
        }
        $notes = [];
        if ($this->settle($id, $data, $notes)) {
            if ($this->finish($id)) {
                return ['status' => 'rolled_back', 'notes' => $notes, 'problems' => [], 'entry' => $data];
            }

            return ['status' => 'recovery_required', 'notes' => $notes, 'problems' => [PackageText::message('journal_not_closed')], 'entry' => $data];
        }
        $retained = PackageText::message('journal_retained', ['id' => $id]);
        $notes[] = $retained;

        return ['status' => 'retained', 'notes' => $notes, 'problems' => [$retained], 'entry' => $data];
    }

    /**
     * 返回 true 表示现场已收敛，可以结案。
     *
     * @param JournalEntry $data
     * @param list<string> $notes
     */
    private function settle(string $id, array $data, array &$notes): bool
    {
        // 离线清理没有开放恢复流程，日志是删表进度的唯一线索，只能留给人工
        if ($data['kind'] === 'purge_offline') {
            return false;
        }
        $staged = $data['staged'];
        $backup = $data['backup'];
        $plugin = $data['plugin'];
        if ($data['kind'] === 'uninstall' && !$this->uninstallIdentityMatches($id, $data, $notes)) {
            return false;
        }
        if (is_string($staged) && is_dir($staged)) {
            $this->removeGuarded($staged, [$this->workDir], $notes, '清掉暂存目录 ' . $staged);
        }
        $canFinish = true;
        if ($data['kind'] === 'uninstall') {
            $rollingBack = in_array('rollback', $data['steps'], true);
            $forwardCommitted = in_array('committed', $data['steps'], true);
            $legacyCanClose = $this->legacyLedgerMatches($data, true);
            if (!$forwardCommitted && !$rollingBack
                && in_array('unregistered', $data['steps'], true)
                && $this->authoritativeUninstalled($data['app'])) {
                // 旧版 journal 的 unregistered 表示账本卸载已落盘；账本现态确认后
                // 只能向前收口，不能把目录恢复成“已卸载但文件存在”的分裂态。
                $forwardCommitted = true;
            }
            if (in_array('purged', $data['steps'], true)) {
                // 卸载已收尾，无文件遗留
            } elseif (!$rollingBack && $forwardCommitted) {
                // 提交决定已落盘，只能向前收口：插件运行目录与备份都必须清完；
                // 旧版误恢复留下的目录不能再和 uninstalled 账本分裂共存。
                if (is_string($plugin) && is_dir($plugin)) {
                    $canFinish = $this->removeGuarded(
                        $plugin,
                        $this->pluginRoots($plugin),
                        $notes,
                        PackageText::message('journal_uninstalled_dir_purged', ['path' => $plugin]),
                    );
                }
                if ($canFinish && is_string($backup) && is_dir($backup)) {
                    $canFinish = $this->removeGuarded($backup, [$this->workDir], $notes, '清掉已卸载插件的遗留备份 ' . $backup);
                }
            } else {
                // 未提交一律回滚：方向先落盘，再恢复目录，最后按动作前快照幂等
                // 校准账本；快照相同则不写，失败保留下次恢复。
                if (!$rollingBack) {
                    try {
                        $this->mark($id, 'rollback');
                    } catch (\Throwable $error) {
                        $notes[] = PackageText::message('journal_rollback_mark_failed', ['message' => $error->getMessage()]);

                        return false;
                    }
                }
                $directoryReady = false;
                if (is_string($backup) && is_dir($backup) && is_string($plugin)) {
                    if (is_dir($plugin)) {
                        $directoryReady = true;
                    } else {
                        $directoryReady = self::ensureParent($plugin) && $this->moveGuarded($backup, $plugin, $notes);
                        if ($directoryReady) {
                            $notes[] = '恢复插件目录 ' . $plugin;
                        } else {
                            $notes[] = '无法恢复插件目录 ' . $plugin;
                        }
                    }
                } elseif (is_string($plugin) && is_dir($plugin)) {
                    $directoryReady = true;
                }
                $snapshot = self::decodeSnapshot($data['registry_snapshot'] ?? null);
                if ($directoryReady) {
                    if ($snapshot === null) {
                        if ($legacyCanClose) {
                            $notes[] = PackageText::message('journal_registry_authoritative_installed', ['app' => $data['app']]);
                        } else {
                            $notes[] = PackageText::message('journal_registry_snapshot_missing');
                            $canFinish = false;
                        }
                    } elseif (!$this->restoreRegistrySnapshot($data, $snapshot, $notes)) {
                        $canFinish = false;
                    }
                } else {
                    if ($snapshot !== null) {
                        $notes[] = PackageText::message('journal_registry_restore_deferred');
                    }
                    $canFinish = false;
                }
            }
        } else {
            $canFinish = $this->settlePackage($id, $data, $notes);
        }
        // 文件与账本已回到同一代后重新收集契约；收集失败留日志，下次恢复重试
        if ($canFinish && $this->collectContracts instanceof \Closure && $this->collectContracts->__invoke() !== true) {
            $notes[] = PackageText::message('journal_contract_collect_failed', ['app' => $data['app']]);
            $canFinish = false;
        }
        if ($canFinish && self::committedUpgrade($data)) {
            // 先核对新版再删备份：核对不过时备份是旧版唯一副本
            $canFinish = $this->closeUpgrade($data, $notes)
                && (!is_string($backup) || !is_dir($backup)
                    || $this->removeGuarded($backup, [$this->workDir], $notes, PackageText::message('journal_committed_backup_purged', ['path' => $backup])));
        }

        return $canFinish && $this->closeRequestOf($data, $notes);
    }

    /**
     * 原申请先于日志结案：两步之间中断时日志还在，下次恢复会再来一遍。
     *
     * @param JournalEntry $data
     * @param list<string> $notes
     */
    private function closeRequestOf(array $data, array &$notes): bool
    {
        if ($this->closeRequest === null || $data['request_public_id'] === null) {
            return true;
        }
        $committed = $data['kind'] === 'uninstall'
            ? $this->authoritativeUninstalled($data['app'])
            : in_array('committed', $data['steps'], true) && !in_array('rollback', $data['steps'], true);
        try {
            $this->closeRequest->__invoke($data['request_public_id'], $committed);

            return true;
        } catch (\Throwable $error) {
            $notes[] = PackageText::message('journal_not_closed') . ' ' . $error->getMessage();

            return false;
        }
    }

    /**
     * 安装/升级恢复。staged 已清；返回 false 表示现场无法确认，journal 保留。
     *
     * @param JournalEntry $data
     * @param list<string> $notes
     */
    private function settlePackage(string $id, array $data, array &$notes): bool
    {
        $steps = $data['steps'];
        $backup = $data['backup'];
        $plugin = $data['plugin'];
        if (!is_string($plugin)) {
            return true;
        }
        $hasBackup = is_string($backup) && is_dir($backup);
        if (in_array('committed', $steps, true) && !in_array('rollback', $steps, true)) {
            if (!is_dir($plugin)) {
                $notes[] = PackageText::message('journal_package_dir_unverified', ['path' => $plugin]);

                return false;
            }
            // 备份留到结案核验（closeUpgrade/账本对齐）通过后再清：
            // 先删备份再核验，核验失败时旧版唯一副本已经没了
            return true;
        }
        if (in_array('upgrade_unclaimed', $steps, true)) {
            // 开始升级的写入没有命中，账本与目录都不是本操作改的
            return true;
        }
        $snapshot = self::decodeSnapshot($data['registry_snapshot']);
        // 账本已属于别的操作时目录也属于它，先确认归属再动文件
        if (!$this->packageLedgerOwned($data, $snapshot)) {
            $notes[] = PackageText::message('journal_registry_generation_mismatch');

            return false;
        }
        if (!in_array('rollback', $steps, true)) {
            try {
                $this->mark($id, 'rollback');
            } catch (\Throwable $error) {
                $notes[] = PackageText::message('journal_rollback_mark_failed', ['message' => $error->getMessage()]);

                return false;
            }
        }
        if ($data['kind'] === 'install') {
            // 落位改名与步骤落盘之间中断：暂存已消失即目录是本次放入的
            $staged = $data['staged'];
            $placed = in_array('placed', $steps, true)
                || (in_array('staged', $steps, true) && is_string($staged) && !is_dir($staged));
            if ($placed && is_dir($plugin)
                && !$this->removeGuarded($plugin, $this->pluginRoots($plugin), $notes, PackageText::message('journal_unfinished_dir_removed', ['path' => $plugin]))) {
                return false;
            }
        } elseif ($hasBackup) {
            // 备份还在，目标目录只可能是新代
            if (is_dir($plugin) && !$this->removeGuarded($plugin, $this->pluginRoots($plugin), $notes, PackageText::message('journal_unfinished_dir_removed', ['path' => $plugin]))) {
                return false;
            }
            if (!self::ensureParent($plugin) || !$this->moveGuarded($backup, $plugin, $notes)) {
                $notes[] = '无法恢复旧版插件目录 ' . $plugin;

                return false;
            }
            $notes[] = '恢复旧版插件目录 ' . $plugin;
        } else {
            // 没有备份时只有目录仍是动作前代次才可继续，绝不删除唯一可运行的目录
            $manifest = self::directoryFingerprint($plugin)['manifest_sha256'] ?? null;
            $untouched = !in_array('backup', $steps, true) && !in_array('placed', $steps, true) && is_dir($plugin);
            if (!$untouched && ($snapshot === null || $manifest !== $snapshot->manifestSha256)) {
                $notes[] = PackageText::message('journal_package_dir_unverified', ['path' => $plugin]);

                return false;
            }
        }

        return $this->revertPackageLedger($data, $snapshot, $notes);
    }

    /** @param JournalEntry $data */
    private function packageLedgerOwned(array $data, ?PluginSnapshot $snapshot): bool
    {
        if ($this->registry === null) {
            return true;
        }
        $read = $this->readRegistrySnapshot($data['app']);
        $current = $read['snapshot'];
        if (!$read['known']) {
            return false;
        }
        if ($snapshot !== null) {
            return $current !== null
                && (self::sameSnapshot($current, $snapshot) || self::ownsLedger($data, $snapshot, $current));
        }
        // 没有动作前快照时只有登记过写后代次的日志才能核对，旧日志沿用原有判断
        if ($current === null || $current->state === 'uninstalled' || $data['ledger_version'] === null || $current->stateVersion === null) {
            return true;
        }

        return in_array($current->stateVersion - $data['ledger_version'], [0, 1], true);
    }

    /** @param JournalEntry $data */
    private static function committedUpgrade(array $data): bool
    {
        return $data['kind'] === 'upgrade'
            && in_array('committed', $data['steps'], true)
            && !in_array('rollback', $data['steps'], true);
    }

    /**
     * committed 升级只允许向前结案：新版文件、登记版本与清单摘要先对齐，
     * 再把 upgrading 按动作前快照恢复；对不上的现场保持阻断。
     *
     * @param JournalEntry $data
     * @param list<string> $notes
     */
    private function closeUpgrade(array $data, array &$notes): bool
    {
        if ($this->registry === null) {
            $notes[] = PackageText::message('journal_registry_restore_missing', ['app' => $data['app']]);

            return false;
        }
        $app = $data['app'];
        try {
            $current = $this->registry->snapshot($app);
        } catch (\Throwable $error) {
            $notes[] = PackageText::message('journal_registry_restore_failed', ['app' => $app, 'message' => $error->getMessage()]);

            return false;
        }
        if ($current === null) {
            $notes[] = PackageText::message('journal_registry_row_missing', ['app' => $app]);

            return false;
        }
        if ($data['digest'] === null && $current->state !== 'upgrading') {
            return true;
        }
        $snapshot = self::decodeSnapshot($data['registry_snapshot'] ?? null);
        if ($snapshot === null) {
            $notes[] = PackageText::message('journal_registry_snapshot_missing');

            return false;
        }
        $digest = $data['digest'];
        $plugin = $data['plugin'];
        $raw = is_string($plugin) && is_file($plugin . '/manifest.json') ? file_get_contents($plugin . '/manifest.json') : false;
        if (!is_string($digest) || $digest === '' || !is_string($raw) || hash('sha256', $raw) !== $digest) {
            $notes[] = PackageText::message('journal_upgrade_close_unverified', ['app' => $app]);

            return false;
        }
        $parsed = PluginPackageManifest::parse($raw);
        $manifest = $parsed['manifest'] ?? null;
        if (!$manifest instanceof PluginPackageManifest || $manifest->app !== $app) {
            $notes[] = PackageText::message('journal_upgrade_close_unverified', ['app' => $app]);

            return false;
        }
        try {
            $this->registry->finishUpgrade($app, $snapshot, $manifest->version, $digest);
            $notes[] = PackageText::message('journal_registry_restored', ['app' => $app]);
        } catch (\Throwable $error) {
            $notes[] = PackageText::message('journal_registry_restore_failed', ['app' => $app, 'message' => $error->getMessage()]);

            return false;
        }

        return true;
    }

    /**
     * 账本可能已写而步骤尚未落盘，一律以账本现态对照动作前快照。
     *
     * @param JournalEntry $data
     * @param list<string> $notes
     */
    private function revertPackageLedger(array $data, ?PluginSnapshot $snapshot, array &$notes): bool
    {
        $app = $data['app'];
        $registered = in_array('registered', $data['steps'], true);
        if ($this->registry === null) {
            if ($registered) {
                $notes[] = PackageText::message('journal_registry_restore_missing', ['app' => $app]);
            }

            return !$registered;
        }
        try {
            $current = $this->registry->snapshot($app);
            if ($snapshot === null) {
                if ($data['kind'] !== 'install') {
                    if ($registered) {
                        $notes[] = PackageText::message('journal_registry_snapshot_missing');
                    }

                    return !$registered;
                }
                if ($current !== null && $current->state !== 'uninstalled') {
                    // 从未登记过的安装回滚记成 uninstalled，行保留与 keep 口径一致
                    if ($this->registry instanceof LifecycleRegistry) {
                        $this->registry->recordUninstall($app, false, $this->lease);
                    } else {
                        $this->registry->recordUninstall($app, false);
                    }
                }

                return true;
            }
            if ($current !== null && self::sameSnapshot($current, $snapshot)) {
                return true;
            }
            if ($current === null || !self::ownsLedger($data, $snapshot, $current)) {
                $notes[] = PackageText::message('journal_registry_generation_mismatch');

                return false;
            }
            $this->restoreLedger($this->registry, $app, $snapshot, $current->stateVersion);
            $restored = $this->registry->snapshot($app);
            if ($restored !== null && self::sameSnapshot($restored, $snapshot)) {
                $notes[] = PackageText::message('journal_registry_restored', ['app' => $app]);

                return true;
            }
            $notes[] = PackageText::message('journal_registry_restore_failed', [
                'app' => $app,
                'message' => PackageText::message('journal_registry_restore_mismatch'),
            ]);
        } catch (\Throwable $error) {
            $notes[] = PackageText::message('journal_registry_restore_failed', ['app' => $app, 'message' => $error->getMessage()]);
        }

        return false;
    }

    /**
     * 写账本与登记代次之间中断：准备步骤已落盘，
     * 且现态恰好是动作前快照只做过一次「开始升级」的结果，才算本次写入。
     *
     * @param list<string> $steps
     */
    private static function ownsPreparedUpgrade(array $steps, PluginSnapshot $snapshot, PluginSnapshot $current): bool
    {
        return in_array('upgrade_prepared', $steps, true)
            && !in_array('upgrade_unclaimed', $steps, true)
            && $snapshot->stateVersion !== null
            && $current->stateVersion === $snapshot->stateVersion + 1
            && $current->version === $snapshot->version
            && $current->manifestSha256 === $snapshot->manifestSha256
            && $current->desiredState === $snapshot->desiredState
            && $current->resumeState === ($snapshot->state === 'disabled' ? 'disabled' : 'enabled');
    }

    /**
     * 扫工作目录里未完结的 journal 逐个回滚，返回每条的恢复记录。
     *
     * @return list<string>
     */
    public function recoverPending(): array
    {
        $notes = [];
        foreach ($this->pendingIds() as $id) {
            $notes[] = $this->rollback($id)
                ?? PackageText::message('journal_unparseable', ['file' => $this->fileOf($id)]);
        }

        return $notes;
    }

    /** @return array{name: string, version: string, manifest_sha256: string, state: string, desired_state: string, uninstall_time: string|null, state_version: ?int, resume_state: ?string, record: array<string, mixed>|null}|null */
    private static function encodeSnapshot(?PluginSnapshot $snapshot): ?array
    {
        if ($snapshot === null) {
            return null;
        }

        return [
            'name' => $snapshot->name,
            'version' => $snapshot->version,
            'manifest_sha256' => $snapshot->manifestSha256,
            'state' => $snapshot->state,
            'desired_state' => $snapshot->desiredState,
            'uninstall_time' => $snapshot->uninstallTime,
            'state_version' => $snapshot->stateVersion,
            'resume_state' => $snapshot->resumeState,
            'record' => $snapshot->record?->toArray(),
        ];
    }

    private static function decodeSnapshot(mixed $data): ?PluginSnapshot
    {
        if (!is_array($data)) {
            return null;
        }
        foreach (['name', 'version', 'manifest_sha256', 'state', 'desired_state'] as $key) {
            if (!is_string($data[$key] ?? null)) {
                return null;
            }
        }
        $uninstallTime = $data['uninstall_time'] ?? null;
        if ($uninstallTime !== null && !is_string($uninstallTime)) {
            return null;
        }
        $resumeState = $data['resume_state'] ?? null;
        if ($resumeState !== null && !is_string($resumeState)) {
            return null;
        }

        $record = self::receipts([$data['record'] ?? null])[0] ?? null;

        return new PluginSnapshot(
            $data['name'],
            $data['version'],
            $data['manifest_sha256'],
            $data['state'],
            $data['desired_state'],
            $uninstallTime,
            is_int($data['state_version'] ?? null) ? $data['state_version'] : null,
            $resumeState,
            is_string($record['code'] ?? null) ? PluginRecord::fromArray($record['code'], $record) : null,
        );
    }

    /** @return ?array{device: int, inode: int, manifest_sha256: ?string} */
    private static function directoryFingerprint(string $path): ?array
    {
        clearstatcache(true, $path);
        if (!is_dir($path) || is_link($path)) {
            return null;
        }
        $stat = lstat($path);
        if ($stat === false || ($stat['mode'] & 0170000) !== 0040000) {
            return null;
        }
        $manifest = $path . '/manifest.json';
        $digest = is_file($manifest) && !is_link($manifest) ? hash_file('sha256', $manifest) : false;

        return ['device' => $stat['dev'], 'inode' => $stat['ino'], 'manifest_sha256' => is_string($digest) ? $digest : null];
    }

    /**
     * 路径与包版本都不是安装代次：同一个包可以重新安装到同一路径。
     * 账本代次与原目录身份必须同时匹配，才允许旧操作碰运行目录或账本。
     * @param JournalEntry $data
     * @param list<string> $notes
     */
    private function uninstallIdentityMatches(string $id, array $data, array &$notes): bool
    {
        $fingerprint = self::decodeFingerprint($data['directory_fingerprint']);
        $snapshot = self::decodeSnapshot($data['registry_snapshot']);
        $read = $this->readRegistrySnapshot($data['app']);
        $current = $read['snapshot'];
        $rollingBack = in_array('rollback', $data['steps'], true);
        $committed = in_array('committed', $data['steps'], true) && !$rollingBack;
        $bound = $data['operation_id'] === $id && $fingerprint !== null;
        if (!$bound && ($data['operation_id'] !== null || $data['directory_fingerprint'] !== null)) {
            $notes[] = PackageText::message('journal_uninstall_identity_invalid');

            return false;
        }
        if ($bound) {
            foreach (['plugin', 'backup'] as $key) {
                $path = $data[$key];
                $actual = is_string($path) ? self::directoryFingerprint($path) : null;
                $partiallyPurgedBackup = $key === 'backup' && is_array($actual)
                    && $committed && $path === $this->workDir . '/backup-' . $data['app'] . '-' . $id
                    && $actual['device'] === $fingerprint['device'] && $actual['inode'] === $fingerprint['inode']
                    && $actual['manifest_sha256'] === null;
                if (is_string($path) && (is_dir($path) || is_link($path))
                    && $actual !== $fingerprint && !$partiallyPurgedBackup) {
                    $notes[] = PackageText::message('journal_uninstall_dir_generation_mismatch');

                    return false;
                }
            }
            if ($this->registry === null) {
                return true;
            }
            if ($read['known'] && $snapshot !== null && $current !== null
                && $snapshot->stateVersion !== null && $current->stateVersion !== null
                && $current->version === $snapshot->version && $current->manifestSha256 === $snapshot->manifestSha256) {
                // 账本代次必须是本次卸载写下的；提交决定不能覆盖仍已安装的账本。
                if (self::ownsLedger($data, $snapshot, $current)
                    && in_array($current->state, self::uninstallStates($data, $committed), true)) {
                    return true;
                }
                if (!$committed && self::sameSnapshot($current, $snapshot)) {
                    if ($current->stateVersion === $snapshot->stateVersion) {
                        return true;
                    }
                    // 上轮已恢复账本却尚未删日志，只校验原目录后幂等结案，不写旧快照。
                    if ($rollingBack && is_string($data['plugin'])
                        && self::directoryFingerprint($data['plugin']) === $fingerprint) {
                        return true;
                    }
                }
            }
        } elseif ($this->registry === null) {
            // 无账本的旧调用可恢复缺失目录，不能凭旧 committed 删除现有目录。
            if (!$committed || (!is_dir($data['plugin'] ?? '') && !is_link($data['plugin'] ?? ''))) {
                return true;
            }
        } elseif ($this->legacyLedgerMatches($data, true)) {
            // 老版本死在挪走目录之后、卸载落账之前：账本仍是稳定已装态，
            // 备份与缺失目标能对上时按旧语义恢复目录并结案。
            return true;
        } elseif ($read['known'] && $current !== null && $current->state === 'uninstalled'
            && !is_dir($data['plugin'] ?? '') && !is_link($data['plugin'] ?? '')
            && !$rollingBack && ($committed || in_array('unregistered', $data['steps'], true))) {
            // 无身份的旧版已提交日志只可清隔离备份，不能删除现有运行目录。
            return true;
        }
        $notes[] = PackageText::message('journal_uninstall_generation_unverified');

        return false;
    }

    /**
     * 旧版无代次日志只有一个可安全识别的断面：备份还在、目标目录缺失、
     * 账本仍停在稳定已装态，且日志尚未走到 unregistered/committed/rollback。$requireMovedBackup
     * 恢复前核对现场；恢复过程中 backup 已被挪走，不能再按目录现状重算。
     *
     * @param JournalEntry $data
     */
    private function legacyLedgerMatches(array $data, bool $requireMovedBackup): bool
    {
        if ($this->registry === null || $data['operation_id'] !== null || $data['directory_fingerprint'] !== null) {
            return false;
        }
        if (in_array('committed', $data['steps'], true) || in_array('rollback', $data['steps'], true)
            || in_array('unregistered', $data['steps'], true)) {
            return false;
        }
        $backup = $data['backup'];
        $plugin = $data['plugin'];
        if (!is_string($backup) || !is_string($plugin)) {
            return false;
        }
        if ($requireMovedBackup && (!is_dir($backup) || is_dir($plugin) || is_link($plugin))) {
            return false;
        }
        $read = $this->readRegistrySnapshot($data['app']);
        $current = $read['snapshot'];

        return $read['known'] && $current !== null
            && in_array($current->state, ['installed', 'disabled', 'enabled'], true);
    }

    /** @return ?array{device: int, inode: int, manifest_sha256: ?string} */
    private static function decodeFingerprint(mixed $data): ?array
    {
        if (!is_array($data) || !is_int($data['device'] ?? null) || !is_int($data['inode'] ?? null)) {
            return null;
        }
        $digest = $data['manifest_sha256'] ?? null;
        if ($digest !== null && !is_string($digest)) {
            return null;
        }

        return ['device' => $data['device'], 'inode' => $data['inode'], 'manifest_sha256' => $digest];
    }

    /** 当前账本明确处于已卸载或无登记行时，旧版 unregistered 才允许向前收口。 */
    private function authoritativeUninstalled(string $app): bool
    {
        $read = $this->readRegistrySnapshot($app);

        return $read['known'] && ($read['snapshot'] === null || $read['snapshot']->state === 'uninstalled');
    }

    /** @return array{known: bool, snapshot: ?PluginSnapshot} */
    private function readRegistrySnapshot(string $app): array
    {
        if ($this->registry === null) {
            return ['known' => false, 'snapshot' => null];
        }
        try {
            return ['known' => true, 'snapshot' => $this->registry->snapshot($app)];
        } catch (\Throwable) {
            return ['known' => false, 'snapshot' => null];
        }
    }

    /**
     * 账本现态是否为本操作写下的一代。写账本与登记代次之间中断时，账本最多领先登记值一代；
     * 没有登记过代次的日志只承认动作前快照之后的那一次写入。
     *
     * @param JournalEntry $data
     */
    private static function ownsLedger(array $data, PluginSnapshot $snapshot, PluginSnapshot $current): bool
    {
        if ($snapshot->stateVersion === null || $current->stateVersion === null || $current->stateVersion <= $snapshot->stateVersion) {
            return false;
        }
        // 没有本次写入的证据却看到 upgrading，多半是别的操作占有，不能拿旧快照覆盖
        if ($data['kind'] === 'upgrade' && $current->state === 'upgrading' && $data['ledger_version'] === null
            && !self::ownsPreparedUpgrade($data['steps'], $snapshot, $current)) {
            return false;
        }

        return in_array($current->stateVersion - ($data['ledger_version'] ?? $snapshot->stateVersion), [0, 1], true);
    }

    /**
     * 卸载途中账本可能停留的状态；经过渡态逐步落账的操作都带 fence。
     *
     * @param JournalEntry $data
     * @return list<string>
     */
    private static function uninstallStates(array $data, bool $committed): array
    {
        return $committed || $data['fence_token'] === null ? ['uninstalled'] : ['uninstalled', 'uninstalling', 'disabled'];
    }

    private function restoreLedger(PluginRegistry $registry, string $app, PluginSnapshot $snapshot, ?int $expected): void
    {
        if ($registry instanceof LifecycleRegistry) {
            $registry->restore($app, $snapshot, $expected, $this->lease);
        } else {
            $registry->restore($app, $snapshot, $expected);
        }
    }

    /**
     * @param JournalEntry $data
     * @param list<string> $notes
     */
    private function restoreRegistrySnapshot(array $data, PluginSnapshot $snapshot, array &$notes): bool
    {
        $app = $data['app'];
        if ($this->registry === null) {
            $notes[] = PackageText::message('journal_registry_restore_missing', ['app' => $app]);

            return false;
        }
        try {
            $current = $this->registry->snapshot($app);
            if ($current === null) {
                $notes[] = PackageText::message('journal_registry_row_missing', ['app' => $app]);

                return false;
            }
            if (!self::sameSnapshot($current, $snapshot)) {
                if (!self::ownsLedger($data, $snapshot, $current)
                    || !in_array($current->state, self::uninstallStates($data, false), true) || $current->version !== $snapshot->version
                    || $current->manifestSha256 !== $snapshot->manifestSha256) {
                    $notes[] = PackageText::message('journal_registry_generation_mismatch');

                    return false;
                }
                $this->restoreLedger($this->registry, $app, $snapshot, $current->stateVersion);
                $restored = $this->registry->snapshot($app);
                if ($restored === null || !self::sameSnapshot($restored, $snapshot)) {
                    $notes[] = PackageText::message('journal_registry_restore_failed', [
                        'app' => $app,
                        'message' => PackageText::message('journal_registry_restore_mismatch'),
                    ]);

                    return false;
                }
                $notes[] = PackageText::message('journal_registry_restored', ['app' => $app]);
            }

            return true;
        } catch (\Throwable $error) {
            $notes[] = PackageText::message('journal_registry_restore_failed', ['app' => $app, 'message' => $error->getMessage()]);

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
            && $left->uninstallTime === $right->uninstallTime
            && $left->resumeState === $right->resumeState;
    }

    /**
     * 删除一律经 SafeFs 收口：lstat 不跟随符号链接，目标必须落在登记根内；
     * 清理失败记进恢复笔记上报，不吞掉。
     *
     * @param list<string> $notes
     * @param list<string> $roots
     */
    private function removeGuarded(string $path, array $roots, array &$notes, string $doneNote): bool
    {
        try {
            SafeFs::removeTreeGuarded($path, $roots);
            $notes[] = $doneNote;

            return true;
        } catch (\Throwable $error) {
            $notes[] = '清理失败需人工核查 ' . $path . '：' . $error->getMessage();

            return false;
        }
    }

    /**
     * 恢复挪回一律经 SafeFs 跨根改名：两端根内限定 + 拒符号链接，
     * 失败记笔记返回 false，不静默降级复制。
     *
     * @param list<string> $notes
     */
    private function moveGuarded(string $from, string $to, array &$notes): bool
    {
        try {
            SafeFs::moveGuarded($from, $to, [$this->workDir], $this->pluginRoots($to));

            return true;
        } catch (\Throwable $error) {
            $notes[] = '改名失败 ' . $from . ' → ' . $to . '：' . $error->getMessage();

            return false;
        }
    }

    /**
     * 插件侧登记根：构造时给了 pluginDir 就用它；没给（旧式调用）退化为
     * 目标父目录——根内限定弱化但 lstat 拒软链与失败上报仍然生效。
     *
     * @return list<string>
     */
    private function pluginRoots(string $plugin): array
    {
        return [$this->pluginDir ?? dirname($plugin)];
    }

    private static function ensureParent(string $dir): bool
    {
        $parent = dirname($dir);
        if (is_dir($parent)) {
            return true;
        }
        if (!mkdir($parent, 0755, true) && !is_dir($parent)) {
            return false;
        }
        chmod($parent, 0755);

        return true;
    }

    private function fileOf(string $id): string
    {
        return $this->workDir . '/' . $id . '.json';
    }

    /** @return ?JournalEntry */
    private function read(string $id): ?array
    {
        $file = $this->fileOf($id);
        if (!is_file($file)) {
            return null;
        }
        $raw = file_get_contents($file);
        $data = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($data) || !is_string($data['kind'] ?? null) || !is_array($data['steps'] ?? null)) {
            return null;
        }
        $steps = [];
        foreach ($data['steps'] as $step) {
            if (is_string($step)) {
                $steps[] = $step;
            }
        }
        // 带迁移基线的旧日志说明库结构可能已前进，1.0 没有前滚流程，只能当读不出留给人工
        if (isset($data['baseline']) || isset($data['target']) || ($data['migration'] ?? false) === true
            || in_array('migrated', $steps, true)) {
            return null;
        }

        return [
            'kind' => $data['kind'],
            'app' => is_string($data['app'] ?? null) ? $data['app'] : '',
            'data_policy' => is_string($data['data_policy'] ?? null) ? $data['data_policy'] : 'keep',
            'steps' => $steps,
            'staged' => is_string($data['staged'] ?? null) ? $data['staged'] : null,
            'backup' => is_string($data['backup'] ?? null) ? $data['backup'] : null,
            'plugin' => is_string($data['plugin'] ?? null) ? $data['plugin'] : null,
            'registry_snapshot' => $data['registry_snapshot'] ?? null,
            'ledger_version' => is_int($data['ledger_version'] ?? null) ? $data['ledger_version'] : null,
            'operation_id' => $data['operation_id'] ?? null,
            'directory_fingerprint' => $data['directory_fingerprint'] ?? null,
            'request_public_id' => is_string($data['request_public_id'] ?? null) ? $data['request_public_id'] : null,
            'fence_token' => is_int($data['fence_token'] ?? null) ? $data['fence_token'] : null,
            'release_id' => is_string($data['release_id'] ?? null) ? $data['release_id'] : null,
            'previous_release_id' => is_string($data['previous_release_id'] ?? null) ? $data['previous_release_id'] : null,
            'migration_boundary' => $data['migration_boundary'] ?? null,
            'migration_receipts' => self::receipts($data['migration_receipts'] ?? null),
            'file_receipts' => self::receipts($data['file_receipts'] ?? null),
            'assembly_receipt' => self::receipts([$data['assembly_receipt'] ?? null])[0] ?? null,
            'unconfirmed_residue' => array_values(array_filter(
                is_array($data['unconfirmed_residue'] ?? null) ? $data['unconfirmed_residue'] : [],
                static fn (mixed $item): bool => is_string($item) && $item !== '',
            )),
            'digest' => is_string($data['digest'] ?? null) ? $data['digest'] : null,
        ];
    }

    /** @return list<array<string, mixed>> */
    private static function receipts(mixed $raw): array
    {
        $receipts = [];
        foreach (is_array($raw) ? $raw : [] as $row) {
            if (!is_array($row)) {
                continue;
            }
            $receipt = [];
            foreach ($row as $key => $value) {
                $receipt[(string) $key] = $value;
            }
            $receipts[] = $receipt;
        }

        return $receipts;
    }

    /** @param JournalEntry $data */
    private function write(string $id, array $data): void
    {
        $json = json_encode($data, JSON_UNESCAPED_SLASHES);
        if (!is_string($json)) {
            throw new \RuntimeException('无法编码 journal：' . $this->fileOf($id));
        }
        // 原子写：先落同目录临时文件再 rename，进程中断不留半个 JSON
        SafeFs::open($this->workDir)->writeBytes(basename($this->fileOf($id)), $json, 0600);
    }
}
