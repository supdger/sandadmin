<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Support\Ai;

use Sandadmin\Domain\Ai\AiToolContext;
use Sandadmin\Domain\Ai\AiToolHandler;

final class EchoToolHandler implements AiToolHandler
{
    /** @var array<string, mixed> */
    private array $extra;

    /** @var list<array<string, mixed>> */
    private array $calls = [];

    /** @param array<string, mixed> $extra */
    public function __construct(array $extra = [])
    {
        $this->extra = $extra;
    }

    public function handle(AiToolContext $context, array $arguments): array
    {
        $this->calls[] = $arguments;

        return $arguments + $this->extra;
    }

    /** @return list<array<string, mixed>> */
    public function calls(): array
    {
        return $this->calls;
    }
}
