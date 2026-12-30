<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Package;

use Sandadmin\Infra\File\SafeFs;

/**
 * 插件操作的失败恢复 journal：工作目录下一操作一 JSON，
 * 记 kind、app、已完成步骤与 staged/backup/plugin 三个路径；安装/升级另记原登记版本、
 * 新清单摘要与迁移前账本版本，供执行器按数据库事实决定回退还是前滚。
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

    public function begin(string $kind, string $app, string $dataPolicy, string $plugin, ?string $previous = null): string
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
            'previous' => $previous,
            'digest' => null,
            'baseline' => null,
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

    /**
     * 迁移开跑前落盘：有 baseline 即代表库可能已被本次操作改动。
     *
     * @param list<string> $baseline
     */
    public function markMigrating(string $id, string $digest, array $baseline): void
    {
        $data = $this->read($id);
        if ($data === null) {
            throw new \RuntimeException(PackageText::message('operation_journal_lost', ['id' => $id]));
        }
        $data['digest'] = $digest;
        $data['baseline'] = $baseline;
        $this->write($id, $data);
    }

    /** @return list<string> 未完结 journal 的 id（含解析不了的） */
    public function pendingIds(): array
    {
        $files = glob($this->workDir . '/*.json');

        return $files === false ? [] : array_map(static fn (string $file): string => basename($file, '.json'), $files);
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
     * journal 不存在或解析不了返回 null。回滚不完整时保留 journal。
     */
    public function rollback(string $id): ?string
    {
        $notes = [];
        $restored = $this->restoreFiles($id, $notes);
        if ($restored === null) {
            return null;
        }
        if ($restored) {
            $this->finish($id);
        }

        return $notes === [] ? 'journal ' . $id . ' 无文件遗留' : implode('；', $notes);
    }

    /**
     * 只回滚文件、不结案，可重复执行。返回 null 表示 journal 读不到。
     *
     * @param list<string> $notes
     */
    public function restoreFiles(string $id, array &$notes): ?bool
    {
        $data = $this->read($id);
        if ($data === null) {
            return null;
        }
        $complete = true;
        $staged = $data['staged'];
        $backup = $data['backup'];
        $plugin = $data['plugin'];
        // 进程可能死在落位改名与记 placed 之间：暂存目录已不在就按已落位处理
        $placed = in_array('placed', $data['steps'], true)
            || (in_array('staged', $data['steps'], true) && is_string($staged) && !is_dir($staged));
        if (is_string($staged) && is_dir($staged)) {
            $complete = $this->removeGuarded($staged, [$this->workDir], $notes, '清掉暂存目录 ' . $staged);
        }
        if (in_array('committed', $data['steps'], true)) {
            // 新版已完整生效，只剩旧版备份要清
            if (is_string($backup) && is_dir($backup)) {
                $complete = $this->removeGuarded($backup, [$this->workDir], $notes, PackageText::message('operation_backup_removed', ['dir' => $backup])) && $complete;
            }
        } elseif ($data['kind'] === 'uninstall') {
            if (in_array('purged', $data['steps'], true)) {
                // 卸载已收尾，无文件遗留
            } elseif (in_array('unregistered', $data['steps'], true)) {
                // 账本已记卸载，只能向前把遗留备份删完
                if (is_string($backup) && is_dir($backup)) {
                    $complete = $this->removeGuarded($backup, [$this->workDir], $notes, '清掉已卸载插件的遗留备份 ' . $backup) && $complete;
                }
            } elseif (is_string($backup) && is_dir($backup) && is_string($plugin)) {
                // 账本还没记卸载，目录挪回去
                $restored = !is_dir($plugin) && self::ensureParent($plugin) && $this->moveGuarded($backup, $plugin, $notes);
                if ($restored) {
                    $notes[] = '恢复插件目录 ' . $plugin;
                } else {
                    $notes[] = '无法恢复插件目录 ' . $plugin;
                    $complete = false;
                }
            }
        } else {
            // 升级只认备份：备份在，插件位上的就是新版；备份不在，插件位上的是旧版不能删
            $discard = $data['kind'] === 'upgrade' ? is_string($backup) && is_dir($backup) : $placed;
            if ($discard && is_string($plugin) && is_dir($plugin)) {
                $complete = $this->removeGuarded($plugin, $this->pluginRoots($plugin), $notes, '删除未完成的插件目录 ' . $plugin) && $complete;
            }
            if (is_string($backup) && is_dir($backup) && is_string($plugin) && !is_dir($plugin)) {
                if (self::ensureParent($plugin) && $this->moveGuarded($backup, $plugin, $notes)) {
                    $notes[] = '恢复旧版插件目录 ' . $plugin;
                } else {
                    $notes[] = '无法恢复旧版插件目录 ' . $plugin;
                    $complete = false;
                }
            }
        }

        return $complete;
    }

    /**
     * 扫工作目录里未完结的 journal 逐个回滚，返回每条的恢复记录。
     * 解析不了的、以及迁移已开跑需按数据库事实处理的 journal 不动。
     *
     * @return list<string>
     */
    public function recoverPending(): array
    {
        $notes = [];
        foreach ($this->pendingIds() as $id) {
            $data = $this->read($id);
            $note = $data !== null && $data['baseline'] !== null
                ? PackageText::message('operation_retained', ['app' => $data['app']])
                : $this->rollback($id);
            $notes[] = $note ?? 'journal 无法解析，留待人工核查：' . $this->fileOf($id);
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

    /** @return ?array{kind: string, app: string, data_policy: string, steps: list<string>, staged: ?string, backup: ?string, plugin: ?string, previous: ?string, digest: ?string, baseline: ?list<string>} */
    public function read(string $id): ?array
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
            'previous' => is_string($data['previous'] ?? null) ? $data['previous'] : null,
            'digest' => is_string($data['digest'] ?? null) ? $data['digest'] : null,
            'baseline' => is_array($data['baseline'] ?? null) ? array_values(array_filter($data['baseline'], 'is_string')) : null,
        ];
    }

    /** @param array{kind: string, app: string, data_policy: string, steps: list<string>, staged: ?string, backup: ?string, plugin: ?string, previous: ?string, digest: ?string, baseline: ?list<string>} $data */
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
