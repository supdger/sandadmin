<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Package;

/**
 * sand_system_plugin 完整持久记录（覆盖 N01 扩展字段）。
 */
final readonly class PluginRecord
{
    /**
     * @param array<string, mixed> $dbRequirements
     * @param array<string, mixed>|null $residue
     */
    public function __construct(
        public string $code,
        public string $name,
        public string $version,
        public PluginState $state,
        public ?PluginState $resumeState = null,
        public PluginState $desiredState = PluginState::Disabled,
        public int $stateVersion = 1,
        public ?string $activeReleaseId = null,
        public ?string $pendingReleaseId = null,
        public string $manifestSha256 = '',
        public ?string $packageSha256 = null,
        public ?string $publisherKeyId = null,
        public array $dbRequirements = [],
        public ?string $migrationNamespace = null,
        public ?int $lastRequestId = null,
        public ?array $residue = null,
        public ?string $lastErrorCode = null,
    ) {
    }

    public function installedVersion(): ?string
    {
        return $this->state->isInstalled() ? $this->version : null;
    }

    public function enabledVersion(): ?string
    {
        return $this->state->isExecutable() ? $this->version : null;
    }

    public function isExecutable(): bool
    {
        return $this->state->isExecutable();
    }

    /**
     * 换到目标状态并套用列补丁；代次加一。
     *
     * @param array<string, mixed> $patch
     */
    public function patched(PluginState $target, array $patch): self
    {
        $resume = array_key_exists('resume_state', $patch)
            ? ($patch['resume_state'] instanceof PluginState
                ? $patch['resume_state']
                : (is_string($patch['resume_state']) ? PluginState::tryFromStorage($patch['resume_state']) : null))
            : $this->resumeState;
        $desired = array_key_exists('desired_state', $patch)
            ? ($patch['desired_state'] instanceof PluginState
                ? $patch['desired_state']
                : (is_string($patch['desired_state']) ? (PluginState::tryFromStorage($patch['desired_state']) ?? $this->desiredState) : $this->desiredState))
            : $this->desiredState;
        $dbReqs = $this->dbRequirements;
        if (is_array($patch['database_requirements'] ?? null)) {
            $dbReqs = [];
            foreach ($patch['database_requirements'] as $k => $v) {
                $dbReqs[(string) $k] = $v;
            }
        }
        $residue = $this->residue;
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

        return new self(
            code: $this->code,
            name: is_string($patch['name'] ?? null) ? $patch['name'] : $this->name,
            version: is_string($patch['version'] ?? null) ? $patch['version'] : $this->version,
            state: $target,
            resumeState: $resume,
            desiredState: $desired,
            stateVersion: $this->stateVersion + 1,
            activeReleaseId: array_key_exists('active_release_id', $patch)
                ? (is_string($patch['active_release_id']) ? $patch['active_release_id'] : null)
                : $this->activeReleaseId,
            pendingReleaseId: array_key_exists('pending_release_id', $patch)
                ? (is_string($patch['pending_release_id']) ? $patch['pending_release_id'] : null)
                : $this->pendingReleaseId,
            manifestSha256: is_string($patch['manifest_sha256'] ?? null) ? $patch['manifest_sha256'] : $this->manifestSha256,
            packageSha256: array_key_exists('package_sha256', $patch)
                ? (is_string($patch['package_sha256']) ? $patch['package_sha256'] : null)
                : $this->packageSha256,
            publisherKeyId: array_key_exists('publisher_key_id', $patch)
                ? (is_string($patch['publisher_key_id']) ? $patch['publisher_key_id'] : null)
                : $this->publisherKeyId,
            dbRequirements: $dbReqs,
            migrationNamespace: array_key_exists('migration_namespace', $patch)
                ? (is_string($patch['migration_namespace']) ? $patch['migration_namespace'] : null)
                : $this->migrationNamespace,
            lastRequestId: array_key_exists('last_request_id', $patch)
                ? (is_numeric($patch['last_request_id']) ? (int) $patch['last_request_id'] : null)
                : $this->lastRequestId,
            residue: $residue,
            lastErrorCode: array_key_exists('last_error_code', $patch)
                ? (is_string($patch['last_error_code']) ? $patch['last_error_code'] : null)
                : $this->lastErrorCode,
        );
    }

    /** 写入账本并得到确定代次后的副本。 */
    public function withStateVersion(int $stateVersion): self
    {
        return self::fromArray($this->code, ['state_version' => $stateVersion] + $this->toArray());
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'code' => $this->code,
            'name' => $this->name,
            'version' => $this->version,
            'state' => $this->state->value,
            'resume_state' => $this->resumeState?->value,
            'desired_state' => $this->desiredState->value,
            'state_version' => $this->stateVersion,
            'active_release_id' => $this->activeReleaseId,
            'pending_release_id' => $this->pendingReleaseId,
            'manifest_sha256' => $this->manifestSha256,
            'package_sha256' => $this->packageSha256,
            'publisher_key_id' => $this->publisherKeyId,
            'database_requirements' => $this->dbRequirements,
            'migration_namespace' => $this->migrationNamespace,
            'last_request_id' => $this->lastRequestId,
            'residue' => $this->residue,
            'last_error_code' => $this->lastErrorCode,
        ];
    }

    /** @param array<string, mixed> $row */
    public static function fromArray(string $code, array $row): self
    {
        $stateRaw = is_string($row['state'] ?? null) ? $row['state'] : PluginState::Disabled->value;
        $state = PluginState::tryFromStorage($stateRaw) ?? PluginState::Broken;
        $resumeRaw = is_string($row['resume_state'] ?? null) ? $row['resume_state'] : null;
        $desiredRaw = is_string($row['desired_state'] ?? null) ? $row['desired_state'] : null;
        $dbReqs = self::decodeMap($row['database_requirements'] ?? null);
        $residue = self::decodeNullableMap($row['residue'] ?? null);
        $stateVer = is_numeric($row['state_version'] ?? null) ? (int) $row['state_version'] : 1;
        $lastReq = is_numeric($row['last_request_id'] ?? null) ? (int) $row['last_request_id'] : null;

        return new self(
            code: $code,
            name: is_string($row['name'] ?? null) && $row['name'] !== '' ? $row['name'] : $code,
            version: is_string($row['version'] ?? null) ? $row['version'] : '0.0.0',
            state: $state,
            resumeState: $resumeRaw !== null ? PluginState::tryFromStorage($resumeRaw) : null,
            desiredState: $desiredRaw !== null
                ? (PluginState::tryFromStorage($desiredRaw) ?? $state)
                : ($state === PluginState::Enabled ? PluginState::Enabled : PluginState::Disabled),
            stateVersion: max(1, $stateVer),
            activeReleaseId: is_string($row['active_release_id'] ?? null) ? $row['active_release_id'] : null,
            pendingReleaseId: is_string($row['pending_release_id'] ?? null) ? $row['pending_release_id'] : null,
            manifestSha256: is_string($row['manifest_sha256'] ?? null) ? $row['manifest_sha256'] : '',
            packageSha256: is_string($row['package_sha256'] ?? null) ? $row['package_sha256'] : null,
            publisherKeyId: is_string($row['publisher_key_id'] ?? null) ? $row['publisher_key_id'] : null,
            dbRequirements: $dbReqs,
            migrationNamespace: is_string($row['migration_namespace'] ?? null) ? $row['migration_namespace'] : null,
            lastRequestId: $lastReq,
            residue: $residue,
            lastErrorCode: is_string($row['last_error_code'] ?? null) ? $row['last_error_code'] : null,
        );
    }

    /** @return array<string, mixed> */
    private static function decodeMap(mixed $value): array
    {
        if (is_array($value)) {
            $out = [];
            foreach ($value as $k => $v) {
                $out[(string) $k] = $v;
            }

            return $out;
        }
        if (is_string($value) && $value !== '') {
            $decoded = json_decode($value, true);
            if (is_array($decoded)) {
                $out = [];
                foreach ($decoded as $k => $v) {
                    $out[(string) $k] = $v;
                }

                return $out;
            }
        }

        return [];
    }

    /** @return array<string, mixed>|null */
    private static function decodeNullableMap(mixed $value): ?array
    {
        if ($value === null || $value === '') {
            return null;
        }

        return self::decodeMap($value);
    }
}
