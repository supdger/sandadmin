<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Support\Ai;

use Sandadmin\Domain\Runtime\ContextResidueException;
use Sandadmin\Domain\Runtime\ContextStoreInterface;

final class ArrayContextStore implements ContextStoreInterface
{
    /** @var array<string, mixed> */
    private array $items = [];

    public function get(string $key): mixed
    {
        return $this->items[$key] ?? null;
    }

    public function set(string $key, mixed $value): void
    {
        $this->items[$key] = $value;
    }

    public function has(string $key): bool
    {
        return array_key_exists($key, $this->items);
    }

    public function remove(string $key): void
    {
        unset($this->items[$key]);
    }

    public function keys(): array
    {
        $keys = array_keys($this->items);
        sort($keys);

        return $keys;
    }

    public function assertEmpty(): void
    {
        if ($this->items !== []) {
            throw new ContextResidueException($this->keys());
        }
    }
}
