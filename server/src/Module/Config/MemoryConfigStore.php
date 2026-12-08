<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Config;

/** 单进程内存存储，供单元测试与开发替身使用；生产读写在 Infra 层。 */
final class MemoryConfigStore implements ConfigStore
{
    /** @var array<string, array<string, string>> */
    private array $values = [];

    /** @var array<string, int> */
    private array $revisions = [];

    public function read(ConfigScope $scope, string $key): ?string
    {
        return $this->values[$this->scopeId($scope)][$key] ?? null;
    }

    public function write(ConfigScope $scope, string $key, string $encoded): void
    {
        $scopeId = $this->scopeId($scope);
        $this->values[$scopeId][$key] = $encoded;
        $this->revisions[$scopeId] = ($this->revisions[$scopeId] ?? 0) + 1;
    }

    public function remove(ConfigScope $scope, string $key): void
    {
        $scopeId = $this->scopeId($scope);
        unset($this->values[$scopeId][$key]);
        $this->revisions[$scopeId] = ($this->revisions[$scopeId] ?? 0) + 1;
    }

    public function revision(ConfigScope $scope): int
    {
        return $this->revisions[$this->scopeId($scope)] ?? 0;
    }

    public function clear(): void
    {
        $this->values = [];
        $this->revisions = [];
    }

    private function scopeId(ConfigScope $scope): string
    {
        return $scope->layer . ':' . $scope->ownerKey;
    }
}
