<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Support\Ai;

use Sandadmin\Domain\Ai\AiPermissionProbe;

final class FakePermissionProbe implements AiPermissionProbe
{
    /** @var array<string, true> */
    private array $members = [];

    /** @var array<string, true> */
    private array $grants = [];

    public function addMember(int $orgId, int $actorId): void
    {
        $this->members[$orgId . ':' . $actorId] = true;
    }

    public function grant(int $orgId, int $actorId, string $permission): void
    {
        $this->grants[$orgId . ':' . $actorId . ':' . $permission] = true;
    }

    public function inOrg(int $orgId, int $actorId): bool
    {
        return isset($this->members[$orgId . ':' . $actorId]);
    }

    public function hasPermission(int $orgId, int $actorId, string $permission): bool
    {
        return isset($this->grants[$orgId . ':' . $actorId . ':' . $permission]);
    }
}
