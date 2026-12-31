<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Package;

/**
 * 内存版账本：不传 stateFile 时进程退出即丢，只作占位；
 * 传入 stateFile 后按 JSON 落盘，tools/package-ops --registry memory
 * 的无库演练靠它把装/升/卸的状态跨命令进程连起来，不能当真实登记用。
 * 共享同一 stateFile 的进程间靠旁路锁文件串行化：后到命令排队，
 * 读到的都是前一个命令写完的最新状态。
 */
final class MemoryPluginRegistry implements PluginRegistry
{
    /** @var array<string, array{name: string, version: string, sha256: string, state: string, desired_state: string, state_version: int, resume_state: ?string}> */
    private array $rows = [];

    /** @var array<string, resource> 本进程已握的账本锁：flock 不可重入，同一 stateFile 二次实例化不能再 flock 死等 */
    private static array $locks = [];

    public function __construct(private readonly ?string $stateFile = null)
    {
        if ($stateFile === null) {
            return;
        }
        $dir = dirname($stateFile);
        if (!is_dir($dir) && (file_exists($dir) || !mkdir($dir, 0755, true)) && !is_dir($dir)) {
            throw new \RuntimeException('无法创建演练账本目录：' . $dir);
        }
        // 按锁文件身份去重，不按路径文本：同一文件换个写法（如 ./、符号链接）
        // 再实例化不能二次 flock 把自己锁死——flock 不可重入
        $lockPath = $stateFile . '.lock';
        $lock = fopen($lockPath, 'c');
        if ($lock === false) {
            throw new \RuntimeException('无法锁定演练账本：' . $stateFile);
        }
        $lockKey = realpath($lockPath);
        if (is_string($lockKey) && isset(self::$locks[$lockKey])) {
            fclose($lock);
        } elseif (flock($lock, LOCK_EX)) {
            self::$locks[is_string($lockKey) ? $lockKey : $lockPath] = $lock;
        } else {
            fclose($lock);
            throw new \RuntimeException('无法锁定演练账本：' . $stateFile);
        }
        if (!is_file($stateFile)) {
            return;
        }
        // 账本存在但读不出内容时直接报错，不能装成空账本让已装记录凭空消失
        $raw = file_get_contents($stateFile);
        $decoded = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($decoded)) {
            throw new \RuntimeException('演练账本解析失败：' . $stateFile);
        }
        foreach ($decoded as $app => $row) {
            if (
                is_array($row)
                && is_string($row['version'] ?? null)
                && is_string($row['state'] ?? null)
            ) {
                $this->rows[(string) $app] = [
                    'name' => is_string($row['name'] ?? null) ? $row['name'] : (string) $app,
                    'version' => $row['version'],
                    'sha256' => is_string($row['sha256'] ?? null) ? $row['sha256'] : '',
                    'state' => $row['state'],
                    'desired_state' => is_string($row['desired_state'] ?? null)
                        ? $row['desired_state']
                        : (in_array($row['state'], ['enabled', 'installed'], true) ? 'enabled' : 'disabled'),
                    'state_version' => is_int($row['state_version'] ?? null) ? $row['state_version'] : 1,
                    'resume_state' => is_string($row['resume_state'] ?? null) ? $row['resume_state'] : null,
                ];
            }
        }
    }

    public function installedVersion(string $app): ?string
    {
        $row = $this->rows[$app] ?? null;

        return $row !== null && $row['state'] !== 'uninstalled' ? $row['version'] : null;
    }

    /** @return array<string, string> */
    public function installedVersions(): array
    {
        $versions = [];
        foreach ($this->rows as $app => $row) {
            if ($row['state'] !== 'uninstalled') {
                $versions[$app] = $row['version'];
            }
        }

        return $versions;
    }

    /** @return list<string> */
    public function occupiedApps(): array
    {
        $apps = array_keys($this->rows);
        sort($apps, SORT_STRING);

        return $apps;
    }

    public function enabledVersion(string $app): ?string
    {
        $row = $this->rows[$app] ?? null;

        return $row !== null && in_array($row['state'], ['enabled', 'installed'], true) ? $row['version'] : null;
    }

    public function isExecutable(string $app): bool
    {
        return $this->enabledVersion($app) !== null;
    }

    public function beginUpgrade(string $app, PluginSnapshot $snapshot): void
    {
        $resume = self::stableState($app, $snapshot);
        $row = $this->rows[$app] ?? null;
        if ($row === null || $snapshot->stateVersion === null
            || $row['state'] !== $snapshot->state || $row['desired_state'] !== $snapshot->desiredState
            || $row['version'] !== $snapshot->version || $row['sha256'] !== $snapshot->manifestSha256
            || $row['state_version'] !== $snapshot->stateVersion || $row['resume_state'] !== null) {
            throw new PluginRegistryConflictException(PackageText::message('registry_restore_conflict', ['app' => $app]));
        }
        $row['state'] = 'upgrading';
        $row['resume_state'] = $resume;
        ++$row['state_version'];
        $this->rows[$app] = $row;
        $this->save();
    }

    public function finishUpgrade(string $app, PluginSnapshot $snapshot, string $version, string $manifestSha256): void
    {
        $resume = self::stableState($app, $snapshot);
        $row = $this->rows[$app] ?? null;
        if ($row === null) {
            throw new PluginRegistryConflictException(PackageText::message('registry_restore_conflict', ['app' => $app]));
        }
        $targetMatches = $row['version'] === $version && $row['sha256'] === $manifestSha256;
        if ($row['state'] !== 'upgrading') {
            if ($targetMatches && $row['resume_state'] === null) {
                return;
            }
            throw new PluginRegistryConflictException(PackageText::message('registry_restore_conflict', ['app' => $app]));
        }
        if (!$targetMatches || $row['resume_state'] !== $resume) {
            throw new PluginRegistryConflictException(PackageText::message('registry_restore_conflict', ['app' => $app]));
        }
        $row['state'] = $snapshot->state;
        $row['desired_state'] = $snapshot->desiredState;
        $row['resume_state'] = null;
        ++$row['state_version'];
        $this->rows[$app] = $row;
        $this->save();
    }

    public function recordInstall(string $app, string $name, string $version, string $manifestSha256): void
    {
        $row = $this->rows[$app] ?? null;
        if ($row === null || $row['state'] === 'uninstalled') {
            $state = 'disabled';
            $desiredState = 'disabled';
            $resumeState = null;
        } else {
            $state = $row['state'];
            $desiredState = $row['desired_state'];
            $resumeState = $row['resume_state'];
        }
        $this->rows[$app] = [
            'name' => $name,
            'version' => $version,
            'sha256' => $manifestSha256,
            'state' => $state,
            'desired_state' => $desiredState,
            'state_version' => ($row['state_version'] ?? 0) + 1,
            'resume_state' => $resumeState,
        ];
        $this->save();
    }

    public function recordEnable(string $app, ?int $expectedStateVersion = null): void
    {
        if (($this->rows[$app]['state'] ?? null) === 'disabled'
            && ($expectedStateVersion === null || $this->rows[$app]['state_version'] === $expectedStateVersion)) {
            $this->rows[$app]['state'] = 'enabled';
            $this->rows[$app]['desired_state'] = 'enabled';
            ++$this->rows[$app]['state_version'];
            $this->save();
        }
    }

    public function recordDisable(string $app): void
    {
        if (in_array($this->rows[$app]['state'] ?? null, ['enabled', 'installed'], true)) {
            $this->rows[$app]['state'] = 'disabled';
            $this->rows[$app]['desired_state'] = 'disabled';
            ++$this->rows[$app]['state_version'];
            $this->save();
        }
    }

    public function recordUninstall(string $app, bool $purge): void
    {
        if ($purge) {
            unset($this->rows[$app]);
            $this->save();

            return;
        }
        if (isset($this->rows[$app])) {
            $this->rows[$app]['state'] = 'uninstalled';
            $this->rows[$app]['desired_state'] = 'disabled';
            ++$this->rows[$app]['state_version'];
            $this->save();
        }
    }

    public function snapshot(string $app): ?PluginSnapshot
    {
        $row = $this->rows[$app] ?? null;

        return $row === null ? null : new PluginSnapshot(
            $row['name'],
            $row['version'],
            $row['sha256'],
            $row['state'],
            $row['desired_state'],
            null,
            $row['state_version'],
            $row['resume_state'],
        );
    }

    public function restore(string $app, PluginSnapshot $snapshot, ?int $expectedStateVersion = null): void
    {
        if (isset($this->rows[$app])) {
            if ($expectedStateVersion !== null && $this->rows[$app]['state_version'] !== $expectedStateVersion) {
                throw new PluginRegistryConflictException(PackageText::message('registry_restore_conflict', ['app' => $app]));
            }
            $this->rows[$app] = [
                'name' => $snapshot->name,
                'version' => $snapshot->version,
                'sha256' => $snapshot->manifestSha256,
                'state' => $snapshot->state,
                'desired_state' => $snapshot->desiredState,
                'state_version' => $this->rows[$app]['state_version'] + 1,
                'resume_state' => $snapshot->resumeState,
            ];
            $this->save();
        }
    }


    private static function stableState(string $app, PluginSnapshot $snapshot): string
    {
        if (in_array($snapshot->state, ['enabled', 'installed'], true) && $snapshot->desiredState === 'enabled') {
            return 'enabled';
        }
        if ($snapshot->state === 'disabled' && $snapshot->desiredState === 'disabled') {
            return 'disabled';
        }
        throw new PluginRegistryConflictException(PackageText::message('registry_restore_conflict', ['app' => $app]));
    }

    /** 是否跨进程落盘；无落盘的进程内账本不能用来判定真实恢复现场。 */
    public function isPersistent(): bool
    {
        return $this->stateFile !== null;
    }

    /** 先写临时文件再原子改名：进程死在半途也不会留下半个账本；写失败要抛出来。 */
    private function save(): void
    {
        if ($this->stateFile === null) {
            return;
        }
        $encoded = json_encode($this->rows, JSON_UNESCAPED_SLASHES);
        if (!is_string($encoded)) {
            throw new \RuntimeException('无法编码演练账本');
        }
        $stagingFile = $this->stateFile . '.staging-' . getmypid();
        if (file_put_contents($stagingFile, $encoded) === false || !rename($stagingFile, $this->stateFile)) {
            throw new \RuntimeException('无法写演练账本：' . $this->stateFile);
        }
    }
}
