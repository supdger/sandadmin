<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Package;

use Sandadmin\Infra\File\SafeFs;

/**
 * 插件操作的失败恢复 journal：工作目录下一操作一 JSON，
 * 记 kind、app、已完成步骤与 staged/backup/plugin 三个路径。
 * 进程中断后由 recoverPending 按已完成步骤反推回滚：
 * 清掉半成品目录、把 backup 挪回 plugin。卸载动作开始前的账本快照
 * 一并持久化在 journal 里；目录回滚结案时同步把账本恢复到动作前
 * 启停状态。卸载方向只认落盘的步骤：committed（契约收集已通过）且没有
 * rollback 才把遗留 backup 向前删完；其余一律先持久化 rollback 再恢复，
 * 不留「已装但文件没了」或「文件恢复但账本仍卸载」的中间态。
 */
final class PackageJournal
{
    public function __construct(
        private readonly string $workDir,
        private readonly ?string $pluginDir = null,
        private readonly ?PluginRegistry $registry = null,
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
    public function rollback(string $id): ?string
    {
        $data = $this->read($id);
        if ($data === null) {
            return null;
        }
        $notes = [];
        $staged = $data['staged'];
        $backup = $data['backup'];
        $plugin = $data['plugin'];
        if (is_string($staged) && is_dir($staged)) {
            $this->removeGuarded($staged, [$this->workDir], $notes, '清掉暂存目录 ' . $staged);
        }
        $canFinish = true;
        if ($data['kind'] === 'uninstall') {
            $rollingBack = in_array('rollback', $data['steps'], true);
            $forwardCommitted = in_array('committed', $data['steps'], true);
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
                        if ($this->authoritativeStableInstalled($data['app'])) {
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
            if (in_array('placed', $data['steps'], true) && is_string($plugin) && is_dir($plugin)) {
                $this->removeGuarded($plugin, $this->pluginRoots($plugin), $notes, '删除未完成的插件目录 ' . $plugin);
            }
            if (is_string($backup) && is_dir($backup) && is_string($plugin) && !is_dir($plugin)) {
                if (self::ensureParent($plugin) && $this->moveGuarded($backup, $plugin, $notes)) {
                    $notes[] = '恢复旧版插件目录 ' . $plugin;
                } else {
                    $notes[] = '无法恢复旧版插件目录 ' . $plugin;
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
     * 扫工作目录里未完结的 journal 逐个回滚，返回每条的恢复记录。
     * 解析不了的 journal 不删，留人工核查。
     *
     * @return list<string>
     */
    public function recoverPending(): array
    {
        $files = glob($this->workDir . '/*.json');
        if ($files === false) {
            return [];
        }
        $notes = [];
        foreach ($files as $file) {
            $id = basename($file, '.json');
            $note = $this->rollback($id);
            if ($note === null) {
                $notes[] = 'journal 无法解析，留待人工核查：' . $file;
                continue;
            }
            $notes[] = $note;
        }

        return $notes;
    }

    /**
     * @return array{name: string, version: string, manifest_sha256: string, state: string, desired_state: string, uninstall_time: string|null}|null
     */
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

        return new PluginSnapshot(
            $data['name'],
            $data['version'],
            $data['manifest_sha256'],
            $data['state'],
            $data['desired_state'],
            $uninstallTime,
        );
    }

    /** 当前账本明确处于已卸载或无登记行时，旧版 unregistered 才允许向前收口。 */
    private function authoritativeUninstalled(string $app): bool
    {
        $read = $this->readRegistrySnapshot($app);

        return $read['known'] && ($read['snapshot'] === null || $read['snapshot']->state === 'uninstalled');
    }

    /** 当前账本处于 enabled/disabled 稳定两态时，无快照旧 journal 可以按现态收口。 */
    private function authoritativeStableInstalled(string $app): bool
    {
        $read = $this->readRegistrySnapshot($app);
        $snapshot = $read['snapshot'];

        return $read['known']
            && $snapshot !== null
            && in_array($snapshot->state, ['enabled', 'disabled'], true)
            && $snapshot->desiredState === $snapshot->state;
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
                $this->registry->restore($app, $snapshot);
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
            && $left->uninstallTime === $right->uninstallTime;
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

    /** @return ?array{kind: string, app: string, data_policy: string, steps: list<string>, staged: ?string, backup: ?string, plugin: ?string, registry_snapshot: mixed} */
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

        return [
            'kind' => $data['kind'],
            'app' => is_string($data['app'] ?? null) ? $data['app'] : '',
            'data_policy' => is_string($data['data_policy'] ?? null) ? $data['data_policy'] : 'keep',
            'steps' => $steps,
            'staged' => is_string($data['staged'] ?? null) ? $data['staged'] : null,
            'backup' => is_string($data['backup'] ?? null) ? $data['backup'] : null,
            'plugin' => is_string($data['plugin'] ?? null) ? $data['plugin'] : null,
            'registry_snapshot' => $data['registry_snapshot'] ?? null,
        ];
    }

    /** @param array{kind: string, app: string, data_policy: string, steps: list<string>, staged: ?string, backup: ?string, plugin: ?string, registry_snapshot: mixed} $data */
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
