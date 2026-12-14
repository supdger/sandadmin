<?php

declare(strict_types=1);

/**
 * Copyright (c) 2026 青岛沙盒创意网络科技有限公司
 * SPDX-License-Identifier: MIT
 */

namespace Sandadmin\Tests\Support;

use Sandadmin\Domain\Runtime\ContextResidueException;
use Sandadmin\Domain\Runtime\ContextStoreInterface;

final class ArrayContextStore implements ContextStoreInterface
{
    /** @var array<string, mixed> */
    private array $values = [];

    public function get(string $key): mixed
    {
        return $this->values[$key] ?? null;
    }

    public function set(string $key, mixed $value): void
    {
        $this->values[$key] = $value;
    }

    public function has(string $key): bool
    {
        return array_key_exists($key, $this->values);
    }

    public function remove(string $key): void
    {
        unset($this->values[$key]);
    }

    public function keys(): array
    {
        $keys = array_keys($this->values);
        sort($keys);

        return $keys;
    }

    public function assertEmpty(): void
    {
        if ($this->values !== []) {
            throw new ContextResidueException($this->keys());
        }
    }
}
