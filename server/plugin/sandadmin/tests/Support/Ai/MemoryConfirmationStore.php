<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Support\Ai;

use Sandadmin\Domain\Ai\AiConfirmationStore;

final class MemoryConfirmationStore implements AiConfirmationStore
{
    /** @var array<string, int> */
    private array $items = [];

    public function put(string $nonceHash, int $expiresAt): void
    {
        $this->items[$nonceHash] = $expiresAt;
    }

    public function consume(string $nonceHash, int $now): bool
    {
        $expiresAt = $this->items[$nonceHash] ?? null;
        if (!is_int($expiresAt) || $expiresAt < $now) {
            return false;
        }
        unset($this->items[$nonceHash]);

        return true;
    }
}
