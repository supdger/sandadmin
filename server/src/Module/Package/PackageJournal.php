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
 * 清掉半成品目录、把 backup 挪回 plugin。账本状态 journal 管不着，
 * 所以卸载只恢复文件：账本未记卸载就把目录挪回去，
 * 账本已记卸载就把遗留 backup 向前删完，不留「已装但文件没了」的中间态。
 */
final class PackageJournal
{
    public function __construct(
        private readonly string $workDir,
        private readonly ?string $pluginDir = null,
    ) {
    }

    public function begin(string $kind, string $app, string $dataPolicy, string $plugin): string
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
        ]);

        return $id;
    }

    public function mark(string $id, string $step): void
    {
        $data = $this->read($id);
        if ($data === null) {
            return;
        }
        $data['steps'][] = $step;
        $this->write($id, $data);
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
        $result = $this->rollbackResult($id);

        return $result['note'] ?? null;
    }

    /**
     * 结构化回滚结果：ok=false 时 journal 保留，下一次 recover 可重试；
     * 只有文件系统回到可解释状态才删除 journal，避免失败后丢现场。
     *
     * @return ?array{note: string, ok: bool}
     */
    public function rollbackResult(string $id, ?string $expectedPluginVersion = null): ?array
    {
        $data = $this->read($id);
        if ($data === null) {
            return null;
        }
        $notes = [];
        $ok = true;
        $staged = $data['staged'];
        $backup = $data['backup'];
        $plugin = $data['plugin'];
        if (is_string($staged) && is_dir($staged)) {
            $ok = $this->removeGuarded($staged, [$this->workDir], $notes, '清掉暂存目录 ' . $staged);
        }
        if ($data['kind'] !== 'uninstall' && in_array('completed', $data['steps'], true)) {
            // completed 先于备份清理落账：看到它就说明新版落位、登记与契约收集
            // 都已成功，遗留 backup 只是未收尾垃圾，绝不能再把旧版挪回去。
            if (is_string($backup) && is_dir($backup)) {
                $ok = $this->removeGuarded($backup, [$this->workDir], $notes, PackageText::message('package_completed_backup_cleanup', ['path' => $backup])) && $ok;
            }
        } elseif ($data['kind'] === 'uninstall') {
            if (in_array('purged', $data['steps'], true)) {
                // 卸载已收尾，无文件遗留
            } elseif (in_array('unregistered', $data['steps'], true)) {
                // 账本已记卸载，只能向前把遗留备份删完
                if (is_string($backup) && is_dir($backup)) {
                    $ok = $this->removeGuarded($backup, [$this->workDir], $notes, '清掉已卸载插件的遗留备份 ' . $backup) && $ok;
                }
            } elseif (is_string($backup) && is_dir($backup) && is_string($plugin)) {
                if (is_dir($plugin)) {
                    $notes[] = PackageText::message('package_uninstall_backup_conflict', ['path' => $plugin]);
                    $ok = false;
                } elseif (self::ensureParent($plugin) && $this->moveGuarded($backup, $plugin, $notes)) {
                    $notes[] = '恢复插件目录 ' . $plugin;
                } else {
                    $notes[] = '无法恢复插件目录 ' . $plugin;
                    $ok = false;
                }
            }
        } else {
            $upgradeBackupExists = $data['kind'] === 'upgrade' && is_string($backup) && is_dir($backup);
            $pluginVersion = is_string($plugin) ? self::pluginVersion($plugin) : null;
            $alreadyRestored = $data['kind'] === 'upgrade'
                && !$upgradeBackupExists
                && $expectedPluginVersion !== null
                && $pluginVersion === $expectedPluginVersion;
            $upgradeBackupMissing = $data['kind'] === 'upgrade'
                && in_array('placed', $data['steps'], true)
                && !$upgradeBackupExists
                && !$alreadyRestored;
            if ($upgradeBackupMissing) {
                // 无 backup 的 upgrade 不能靠删除 plugin 回滚：那只会把仅剩版本也毁掉。
                // 版本能证明已回旧版时才幂等收尾，其余一律留 journal 给人工/下次恢复。
                $notes[] = PackageText::message('package_upgrade_backup_missing', ['path' => is_string($plugin) ? $plugin : '']);
                $ok = false;
            } elseif (!$alreadyRestored) {
                $clearPlaced = in_array('placed', $data['steps'], true) || $upgradeBackupExists;
                if ($clearPlaced && is_string($plugin) && is_dir($plugin)) {
                    $ok = $this->removeGuarded($plugin, $this->pluginRoots($plugin), $notes, '删除未完成的插件目录 ' . $plugin) && $ok;
                }
                if (is_string($backup) && is_dir($backup) && is_string($plugin)) {
                    if (is_dir($plugin)) {
                        $notes[] = PackageText::message('package_upgrade_backup_conflict', ['path' => $plugin]);
                        $ok = false;
                    } elseif (self::ensureParent($plugin) && $this->moveGuarded($backup, $plugin, $notes)) {
                        $notes[] = '恢复旧版插件目录 ' . $plugin;
                    } else {
                        $notes[] = '无法恢复旧版插件目录 ' . $plugin;
                        $ok = false;
                    }
                }
            }
        }
        if ($ok) {
            $this->finish($id);
        }

        return [
            'note' => $notes === [] ? 'journal ' . $id . ' 无文件遗留' : implode('；', $notes),
            'ok' => $ok,
        ];
    }

    /**
     * 未完结 journal 的结构化清单，供生命周期恢复按插件逐条对齐。
     * 解析不了的文件不列入，仍由 recoverPending 原样上报。
     *
     * @return list<array{id: string, kind: string, app: string, steps: list<string>, staged: ?string, backup: ?string, plugin: ?string}>
     */
    public function pending(): array
    {
        $files = glob($this->workDir . '/*.json');
        if ($files === false) {
            return [];
        }
        $pending = [];
        foreach ($files as $file) {
            $id = basename($file, '.json');
            $data = $this->read($id);
            if ($data === null) {
                continue;
            }
            $pending[] = [
                'id' => $id,
                'kind' => $data['kind'],
                'app' => $data['app'],
                'steps' => $data['steps'],
                'staged' => $data['staged'],
                'backup' => $data['backup'],
                'plugin' => $data['plugin'],
            ];
        }

        return $pending;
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

    private static function pluginVersion(string $plugin): ?string
    {
        $raw = is_file($plugin . '/manifest.json') ? file_get_contents($plugin . '/manifest.json') : false;
        $data = is_string($raw) ? json_decode($raw, true) : null;
        $version = is_array($data) ? ($data['version'] ?? null) : null;

        return is_string($version) && $version !== '' ? $version : null;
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

    /** @return ?array{kind: string, app: string, data_policy: string, steps: list<string>, staged: ?string, backup: ?string, plugin: ?string} */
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
        ];
    }

    /** @param array{kind: string, app: string, data_policy: string, steps: list<string>, staged: ?string, backup: ?string, plugin: ?string} $data */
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
