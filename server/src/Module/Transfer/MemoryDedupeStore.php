<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Transfer;

/** 内存幂等存储只供测试与开发替身使用；生产实现必须用唯一约束原子认领。 */
final class MemoryDedupeStore implements ImportDedupeStore
{
    /** @var array<string, true> */
    private array $keys = [];

    public function claim(string $orgKey, string $kind, string $hash): bool
    {
        $id = $orgKey . "\x1F" . $kind . "\x1F" . $hash;
        if (isset($this->keys[$id])) {
            return false;
        }
        $this->keys[$id] = true;

        return true;
    }

    public function release(string $orgKey, string $kind, string $hash): void
    {
        unset($this->keys[$orgKey . "\x1F" . $kind . "\x1F" . $hash]);
    }

    public function clear(): void
    {
        $this->keys = [];
    }
}
