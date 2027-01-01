<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Package;

use Sandadmin\Contract\Generated\ErrorCodeRegistry;

/**
 * 内存版账本：不传 stateFile 时进程退出即丢，只作占位；
 * 传入 stateFile 后按 JSON 落盘，tools/package-ops --registry memory
 * 的无库演练靠它把装/升/启/停/卸/恢复的状态跨命令进程连起来，不能当真实登记用。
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

    /** @return list<string> */
    public function occupiedApps(): array
    {
        $apps = array_keys($this->records);
        sort($apps, SORT_STRING);

        return $apps;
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

    public function beginUpgrade(string $app, PluginSnapshot $snapshot): void
    {
        $resume = self::stableState($app, $snapshot);
        $existing = $this->records[$app] ?? null;
        if ($existing === null || $snapshot->stateVersion === null
            || $existing->state !== $resume || $existing->desiredState->value !== $snapshot->desiredState
            || $existing->version !== $snapshot->version || $existing->manifestSha256 !== $snapshot->manifestSha256
            || $existing->stateVersion !== $snapshot->stateVersion || $existing->resumeState !== null) {
            throw new PluginRegistryConflictException(PackageText::message('registry_restore_conflict', ['app' => $app]));
        }
        $this->store($existing->patched(PluginState::Upgrading, ['resume_state' => $resume]));
    }

    public function finishUpgrade(string $app, PluginSnapshot $snapshot, string $version, string $manifestSha256): void
    {
        $resume = self::stableState($app, $snapshot);
        $existing = $this->records[$app] ?? null;
        $targetMatches = $existing !== null && $existing->version === $version && $existing->manifestSha256 === $manifestSha256;
        if ($targetMatches && $existing->state !== PluginState::Upgrading && $existing->resumeState === null) {
            return;
        }
        if (!$targetMatches || $existing->state !== PluginState::Upgrading || $existing->resumeState !== $resume) {
            throw new PluginRegistryConflictException(PackageText::message('registry_restore_conflict', ['app' => $app]));
        }
        $this->store($existing->patched($resume, ['desired_state' => $snapshot->desiredState, 'resume_state' => null]));
    }

    public function recordInstall(string $app, string $name, string $version, string $manifestSha256): void
    {
        $columns = ['name' => $name, 'version' => $version, 'manifest_sha256' => $manifestSha256, 'migration_namespace' => $app];
        $existing = $this->records[$app] ?? null;
        if ($existing === null) {
            $this->store(PluginRecord::fromArray($app, $columns + ['state' => PluginState::Disabled->value]));
        } elseif ($existing->state === PluginState::Uninstalled) {
            $this->store($existing->patched(PluginState::Disabled, ['desired_state' => PluginState::Disabled] + $columns));
        } else {
            $this->store($existing->patched($existing->state, $columns));
        }
    }

    public function recordEnable(string $app, ?int $expectedStateVersion = null): void
    {
        $existing = $this->records[$app] ?? null;
        if ($existing?->state === PluginState::Disabled
            && ($expectedStateVersion === null || $existing->stateVersion === $expectedStateVersion)) {
            $this->store($existing->patched(PluginState::Enabled, ['desired_state' => PluginState::Enabled]));
        }
    }

    public function recordDisable(string $app): void
    {
        $existing = $this->records[$app] ?? null;
        if ($existing?->state === PluginState::Enabled) {
            $this->store($existing->patched(PluginState::Disabled, ['desired_state' => PluginState::Disabled]));
        }
    }

    public function recordUninstall(string $app, bool $purge, ?LifecycleLease $lease = null): void
    {
        if ($purge) {
            unset($this->records[$app]);
            $this->save();

            return;
        }
        $existing = $this->records[$app] ?? null;
        if ($existing !== null) {
            $this->store($existing->patched(PluginState::Uninstalled, [
                'resume_state' => null,
                'desired_state' => PluginState::Disabled,
                'active_release_id' => null,
                'pending_release_id' => null,
                'last_error_code' => null,
            ]));
            $this->markObjectsState($app, OwnershipRecord::STATE_RETAINED);
        }
    }

    public function snapshot(string $app): ?PluginSnapshot
    {
        $record = $this->records[$app] ?? null;

        return $record === null ? null : new PluginSnapshot(
            $record->name,
            $record->version,
            $record->manifestSha256,
            $record->state->value,
            $record->desiredState->value,
            null,
            $record->stateVersion,
            $record->resumeState?->value,
            $record,
        );
    }

    public function restore(string $app, PluginSnapshot $snapshot, ?int $expectedStateVersion = null, ?LifecycleLease $lease = null): void
    {
        $existing = $this->records[$app] ?? null;
        if ($existing === null) {
            return;
        }
        if ($expectedStateVersion !== null && $existing->stateVersion !== $expectedStateVersion) {
            throw new PluginRegistryConflictException(PackageText::message('registry_restore_conflict', ['app' => $app]));
        }
        $restored = PluginRecord::fromArray($app, [
            'name' => $snapshot->name,
            'version' => $snapshot->version,
            'manifest_sha256' => $snapshot->manifestSha256,
            'state' => $snapshot->state,
            'desired_state' => $snapshot->desiredState,
            'resume_state' => $snapshot->resumeState,
        ] + ($snapshot->record ?? $existing)->toArray());
        $this->store($restored->withStateVersion($existing->stateVersion + 1));
        $this->markObjectsState($app, $restored->state === PluginState::Uninstalled ? OwnershipRecord::STATE_RETAINED : OwnershipRecord::STATE_ACTIVE);
    }

    public function saveRecord(PluginRecord $record, ?LifecycleLease $lease = null, ?int $expectedStateVersion = null, ?PluginState $expectedState = null): PluginRecord
    {
        $existing = $this->records[$record->code] ?? null;

        return $this->store($record->withStateVersion(max(($existing->stateVersion ?? 0) + 1, $record->stateVersion)));
    }

    private function store(PluginRecord $record): PluginRecord
    {
        $this->records[$record->code] = $record;
        $this->save();

        return $record;
    }

    /** @param array<string, mixed> $patch */
    public function transitionState(string $app, PluginState $target, array $patch = [], ?LifecycleLease $lease = null): PluginRecord
    {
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

            return $this->saveRecord($base->patched($target, $patch));
        }

        if ($existing->state !== $target && !$existing->state->canTransitionTo($target)) {
            throw new LifecycleException(
                ErrorCodeRegistry::PLUGIN_STATE_INVALID,
                'state',
                [$app . ': ' . $existing->state->value . ' -> ' . $target->value],
            );
        }

        return $this->saveRecord($existing->patched($target, $patch));
    }

    /** @param list<OwnershipRecord> $entries */
    public function recordOwnership(string $app, array $entries, ?LifecycleLease $lease = null): void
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

    public function markObjectsState(string $app, string $ownershipState, ?LifecycleLease $lease = null): void
    {
        foreach ($this->ownership as $key => $entry) {
            if ($entry->pluginCode === $app && $entry->ownershipState !== OwnershipRecord::STATE_PURGED) {
                $this->ownership[$key] = $entry->withState($ownershipState);
            }
        }
        $this->save();
    }

    public function purgePlugin(string $app, ?LifecycleLease $lease = null): void
    {
        $this->markObjectsState($app, OwnershipRecord::STATE_PURGED);
        unset($this->records[$app]);
        $this->save();
    }

    /** @param array<array-key, mixed> $decoded */
    private function hydrateFromJson(array $decoded): void
    {
        foreach ($decoded as $app => $row) {
            if (!is_array($row) || !is_string($row['version'] ?? null) || !is_string($row['state'] ?? null)) {
                continue;
            }
            $columns = ['manifest_sha256' => $row['sha256'] ?? ''];
            foreach ($row as $key => $value) {
                $columns[(string) $key] = $value;
            }
            $this->records[(string) $app] = PluginRecord::fromArray((string) $app, $columns);
            foreach (is_array($row['objects'] ?? null) ? $row['objects'] : [] as $object) {
                $columns = [];
                foreach (is_array($object) ? $object : [] as $key => $value) {
                    $columns[(string) $key] = $value;
                }
                $entry = OwnershipRecord::fromArray($columns);
                if ($entry->objectName !== '') {
                    $this->ownership[$entry->uniqueKey()] = $entry;
                }
            }
        }
    }

    private static function stableState(string $app, PluginSnapshot $snapshot): PluginState
    {
        if (in_array($snapshot->state, ['enabled', 'installed'], true) && $snapshot->desiredState === 'enabled') {
            return PluginState::Enabled;
        }
        if ($snapshot->state === 'disabled' && $snapshot->desiredState === 'disabled') {
            return PluginState::Disabled;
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
        $rows = [];
        foreach ($this->records as $app => $record) {
            $row = $record->toArray();
            $row['sha256'] = $record->manifestSha256;
            unset($row['manifest_sha256']);
            $row['objects'] = array_map(static fn (OwnershipRecord $entry): array => $entry->toArray(), $this->ownedObjects($app));
            $rows[$app] = $row;
        }
        $encoded = json_encode($rows, JSON_UNESCAPED_SLASHES);
        if (!is_string($encoded)) {
            throw new \RuntimeException('无法编码演练账本');
        }
        $stagingFile = $this->stateFile . '.staging-' . getmypid();
        if (file_put_contents($stagingFile, $encoded) === false || !rename($stagingFile, $this->stateFile)) {
            throw new \RuntimeException('无法写演练账本：' . $this->stateFile);
        }
    }
}
