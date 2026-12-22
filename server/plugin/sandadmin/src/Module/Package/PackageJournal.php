<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Package;

use Sandadmin\Infra\File\SafeFs;

/**
 * 插件生命周期回执与失败恢复日志（PackageJournal）：
 * 工作目录下一操作一 JSON，关联数据库申请 public_id、fence_token、
 * 每步文件落盘回执、每步迁移回执、装配发布回执与未确认残留清单。
 * 任何存在未确认残留（如 MySQL DDL 隐式提交中断或文件恢复失败）的日志，
 * 恢复流程绝不静默删掉，也绝不得报告为成功。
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
            'request_public_id' => null,
            'fence_token' => null,
            'release_id' => null,
            'previous_release_id' => null,
            'migration_receipts' => [],
            'file_receipts' => [],
            'assembly_receipt' => null,
            'unconfirmed_residue' => [],
        ]);

        return $id;
    }

    public function bindRequest(string $id, ?string $requestPublicId, ?int $fenceToken): void
    {
        $entry = $this->read($id);
        if ($entry === null) {
            return;
        }
        $entry['request_public_id'] = $requestPublicId;
        $entry['fence_token'] = $fenceToken;
        $this->write($id, $entry);
    }

    public function mark(string $id, string $step): void
    {
        $entry = $this->read($id);
        if ($entry === null) {
            return;
        }
        $entry['steps'][] = $step;
        $this->write($id, $entry);
    }

    public function setPaths(string $id, ?string $staged = null, ?string $backup = null, ?string $plugin = null): void
    {
        $entry = $this->read($id);
        if ($entry === null) {
            return;
        }
        if ($staged !== null) {
            $entry['staged'] = $staged;
        }
        if ($backup !== null) {
            $entry['backup'] = $backup;
        }
        if ($plugin !== null) {
            $entry['plugin'] = $plugin;
        }
        $this->write($id, $entry);
    }

    /** 记录单步文件落盘回执。 */
    public function recordFileStep(
        string $id,
        string $action,
        string $path,
        string $status,
        ?string $sha256 = null,
    ): void {
        $entry = $this->read($id);
        if ($entry === null) {
            return;
        }
        $entry['file_receipts'][] = [
            'action' => $action,
            'path' => $path,
            'status' => $status,
            'sha256' => $sha256,
        ];
        if ($status === 'unknown') {
            $entry['unconfirmed_residue'][] = 'file:' . $action . ':' . $path;
        }
        $this->write($id, $entry);
    }

    /** 记录单步迁移回执；若存在未确认 DDL 残留，自动登记到 unconfirmed_residue。 */
    public function recordMigration(string $id, MigrationReceipt $receipt): void
    {
        $entry = $this->read($id);
        if ($entry === null) {
            return;
        }
        $entry['migration_receipts'][] = $receipt->toArray();
        if ($receipt->unconfirmedResidue) {
            $entry['unconfirmed_residue'][] = 'migration:' . $receipt->namespace . ':' . $receipt->batchId;
        }
        $this->write($id, $entry);
    }

    /** 记录装配发布回执。 */
    public function recordAssembly(string $id, AssemblyReceipt $receipt): void
    {
        $entry = $this->read($id);
        if ($entry === null) {
            return;
        }
        $entry['release_id'] = $receipt->releaseId;
        $entry['previous_release_id'] = $receipt->previousReleaseId;
        $entry['assembly_receipt'] = $receipt->toArray();
        $this->write($id, $entry);
    }

    /** 显式标记未确认残留，阻止静默清除与误报成功。 */
    public function markUnconfirmed(string $id, string $detail): void
    {
        $entry = $this->read($id);
        if ($entry === null) {
            return;
        }
        if (!in_array($detail, $entry['unconfirmed_residue'], true)) {
            $entry['unconfirmed_residue'][] = $detail;
        }
        $this->write($id, $entry);
    }

    public function hasUnconfirmedResidue(string $id): bool
    {
        $entry = $this->read($id);
        if ($entry === null) {
            return false;
        }

        return $this->entryHasUnconfirmed($entry);
    }

    /**
     * 读取解析后的 journal 完整条目，不存在或损坏返回 null。
     *
     * @return ?array{
     *   kind: string,
     *   app: string,
     *   data_policy: string,
     *   steps: list<string>,
     *   staged: ?string,
     *   backup: ?string,
     *   plugin: ?string,
     *   request_public_id: ?string,
     *   fence_token: ?int,
     *   release_id: ?string,
     *   previous_release_id: ?string,
     *   migration_receipts: list<array<string, mixed>>,
     *   file_receipts: list<array<string, mixed>>,
     *   assembly_receipt: ?array<string, mixed>,
     *   unconfirmed_residue: list<string>
     * }
     */
    public function readEntry(string $id): ?array
    {
        return $this->read($id);
    }

    /**
     * 列出工作目录下所有未完结的 journal ID（包含可能损坏的文件）。
     *
     * @return list<string>
     */
    public function pendingIds(): array
    {
        $files = glob($this->workDir . '/*.json');
        if ($files === false) {
            return [];
        }
        $ids = [];
        foreach ($files as $file) {
            $ids[] = basename($file, '.json');
        }

        return $ids;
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
     * 终态已经提交后的非破坏性收尾：只清暂存与备份，绝不动当前插件目录。
     * 有未确认残留或 journal 删除失败时保留证据并返回 recovery_required。
     *
     * @return array{status: string, notes: list<string>, problems: list<string>, entry: ?array<string, mixed>}
     */
    public function completeCommitted(string $id): array
    {
        $entry = $this->read($id);
        if ($entry === null) {
            return ['status' => 'missing', 'notes' => [], 'problems' => [], 'entry' => null];
        }
        $notes = [];
        $problems = [];
        $staged = $entry['staged'];
        $backup = $entry['backup'];
        if (is_string($staged) && is_dir($staged)) {
            $this->removeGuarded($staged, [$this->workDir], $notes, $problems, 'clean staged directory of committed operation ' . $staged);
        }
        if (is_string($backup) && is_dir($backup)) {
            $this->removeGuarded($backup, [$this->workDir], $notes, $problems, 'clean leftover backup of committed operation ' . $backup);
        }
        if ($this->entryHasUnconfirmed($entry)) {
            foreach ($entry['unconfirmed_residue'] as $residue) {
                $problems[] = 'unconfirmed residue: ' . $residue;
            }
        }
        if ($problems === [] && !$this->finish($id)) {
            $problems[] = 'journal cleanup failed: ' . $this->fileOf($id);
        }
        if ($problems !== []) {
            return ['status' => 'recovery_required', 'notes' => $notes, 'problems' => array_values(array_unique($problems)), 'entry' => $entry];
        }

        return ['status' => 'completed', 'notes' => $notes, 'problems' => [], 'entry' => $entry];
    }

    /**
     * 按 journal 记的已完成步骤回滚文件系统，返回恢复记录；
     * journal 不存在或解析不了返回 null。
     */
    public function rollback(string $id): ?string
    {
        $outcome = $this->rollbackDetailed($id);
        if ($outcome['status'] === 'unparseable' || $outcome['status'] === 'missing') {
            return null;
        }

        return $outcome['notes'] === []
            ? 'journal ' . $id . ' 无文件遗留'
            : implode('；', $outcome['notes']);
    }

    /**
     * 结构化回滚：显式区分 rolled_back / recovery_required / unparseable / missing，
     * 任何未确认残留或文件恢复失败均保留 journal 并上报 problems。
     *
     * @return array{
     *   status: string,
     *   notes: list<string>,
     *   problems: list<string>,
     *   entry: ?array{
     *     kind: string,
     *     app: string,
     *     data_policy: string,
     *     steps: list<string>,
     *     staged: ?string,
     *     backup: ?string,
     *     plugin: ?string,
     *     request_public_id: ?string,
     *     fence_token: ?int,
     *     release_id: ?string,
     *     previous_release_id: ?string,
     *     migration_receipts: list<array<string, mixed>>,
     *     file_receipts: list<array<string, mixed>>,
     *     assembly_receipt: ?array<string, mixed>,
     *     unconfirmed_residue: list<string>
     *   }
     * }
     */
    public function rollbackDetailed(string $id): array
    {
        $file = $this->fileOf($id);
        if (!is_file($file)) {
            return ['status' => 'missing', 'notes' => [], 'problems' => [], 'entry' => null];
        }
        $entry = $this->read($id);
        if ($entry === null) {
            return [
                'status' => 'unparseable',
                'notes' => ['unparseable journal: ' . $file],
                'problems' => ['unparseable journal: ' . $file],
                'entry' => null,
            ];
        }

        $notes = [];
        $problems = [];
        $staged = $entry['staged'];
        $backup = $entry['backup'];
        $plugin = $entry['plugin'];
        if (is_string($staged) && is_dir($staged)) {
            $this->removeGuarded($staged, [$this->workDir], $notes, $problems, '清掉暂存目录 ' . $staged);
        }
        if ($entry['kind'] === 'uninstall') {
            if (in_array('purged', $entry['steps'], true)) {
                // 卸载已收尾，无文件遗留
            } elseif (in_array('unregistered', $entry['steps'], true)) {
                // 账本已记卸载，只能向前把遗留备份删完
                if (is_string($backup) && is_dir($backup)) {
                    $this->removeGuarded($backup, [$this->workDir], $notes, $problems, '清掉已卸载插件的遗留备份 ' . $backup);
                }
            } elseif (is_string($backup) && is_dir($backup) && is_string($plugin)) {
                // 账本还没记卸载，目录挪回去
                $restored = !is_dir($plugin) && self::ensureParent($plugin) && $this->moveGuarded($backup, $plugin, $notes, $problems);
                if ($restored) {
                    $notes[] = '恢复插件目录 ' . $plugin;
                } else {
                    $notes[] = '无法恢复插件目录 ' . $plugin;
                    $problems[] = 'restore failed: ' . $plugin;
                }
            }
        } else {
            if (in_array('placed', $entry['steps'], true) && is_string($plugin) && is_dir($plugin)) {
                $this->removeGuarded($plugin, $this->pluginRoots($plugin), $notes, $problems, '删除未完成的插件目录 ' . $plugin);
            }
            if (is_string($backup) && is_dir($backup) && is_string($plugin) && !is_dir($plugin)) {
                if (self::ensureParent($plugin) && $this->moveGuarded($backup, $plugin, $notes, $problems)) {
                    $notes[] = '恢复旧版插件目录 ' . $plugin;
                } else {
                    $notes[] = '无法恢复旧版插件目录 ' . $plugin;
                    $problems[] = 'restore failed: ' . $plugin;
                }
            }
        }

        if ($this->entryHasUnconfirmed($entry)) {
            foreach ($entry['unconfirmed_residue'] as $residue) {
                $problems[] = 'unconfirmed residue: ' . $residue;
            }
            foreach ($entry['migration_receipts'] as $mig) {
                if (($mig['unconfirmed_residue'] ?? false) === true) {
                    $batch = is_string($mig['batch_id'] ?? null) ? $mig['batch_id'] : 'unknown';
                    $problems[] = 'unconfirmed migration: ' . $batch;
                }
            }
        }

        if ($problems !== []) {
            // 存在未确认残留或恢复失败：保留 journal 不删，供人工核查与再次恢复
            return [
                'status' => 'recovery_required',
                'notes' => $notes,
                'problems' => array_values(array_unique($problems)),
                'entry' => $entry,
            ];
        }

        if (!$this->finish($id)) {
            return [
                'status' => 'recovery_required',
                'notes' => $notes,
                'problems' => ['journal cleanup failed: ' . $file],
                'entry' => $entry,
            ];
        }

        return [
            'status' => 'rolled_back',
            'notes' => $notes,
            'problems' => [],
            'entry' => $entry,
        ];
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
     * 清理失败记进恢复笔记与 problems 上报，不吞掉。
     *
     * @param list<string> $notes
     * @param list<string> $problems
     * @param list<string> $roots
     */
    private function removeGuarded(string $path, array $roots, array &$notes, array &$problems, string $doneNote): void
    {
        try {
            SafeFs::removeTreeGuarded($path, $roots);
            $notes[] = $doneNote;
        } catch (\Throwable $error) {
            $notes[] = '清理失败需人工核查 ' . $path . '：' . $error->getMessage();
            $problems[] = 'remove failed: ' . $path . ': ' . $error->getMessage();
        }
    }

    /**
     * 恢复挪回一律经 SafeFs 跨根改名：两端根内限定 + 拒符号链接，
     * 失败记笔记返回 false，不静默降级复制。
     *
     * @param list<string> $notes
     * @param list<string> $problems
     */
    private function moveGuarded(string $from, string $to, array &$notes, array &$problems): bool
    {
        try {
            SafeFs::moveGuarded($from, $to, [$this->workDir], $this->pluginRoots($to));

            return true;
        } catch (\Throwable $error) {
            $notes[] = '改名失败 ' . $from . ' → ' . $to . '：' . $error->getMessage();
            $problems[] = 'move failed: ' . $from . ' -> ' . $to . ': ' . $error->getMessage();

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

    /**
     * @param array{
     *   unconfirmed_residue: list<string>,
     *   migration_receipts: list<array<string, mixed>>
     * } $entry
     */
    private function entryHasUnconfirmed(array $entry): bool
    {
        if ($entry['unconfirmed_residue'] !== []) {
            return true;
        }
        foreach ($entry['migration_receipts'] as $mig) {
            if (($mig['unconfirmed_residue'] ?? false) === true) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return ?array{
     *   kind: string,
     *   app: string,
     *   data_policy: string,
     *   steps: list<string>,
     *   staged: ?string,
     *   backup: ?string,
     *   plugin: ?string,
     *   request_public_id: ?string,
     *   fence_token: ?int,
     *   release_id: ?string,
     *   previous_release_id: ?string,
     *   migration_receipts: list<array<string, mixed>>,
     *   file_receipts: list<array<string, mixed>>,
     *   assembly_receipt: ?array<string, mixed>,
     *   unconfirmed_residue: list<string>
     * }
     */
    private function read(string $id): ?array
    {
        $file = $this->fileOf($id);
        if (!is_file($file)) {
            return null;
        }
        $raw = file_get_contents($file);
        $decoded = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($decoded) || !is_string($decoded['kind'] ?? null) || !is_array($decoded['steps'] ?? null)) {
            return null;
        }
        $steps = [];
        foreach ($decoded['steps'] as $step) {
            if (is_string($step)) {
                $steps[] = $step;
            }
        }
        $unconfirmed = [];
        if (is_array($decoded['unconfirmed_residue'] ?? null)) {
            foreach ($decoded['unconfirmed_residue'] as $item) {
                if (is_string($item) && $item !== '') {
                    $unconfirmed[] = $item;
                }
            }
        }

        return [
            'kind' => $decoded['kind'],
            'app' => is_string($decoded['app'] ?? null) ? $decoded['app'] : '',
            'data_policy' => is_string($decoded['data_policy'] ?? null) ? $decoded['data_policy'] : 'keep',
            'steps' => $steps,
            'staged' => is_string($decoded['staged'] ?? null) ? $decoded['staged'] : null,
            'backup' => is_string($decoded['backup'] ?? null) ? $decoded['backup'] : null,
            'plugin' => is_string($decoded['plugin'] ?? null) ? $decoded['plugin'] : null,
            'request_public_id' => is_string($decoded['request_public_id'] ?? null) ? $decoded['request_public_id'] : null,
            'fence_token' => is_int($decoded['fence_token'] ?? null) ? $decoded['fence_token'] : null,
            'release_id' => is_string($decoded['release_id'] ?? null) ? $decoded['release_id'] : null,
            'previous_release_id' => is_string($decoded['previous_release_id'] ?? null) ? $decoded['previous_release_id'] : null,
            'migration_receipts' => self::normalizeReceiptList($decoded['migration_receipts'] ?? null),
            'file_receipts' => self::normalizeReceiptList($decoded['file_receipts'] ?? null),
            'assembly_receipt' => self::normalizeNullableMap($decoded['assembly_receipt'] ?? null),
            'unconfirmed_residue' => $unconfirmed,
        ];
    }

    /**
     * @param array<string, mixed> $entry
     */
    private function write(string $id, array $entry): void
    {
        $json = json_encode($entry, JSON_UNESCAPED_SLASHES);
        if (!is_string($json)) {
            throw new \RuntimeException('无法编码 journal：' . $this->fileOf($id));
        }
        // 原子写：先落同目录临时文件再 rename，进程中断不留半个 JSON
        SafeFs::open($this->workDir)->writeBytes(basename($this->fileOf($id)), $json, 0600);
    }

    /** @return list<array<string, mixed>> */
    private static function normalizeReceiptList(mixed $raw): array
    {
        if (!is_array($raw)) {
            return [];
        }
        $items = [];
        foreach ($raw as $entry) {
            if (is_array($entry)) {
                $map = [];
                foreach ($entry as $k => $v) {
                    $map[(string) $k] = $v;
                }
                $items[] = $map;
            }
        }

        return $items;
    }

    /** @return ?array<string, mixed> */
    private static function normalizeNullableMap(mixed $raw): ?array
    {
        if (!is_array($raw)) {
            return null;
        }
        $map = [];
        foreach ($raw as $k => $v) {
            $map[(string) $k] = $v;
        }

        return $map;
    }
}
