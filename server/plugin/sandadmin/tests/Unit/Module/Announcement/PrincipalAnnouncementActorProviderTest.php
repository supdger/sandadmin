<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Module\Announcement;

use PHPUnit\Framework\TestCase;
use Sandadmin\Http\PrincipalProvider;
use Sandadmin\Module\Announcement\PrincipalAnnouncementActorProvider;
use Sandadmin\Module\Org\OrgActor;
use support\Request;

final class PrincipalAnnouncementActorProviderTest extends TestCase
{
    public function testMapsAuthenticatedPrincipalToAnnouncementActor(): void
    {
        $provider = new PrincipalAnnouncementActorProvider(self::principal(new OrgActor(7, '张三', 3, false, ['system:announcement:index'])));

        $actor = $provider->actor(self::request());

        self::assertNotNull($actor);
        self::assertSame(7, $actor->userId);
        self::assertSame('张三', $actor->name);
        self::assertSame(3, $actor->deptId);
        self::assertTrue($actor->can('system:announcement:index'));
        self::assertFalse($actor->isSuper);
    }

    public function testSuperPrincipalKeepsSuperPermission(): void
    {
        $provider = new PrincipalAnnouncementActorProvider(self::principal(new OrgActor(7, '张三', null, true, [])));

        $actor = $provider->actor(self::request());

        self::assertNotNull($actor);
        self::assertTrue($actor->can('system:announcement:delete'));
    }

    public function testMissingOrInvalidPrincipalFailsClosed(): void
    {
        self::assertNull((new PrincipalAnnouncementActorProvider(self::principal(null)))->actor(self::request()));
        self::assertNull((new PrincipalAnnouncementActorProvider(self::principal(new OrgActor(0, '', null, false, []))))->actor(self::request()));
    }

    private static function principal(?OrgActor $actor): PrincipalProvider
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

    private static function request(): Request
    {
        return new Request("GET /api/admin/v1/notifications/unread-count HTTP/1.1\r\nHost: example.test\r\n\r\n");
    }
}
