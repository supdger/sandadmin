<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Task;

use PHPUnit\Framework\TestCase;
use Sandadmin\Contract\Generated\PermissionRegistry;
use Sandadmin\Http\PrincipalProvider;
use Sandadmin\Module\Org\OrgActor;
use Sandadmin\Task\PrincipalTaskActorProvider;

final class PrincipalTaskActorProviderTest extends TestCase
{
    public function testResolvesUserAndTaskVisibility(): void
    {
        $provider = new PrincipalTaskActorProvider($this->principal(new OrgActor(7, '张三', 1, false, [PermissionRegistry::TASK_INDEX])));

        $actor = $provider->actor(new \stdClass());

        self::assertNotNull($actor);
        self::assertSame(7, $actor->userId);
        self::assertTrue($actor->viewAll);
    }

    public function testSuperUserCanViewAllTasks(): void
    {
        $provider = new PrincipalTaskActorProvider($this->principal(new OrgActor(7, '张三', 1, true, [])));

        $actor = $provider->actor(new \stdClass());

        self::assertNotNull($actor);
        self::assertTrue($actor->viewAll);
    }

    public function testMissingOrInvalidPrincipalStaysClosed(): void
    {
        self::assertNull((new PrincipalTaskActorProvider($this->principal(null)))->actor(new \stdClass()));
        self::assertNull((new PrincipalTaskActorProvider($this->principal(new OrgActor(0, '系统', null, false, []))))->actor(new \stdClass()));
    }

    private function principal(?OrgActor $actor): PrincipalProvider
    {
        return new class($actor) implements PrincipalProvider {
            public function __construct(private readonly ?OrgActor $actor)
            {
            }

            public function resolve(object $request): ?OrgActor
            {
                return $this->actor;
            }
        };
    }
}
