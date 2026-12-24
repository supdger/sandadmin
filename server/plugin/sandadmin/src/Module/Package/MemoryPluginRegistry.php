<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Package;

use Sandadmin\Contract\Generated\ErrorCodeRegistry;

/**
 * 内存版 7 态账本：不传 stateFile 时进程退出即丢，只作占位；
 * 传入 stateFile 后按 JSON 落盘，tools/package-ops --registry memory
 * 的无库演练靠它把装/升/启/停/卸的状态跨命令进程连起来，不能当真实登记用。
 * 共享同一 stateFile 的进程间靠旁路锁文件串行化：后到命令排队，
 * 读到的都是前一个命令写完的最新状态。
 */
final class MemoryPluginRegistry implements LifecycleRegistry
{
    /** @var array<string, PluginRecord> */
    private array $records = [];

    /** @var array<string, OwnershipRecord> uniqueKey => OwnershipRecord */
    private array $ownership = [];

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
        $this->hydrateFromJson($decoded);
    }

    public function installedVersion(string $app): ?string
    {
        $record = $this->records[$app] ?? null;

        return $record?->installedVersion();
    }

    /** @return array<string, string> */
    public function installedVersions(): array
    {
        $versions = [];
        foreach ($this->records as $app => $record) {
            $ver = $record->installedVersion();
            if ($ver !== null) {
                $versions[$app] = $ver;
            }
        }

        return $versions;
    }

    public function enabledVersion(string $app): ?string
    {
        $record = $this->records[$app] ?? null;

        return $record?->enabledVersion();
    }

    public function isExecutable(string $app): bool
    {
        return $this->enabledVersion($app) !== null;
    }

    public function pluginRecord(string $app): ?PluginRecord
    {
        return $this->records[$app] ?? null;
    }

    /** @return list<PluginRecord> */
    public function allRecords(): array
    {
        return array_values($this->records);
    }

    public function recordInstall(string $app, string $name, string $version, string $manifestSha256): void
    {
        $existing = $this->records[$app] ?? null;
        $nextVer = $existing !== null ? $existing->stateVersion + 1 : 1;
        $this->records[$app] = new PluginRecord(
            code: $app,
            name: $name,
            version: $version,
            state: $existing !== null && $existing->state !== PluginState::Uninstalled ? $existing->state : PluginState::Disabled,
            resumeState: null,
            desiredState: $existing !== null && $existing->state !== PluginState::Uninstalled ? $existing->desiredState : PluginState::Disabled,
            stateVersion: $nextVer,
            activeReleaseId: $existing?->activeReleaseId,
            pendingReleaseId: null,
            manifestSha256: $manifestSha256,
            packageSha256: $existing?->packageSha256,
            publisherKeyId: $existing?->publisherKeyId,
            dbRequirements: $existing !== null ? $existing->dbRequirements : [],
            migrationNamespace: $existing?->migrationNamespace,
            lastRequestId: $existing?->lastRequestId,
            residue: null,
            lastErrorCode: null,
        );
        $this->save();
    }

    /** 演练账本启停便捷口：与真实执行器走同一状态机，禁止旁路改字。 */
    public function recordEnable(string $app): void
    {
        $record = $this->records[$app] ?? null;
        if ($record !== null && $record->state === PluginState::Disabled) {
            $this->transitionState($app, PluginState::Enabled, ['desired_state' => PluginState::Enabled]);
        }
    }

    public function recordDisable(string $app): void
    {
        $record = $this->records[$app] ?? null;
        if ($record !== null && $record->state === PluginState::Enabled) {
            $this->transitionState($app, PluginState::Disabled, ['desired_state' => PluginState::Disabled]);
        }
    }

    public function recordUninstall(string $app, bool $purge): void
    {
        if ($purge) {
            unset($this->records[$app]);
            $this->save();

            return;
        }
        $existing = $this->records[$app] ?? null;
        if ($existing !== null) {
            $this->records[$app] = new PluginRecord(
                code: $existing->code,
                name: $existing->name,
                version: $existing->version,
                state: PluginState::Uninstalled,
                resumeState: null,
                desiredState: PluginState::Disabled,
                stateVersion: $existing->stateVersion + 1,
                activeReleaseId: null,
                pendingReleaseId: null,
                manifestSha256: $existing->manifestSha256,
                packageSha256: $existing->packageSha256,
                publisherKeyId: $existing->publisherKeyId,
                dbRequirements: $existing->dbRequirements,
                migrationNamespace: $existing->migrationNamespace,
                lastRequestId: $existing->lastRequestId,
                residue: $existing->residue,
                lastErrorCode: null,
            );
            $this->markObjectsState($app, OwnershipRecord::STATE_RETAINED);
            $this->save();
        }
    }

    public function saveRecord(PluginRecord $record, ?int $expectedStateVersion = null): PluginRecord
    {
        $existing = $this->records[$record->code] ?? null;
        if ($existing !== null && $expectedStateVersion !== null && $existing->stateVersion !== $expectedStateVersion) {
            throw new LifecycleException(ErrorCodeRegistry::STALE_VERSION, 'state', [$record->code]);
        }
        $nextVer = $existing !== null ? max($existing->stateVersion + 1, $record->stateVersion) : max(1, $record->stateVersion);
        $stored = new PluginRecord(
            code: $record->code,
            name: $record->name,
            version: $record->version,
            state: $record->state,
            resumeState: $record->resumeState,
            desiredState: $record->desiredState,
            stateVersion: $nextVer,
            activeReleaseId: $record->activeReleaseId,
            pendingReleaseId: $record->pendingReleaseId,
            manifestSha256: $record->manifestSha256,
            packageSha256: $record->packageSha256,
            publisherKeyId: $record->publisherKeyId,
            dbRequirements: $record->dbRequirements,
            migrationNamespace: $record->migrationNamespace,
            lastRequestId: $record->lastRequestId,
            residue: $record->residue,
            lastErrorCode: $record->lastErrorCode,
        );
        $this->records[$record->code] = $stored;
        $this->save();

        return $stored;
    }

    /** @param array<string, mixed> $patch */
    public function transitionState(
        string $app,
        PluginState $target,
        array $patch = [],
        ?int $expectedStateVersion = null,
        ?LifecycleTask $auditTask = null,
    ): PluginRecord {
        $existing = $this->records[$app] ?? null;
        if ($existing === null) {
            if ($target !== PluginState::Installing) {
                throw new LifecycleException(ErrorCodeRegistry::PLUGIN_NOT_INSTALLED, 'state', [$app]);
            }
            $base = new PluginRecord(
                code: $app,
                name: is_string($patch['name'] ?? null) ? $patch['name'] : $app,
                version: is_string($patch['version'] ?? null) ? $patch['version'] : '0.0.0',
                state: PluginState::Installing,
                desiredState: PluginState::Disabled,
                stateVersion: 1,
                manifestSha256: is_string($patch['manifest_sha256'] ?? null) ? $patch['manifest_sha256'] : '',
            );

            return $this->saveRecord($this->applyPatch($base, $target, $patch));
        }

        if ($existing->state !== $target && !$existing->state->canTransitionTo($target)) {
            throw new LifecycleException(
                ErrorCodeRegistry::PLUGIN_STATE_INVALID,
                'state',
                [$app . ': ' . $existing->state->value . ' -> ' . $target->value],
            );
        }
        if ($expectedStateVersion !== null && $existing->stateVersion !== $expectedStateVersion) {
            throw new LifecycleException(ErrorCodeRegistry::STALE_VERSION, 'state', [$app]);
        }

        return $this->saveRecord($this->applyPatch($existing, $target, $patch));
    }

    /** @param list<OwnershipRecord> $entries */
    public function recordOwnership(string $app, array $entries): void
    {
        foreach ($entries as $entry) {
            if ($entry->pluginCode !== $app) {
                throw new LifecycleException(
                    ErrorCodeRegistry::PLUGIN_OWNERSHIP_VIOLATION,
                    'ownership',
                    [$entry->objectName . ' != ' . $app],
                );
            }
            $key = $entry->uniqueKey();
            $current = $this->ownership[$key] ?? null;
            if ($current !== null && $current->pluginCode !== $app && $current->ownershipState !== OwnershipRecord::STATE_PURGED) {
                throw new LifecycleException(
                    ErrorCodeRegistry::PLUGIN_OWNERSHIP_VIOLATION,
                    'ownership',
                    [$entry->objectName . ' owned by ' . $current->pluginCode],
                );
            }
        }
        foreach ($entries as $entry) {
            $this->ownership[$entry->uniqueKey()] = $entry;
        }
        $this->save();
    }

    /** @return list<OwnershipRecord> */
    public function ownedObjects(string $app): array
    {
        $items = [];
        foreach ($this->ownership as $entry) {
            if ($entry->pluginCode === $app) {
                $items[] = $entry;
            }
        }

        return $items;
    }

    public function markObjectsState(string $app, string $ownershipState): void
    {
        foreach ($this->ownership as $key => $entry) {
            if ($entry->pluginCode === $app) {
                $this->ownership[$key] = $entry->withState($ownershipState);
            }
        }
        $this->save();
    }

    public function purgePlugin(string $app): void
    {
        $this->markObjectsState($app, OwnershipRecord::STATE_PURGED);
        unset($this->records[$app]);
        $this->save();
    }

    /** @param array<string, mixed> $patch */
    private function applyPatch(PluginRecord $base, PluginState $target, array $patch): PluginRecord
    {
        $resume = array_key_exists('resume_state', $patch)
            ? ($patch['resume_state'] instanceof PluginState
                ? $patch['resume_state']
                : (is_string($patch['resume_state']) ? PluginState::tryFromStorage($patch['resume_state']) : null))
            : $base->resumeState;
        $desired = array_key_exists('desired_state', $patch)
            ? ($patch['desired_state'] instanceof PluginState
                ? $patch['desired_state']
                : (is_string($patch['desired_state']) ? (PluginState::tryFromStorage($patch['desired_state']) ?? $base->desiredState) : $base->desiredState))
            : $base->desiredState;
        $dbReqs = $base->dbRequirements;
        if (is_array($patch['database_requirements'] ?? null)) {
            $dbReqs = [];
            foreach ($patch['database_requirements'] as $k => $v) {
                $dbReqs[(string) $k] = $v;
            }
        }
        $residue = $base->residue;
        if (array_key_exists('residue', $patch)) {
            if (is_array($patch['residue'])) {
                $residue = [];
                foreach ($patch['residue'] as $k => $v) {
                    $residue[(string) $k] = $v;
                }
            } else {
                $residue = null;
            }
        }

        return new PluginRecord(
            code: $base->code,
            name: is_string($patch['name'] ?? null) ? $patch['name'] : $base->name,
            version: is_string($patch['version'] ?? null) ? $patch['version'] : $base->version,
            state: $target,
            resumeState: $resume,
            desiredState: $desired,
            stateVersion: $base->stateVersion + 1,
            activeReleaseId: array_key_exists('active_release_id', $patch)
                ? (is_string($patch['active_release_id']) ? $patch['active_release_id'] : null)
                : $base->activeReleaseId,
            pendingReleaseId: array_key_exists('pending_release_id', $patch)
                ? (is_string($patch['pending_release_id']) ? $patch['pending_release_id'] : null)
                : $base->pendingReleaseId,
            manifestSha256: is_string($patch['manifest_sha256'] ?? null) ? $patch['manifest_sha256'] : $base->manifestSha256,
            packageSha256: array_key_exists('package_sha256', $patch)
                ? (is_string($patch['package_sha256']) ? $patch['package_sha256'] : null)
                : $base->packageSha256,
            publisherKeyId: array_key_exists('publisher_key_id', $patch)
                ? (is_string($patch['publisher_key_id']) ? $patch['publisher_key_id'] : null)
                : $base->publisherKeyId,
            dbRequirements: $dbReqs,
            migrationNamespace: array_key_exists('migration_namespace', $patch)
                ? (is_string($patch['migration_namespace']) ? $patch['migration_namespace'] : null)
                : $base->migrationNamespace,
            lastRequestId: array_key_exists('last_request_id', $patch)
                ? (is_numeric($patch['last_request_id']) ? (int) $patch['last_request_id'] : null)
                : $base->lastRequestId,
            residue: $residue,
            lastErrorCode: array_key_exists('last_error_code', $patch)
                ? (is_string($patch['last_error_code']) ? $patch['last_error_code'] : null)
                : $base->lastErrorCode,
        );
    }

    /** @param array<array-key, mixed> $decoded */
    private function hydrateFromJson(array $decoded): void
    {
        if (isset($decoded['plugins']) && is_array($decoded['plugins'])) {
            foreach ($decoded['plugins'] as $app => $row) {
                if (is_array($row)) {
                    $map = [];
                    foreach ($row as $k => $v) {
                        $map[(string) $k] = $v;
                    }
                    $this->records[(string) $app] = PluginRecord::fromArray((string) $app, $map);
                }
            }
            if (isset($decoded['ownership']) && is_array($decoded['ownership'])) {
                foreach ($decoded['ownership'] as $row) {
                    if (is_array($row)) {
                        $map = [];
                        foreach ($row as $k => $v) {
                            $map[(string) $k] = $v;
                        }
                        $entry = OwnershipRecord::fromArray($map);
                        if ($entry->objectName !== '') {
                            $this->ownership[$entry->uniqueKey()] = $entry;
                        }
                    }
                }
            }

            return;
        }
        // 兼容旧格式：{app: {version, state}}
        foreach ($decoded as $app => $row) {
            if (is_array($row) && is_string($row['version'] ?? null) && is_string($row['state'] ?? null)) {
                $map = [];
                foreach ($row as $k => $v) {
                    $map[(string) $k] = $v;
                }
                $this->records[(string) $app] = PluginRecord::fromArray((string) $app, $map);
            }
        }
    }

    /** 先写临时文件再原子改名：进程死在半途也不会留下半个账本；写失败要抛出来。 */
    private function save(): void
    {
        if ($this->stateFile === null) {
            return;
        }
        $plugins = [];
        foreach ($this->records as $app => $record) {
            $plugins[$app] = $record->toArray();
        }
        $ownership = [];
        foreach ($this->ownership as $entry) {
            $ownership[] = $entry->toArray();
        }
        $encoded = json_encode(['plugins' => $plugins, 'ownership' => $ownership], JSON_UNESCAPED_SLASHES);
        if (!is_string($encoded)) {
            throw new \RuntimeException('无法编码演练账本');
        }
        $stagingFile = $this->stateFile . '.staging-' . getmypid();
        if (file_put_contents($stagingFile, $encoded) === false || !rename($stagingFile, $this->stateFile)) {
            throw new \RuntimeException('无法写演练账本：' . $this->stateFile);
        }
    }
}
