<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Support\Ai;

use Sandadmin\Domain\Ai\AiToolAudit;
use Sandadmin\Domain\Ai\AiToolEvent;

final class MemoryToolAudit implements AiToolAudit
{
    /** @var list<AiToolEvent> */
    private array $events = [];

    public function record(AiToolEvent $event): void
    {
        $this->events[] = $event;
    }

    /** @return list<AiToolEvent> */
    public function events(): array
    {
        return $this->events;
    }
}
