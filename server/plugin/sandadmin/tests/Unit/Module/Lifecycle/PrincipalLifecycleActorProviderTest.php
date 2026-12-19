<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Module\Lifecycle;

use PHPUnit\Framework\TestCase;
use Sandadmin\Contract\Generated\PermissionRegistry;
use Sandadmin\Http\PrincipalProvider;
use Sandadmin\Module\Lifecycle\PrincipalLifecycleActorProvider;
use Sandadmin\Module\Org\OrgActor;

final class PrincipalLifecycleActorProviderTest extends TestCase
{
    public function testMapsAuthenticatedPrincipalToLifecycleActor(): void
    {
        $provider = new PrincipalLifecycleActorProvider($this->principal(new OrgActor(7, '张三', 1, false, [])));

        $actor = $provider->actor(new \stdClass());

        self::assertNotNull($actor);
        self::assertSame(7, $actor->userId);
        self::assertFalse($actor->viewAll);
    }

    public function testPluginOrUpdatePermissionCanViewAll(): void
    {
        $provider = new PrincipalLifecycleActorProvider($this->principal(new OrgActor(7, '张三', 1, false, [PermissionRegistry::PLUGIN_INDEX])));

        $actor = $provider->actor(new \stdClass());

        self::assertNotNull($actor);
        self::assertTrue($actor->viewAll);
    }

    public function testSuperPrincipalCanViewAll(): void
    {
        $provider = new PrincipalLifecycleActorProvider($this->principal(new OrgActor(7, '张三', 1, true, [])));

        $actor = $provider->actor(new \stdClass());

        self::assertNotNull($actor);
        self::assertTrue($actor->viewAll);
    }

    public function testMissingOrInvalidPrincipalFailsClosed(): void
    {
        self::assertNull((new PrincipalLifecycleActorProvider($this->principal(null)))->actor(new \stdClass()));
        self::assertNull((new PrincipalLifecycleActorProvider($this->principal(new OrgActor(0, '系统', null, false, []))))->actor(new \stdClass()));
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
