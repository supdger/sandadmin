<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Package;

use Sandadmin\Infra\File\SafeFs;

/**
 * 插件操作的失败恢复 journal：工作目录下一操作一 JSON，记 kind、app、步骤、路径与动作前账本快照；
 * 带迁移的安装/升级另记新清单摘要、物理目标摘要与迁移前账本版本，供执行器按数据库事实决定回滚还是前滚。
 * committed（契约收集已通过）且没有 rollback 只向前清备份；其余先持久化 rollback 再把目录、
 * 账本、契约恢复到动作前同一代，任一步无法确认就保留 journal。
 *
 * @phpstan-type JournalEntry array{kind: string, app: string, data_policy: string, steps: list<string>, staged: ?string, backup: ?string, plugin: ?string, registry_snapshot: mixed, operation_id: mixed, directory_fingerprint: mixed, digest: ?string, baseline: ?list<string>, target: ?string, migration: bool, materials: array<string, string>, required_versions: ?list<string>}
 * @phpstan-type PendingMigration array{app: string, digest: string, baseline: list<string>, target: ?string, backup: ?string, committed: bool, apply_started: bool, apply_untouched: bool, materials: array<string, string>, required_versions: ?list<string>}
 */
final class PackageJournal
{
    public function __construct(
        private readonly string $workDir,
        private readonly ?string $pluginDir = null,
        private readonly ?PluginRegistry $registry = null,
        private readonly ?\Closure $collectContracts = null,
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
            'operation_id' => $id,
            'directory_fingerprint' => self::directoryFingerprint($plugin),
            'digest' => null,
            'baseline' => null,
            'target' => null,
            'migration' => false,
            'materials' => [],
            'required_versions' => null,
        ]);

        return $id;
    }

    /** 步骤必须真落盘：journal 读不出时抛错，不许当作已记。 */
    public function mark(string $id, string $step): void
    {
        $data = $this->read($id);
        if ($data === null) {
            throw new \RuntimeException(PackageText::message('journal_unreadable', ['file' => $this->fileOf($id)]));
        }
        $data['steps'][] = $step;
        $this->write($id, $data);
    }

    /**
     * 迁移开跑前落盘：有 baseline 即代表库可能已被本次操作改动。
     *
     * @param list<string> $baseline
     * @param array<string, string> $materials 验包后的迁移文件（相对路径 => base64）
     * @param ?list<string> $requiredVersions 当前方言结案必须存在的迁移版本
     */
    public function markMigrating(string $id, string $digest, array $baseline, string $target, array $materials = [], ?array $requiredVersions = null): void
    {
        $data = $this->read($id);
        if ($data === null) {
            throw new \RuntimeException(PackageText::message('journal_unreadable', ['file' => $this->fileOf($id)]));
        }
        $data['digest'] = $digest;
        $data['baseline'] = $baseline;
        $data['target'] = $target;
        $data['migration'] = true;
        if ($materials !== []) {
            $data['materials'] = $materials;
        }
        if ($requiredVersions !== null) {
            $data['required_versions'] = $requiredVersions;
        }
        $this->write($id, $data);
    }

    /** 登记步骤与新清单摘要一次落盘；committed 后恢复启停要按这份摘要核对新版文件。 */
    public function markRegistered(string $id, string $digest): void
    {
        $data = $this->read($id);
        if ($data === null) {
            throw new \RuntimeException(PackageText::message('journal_unreadable', ['file' => $this->fileOf($id)]));
        }
        $data['digest'] = $digest;
        if (!in_array('registered', $data['steps'], true)) {
            $data['steps'][] = 'registered';
        }
        $this->write($id, $data);
    }

    /**
     * 迁移开跑后，即使已经写入 rollback 或 committed，重试时仍要确认原库再动文件。
     *
     * @return ?PendingMigration
     */
    public function pendingMigration(string $id): ?array
    {
        $data = $this->read($id);
        if ($data === null || $data['baseline'] === null) {
            return null;
        }

        return [
            'app' => $data['app'],
            'digest' => $data['digest'] ?? '',
            'baseline' => $data['baseline'],
            'target' => $data['target'],
            'backup' => $data['backup'],
            'committed' => in_array('committed', $data['steps'], true),
            'apply_started' => in_array('migration_invoked', $data['steps'], true),
            'apply_untouched' => in_array('migration_untouched', $data['steps'], true),
            'materials' => $data['materials'],
            'required_versions' => $data['required_versions'],
        ];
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

    public function finish(string $id): void
    {
        $file = $this->fileOf($id);
        if (!is_file($file)) {
            return;
        }
        try {
            SafeFs::open($this->workDir)->removeFile(basename($file));
        } catch (\Throwable $error) {
            // 删不掉会在下次 recover 重放同一 journal，必须上报不能吞掉
            error_log('journal 清理失败 ' . $file . ' ' . $error::class . ': ' . $error->getMessage());
        }
    }

    /**
     * 按 journal 记的已完成步骤回滚文件系统，返回恢复记录；
     * journal 不存在或解析不了返回 null。
     */
    public function rollback(string $id, ?string $verifiedTarget = null): ?string
    {
        $data = $this->read($id);
        if ($data === null) {
            return null;
        }
        if ($data['baseline'] !== null && ($verifiedTarget === null || $verifiedTarget !== $data['target'])) {
            return PackageText::message('operation_target_unverified', ['app' => $data['app']]);
        }
        $notes = [];
        $staged = $data['staged'];
        $backup = $data['backup'];
        $plugin = $data['plugin'];
        if ($data['kind'] === 'uninstall'
            && !$this->uninstallIdentityMatches($id, $data, $notes)) {
            $notes[] = PackageText::message('journal_retained', ['id' => $id]);

            return implode('；', $notes);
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
                        return PackageText::message('journal_rollback_mark_failed', ['message' => $error->getMessage()])
                            . '；' . PackageText::message('journal_retained', ['id' => $id]);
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
                    } elseif (!$this->restoreRegistrySnapshot($data['app'], $snapshot, $notes)) {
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
            // 文件与账本已回到同一代后重新收集契约；收集失败留日志，下次恢复重试
            if ($canFinish && $this->collectContracts instanceof \Closure && $this->collectContracts->__invoke() !== true) {
                $notes[] = PackageText::message('journal_contract_collect_failed', ['app' => $data['app']]);
                $canFinish = false;
            }
            if ($canFinish && self::committedUpgrade($data) && !$this->closeUpgrade($data, $notes)) {
                $canFinish = false;
            }
            if ($canFinish && self::committedUpgrade($data)) {
                $backup = $data['backup'];
                if (is_string($backup) && is_dir($backup)
                    && !$this->removeGuarded($backup, [$this->workDir], $notes, PackageText::message('journal_committed_backup_purged', ['path' => $backup]))) {
                    $canFinish = false;
                }
            }
        }
        if ($canFinish) {
            $this->finish($id);
        } else {
            $notes[] = PackageText::message('journal_retained', ['id' => $id]);
        }

        return $notes === [] ? 'journal ' . $id . ' 无文件遗留' : implode('；', $notes);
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
        if (!in_array('rollback', $steps, true)) {
            try {
                $this->mark($id, 'rollback');
            } catch (\Throwable $error) {
                $notes[] = PackageText::message('journal_rollback_mark_failed', ['message' => $error->getMessage()]);

                return false;
            }
        }
        $snapshot = self::decodeSnapshot($data['registry_snapshot']);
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
        $usesUpgradeGate = in_array('upgrading', $data['steps'], true);
        if (!$usesUpgradeGate && $current->state !== 'upgrading') {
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
                    $this->registry->recordUninstall($app, false);
                }

                return true;
            }
            if ($current !== null && self::sameSnapshot($current, $snapshot)) {
                return true;
            }
            if ($data['kind'] === 'upgrade'
                && !in_array('upgrading', $data['steps'], true)
                && $current !== null && $current->state === 'upgrading'
                && !self::ownsPreparedUpgrade($data['steps'], $snapshot, $current)) {
                // 没有本次写入的证据却看到 upgrading，说明更可能是另一进程占有升级，
                // 绝不能用旧快照覆盖。
                $notes[] = PackageText::message('journal_registry_generation_mismatch');

                return false;
            }
            $maxAdvance = $data['kind'] === 'upgrade' && in_array('upgrading', $data['steps'], true) ? 2 : 1;
            if ($current === null || $snapshot->stateVersion === null || $current->stateVersion === null
                || $current->stateVersion <= $snapshot->stateVersion
                || $current->stateVersion > $snapshot->stateVersion + $maxAdvance) {
                $notes[] = PackageText::message('journal_registry_generation_mismatch');

                return false;
            }
            $this->registry->restore($app, $snapshot, $current->stateVersion);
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
     * 写账本与记 upgrading 步骤之间中断：准备步骤已落盘，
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
     * 迁移已开跑、方向未定的要查数据库才能处理，这里原样保留。
     *
     * @return list<string>
     */
    public function recoverPending(): array
    {
        $notes = [];
        foreach ($this->pendingIds() as $id) {
            $migration = $this->pendingMigration($id);
            $notes[] = $migration === null
                ? $this->recoverEntry($id)
                : PackageText::message('operation_retained', ['app' => $migration['app']]);
        }

        return $notes;
    }

    /** 回滚一条 journal 并返回恢复记录；解析不了的不删，留人工核查。 */
    public function recoverEntry(string $id): string
    {
        return $this->rollback($id) ?? 'journal 无法解析，留待人工核查：' . $this->fileOf($id);
    }

    /** @return array{name: string, version: string, manifest_sha256: string, state: string, desired_state: string, uninstall_time: string|null, state_version: ?int, resume_state: ?string}|null */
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

        return new PluginSnapshot(
            $data['name'],
            $data['version'],
            $data['manifest_sha256'],
            $data['state'],
            $data['desired_state'],
            $uninstallTime,
            is_int($data['state_version'] ?? null) ? $data['state_version'] : null,
            $resumeState,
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
                // 卸载落账是恰好一次状态变更；提交决定不能覆盖仍已安装的账本。
                if ($current->stateVersion === $snapshot->stateVersion + 1 && $current->state === 'uninstalled') {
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

    /** @param list<string> $notes */
    private function restoreRegistrySnapshot(string $app, PluginSnapshot $snapshot, array &$notes): bool
    {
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
                if ($snapshot->stateVersion === null || $current->stateVersion !== $snapshot->stateVersion + 1
                    || $current->state !== 'uninstalled' || $current->version !== $snapshot->version
                    || $current->manifestSha256 !== $snapshot->manifestSha256) {
                    $notes[] = PackageText::message('journal_registry_generation_mismatch');

                    return false;
                }
                $this->registry->restore($app, $snapshot, $snapshot->stateVersion + 1);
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
        $baseline = $data['baseline'] ?? null;
        if ($baseline !== null) {
            if (!is_array($baseline) || !array_is_list($baseline)
                || !in_array($data['kind'], ['install', 'upgrade'], true)
                || !is_string($data['app'] ?? null) || $data['app'] === ''
                || !is_string($data['digest'] ?? null)
                || (in_array('committed', $steps, true) && in_array('rollback', $steps, true))) {
                return null;
            }
            foreach ($baseline as $version) {
                if (!is_string($version) || preg_match('/\A[0-9]{4}\z/', $version) !== 1) {
                    return null;
                }
            }
        } elseif (($data['migration'] ?? false) === true || isset($data['target']) || in_array('migrated', $steps, true)) {
            // 损坏的迁移基线不能降级成普通文件回滚；非迁移升级也会登记 digest，不能据此误判。
            return null;
        }
        $materials = [];
        $rawMaterials = $data['materials'] ?? [];
        if (!is_array($rawMaterials) || ($rawMaterials !== [] && array_is_list($rawMaterials))) {
            return null;
        }
        foreach ($rawMaterials as $path => $encoded) {
            if (!is_string($path) || !is_string($encoded)) {
                return null;
            }
            $materials[$path] = $encoded;
        }
        if ($baseline !== null && ($data['migration'] ?? false) === true && $materials === [] && in_array('migrated', $steps, true)) {
            // 新版 journal 一旦进入迁移执行就必须带验包材料；缺失时保留人工核查，
            // 不许退回读取可被替换的运行目录 SQL。
            return null;
        }
        $requiredVersions = $data['required_versions'] ?? null;
        if ($requiredVersions !== null) {
            if (!is_array($requiredVersions) || !array_is_list($requiredVersions)) {
                return null;
            }
            foreach ($requiredVersions as $version) {
                if (!is_string($version) || preg_match('/\A[0-9]{4}\z/', $version) !== 1) {
                    return null;
                }
            }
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
            'operation_id' => $data['operation_id'] ?? null,
            'directory_fingerprint' => $data['directory_fingerprint'] ?? null,
            'digest' => is_string($data['digest'] ?? null) ? $data['digest'] : null,
            'baseline' => $baseline,
            'target' => is_string($data['target'] ?? null) ? $data['target'] : null,
            'migration' => ($data['migration'] ?? false) === true,
            'materials' => $materials,
            'required_versions' => $requiredVersions,
        ];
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
