<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Domain\Auth;

use PHPUnit\Framework\TestCase;
use Sandadmin\Domain\Auth\AuthenticatedUser;
use Sandadmin\Domain\Auth\Authenticator;
use Sandadmin\Domain\Auth\AuthzVersionReader;
use Sandadmin\Domain\Auth\AuthzVersionRefreshTrigger;
use Sandadmin\Domain\Auth\AuthzVersionValidator;
use Sandadmin\Domain\Auth\VersionedAuthenticator;
use Sandadmin\Domain\Exception\SessionExpiredException;

final class AuthzVersionValidatorTest extends TestCase
{
    public function testCurrentVersionPassesWithoutRefresh(): void
    {
        $reader = self::reader(['7' => 4]);
        $trigger = self::trigger();
        $validator = new AuthzVersionValidator($reader, $trigger);

        $validator->assertCurrent(new AuthenticatedUser('7', 4));

        self::assertSame([], $trigger->ids);
    }

    public function testOlderVersionIsRejectedAndRefreshIsTriggered(): void
    {
        $reader = self::reader(['7' => 5]);
        $trigger = self::trigger();
        $validator = new AuthzVersionValidator($reader, $trigger);

        try {
            $validator->assertCurrent(new AuthenticatedUser('7', 4));
            self::fail('旧权限版本不能被放行');
        } catch (SessionExpiredException) {
        }

        self::assertSame(['7'], $trigger->ids);
    }

    public function testMissingOrRegressedVersionFailsClosed(): void
    {
        $trigger = self::trigger();
        $validator = new AuthzVersionValidator(self::reader([]), $trigger);

        $this->expectException(SessionExpiredException::class);
        try {
            $validator->assertCurrent(new AuthenticatedUser('7', 4));
        } finally {
            self::assertSame(['7'], $trigger->ids);
        }
    }

    public function testAuthenticatorDoesNotShareRequestState(): void
    {
        $reader = self::reader(['1' => 2, '2' => 9]);
        $inner = new class implements Authenticator {
            public function authenticate(string $token): AuthenticatedUser
            {
                return $token === 'first' ? new AuthenticatedUser('1', 2) : new AuthenticatedUser('2', 9);
            }
        };
        $authenticator = new VersionedAuthenticator($inner, new AuthzVersionValidator($reader, self::trigger()));

        $first = $authenticator->authenticate('first');
        $second = $authenticator->authenticate('second');

        self::assertSame('1', $first->id);
        self::assertSame('2', $second->id);
        self::assertSame(2, $first->authzVersion);
        self::assertSame(9, $second->authzVersion);
    }

    /** @param array<int, int> $versions */
    private static function reader(array $versions): MapAuthzVersionReader
    {
        return new MapAuthzVersionReader($versions);
    }

    private static function trigger(): RecordingRefreshTrigger
    {
        return new RecordingRefreshTrigger();
    }
}

final class MapAuthzVersionReader implements AuthzVersionReader
{
    /** @param array<int, int> $versions */
    public function __construct(private readonly array $versions)
    {
    }

    public function currentVersion(string $userId): ?int
    {
        return $this->versions[$userId] ?? null;
    }
}

final class RecordingRefreshTrigger implements AuthzVersionRefreshTrigger
{
    /** @var list<string> */
    public array $ids = [];

    public function refresh(string $userId): void
    {
        $this->ids[] = $userId;
    }
}
