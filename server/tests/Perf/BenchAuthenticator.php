<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Perf;

use Sandadmin\Domain\Auth\AuthenticatedUser;
use Sandadmin\Domain\Auth\Authenticator;
use Sandadmin\Domain\Exception\UnauthenticatedException;

/** 无库鉴权夹具：进程内固定映射，不代表会话表查询成本。 */
final class BenchAuthenticator implements Authenticator
{
    public const TOKEN = 'bench-session-token';

    /** @var array<string, AuthenticatedUser> */
    private readonly array $users;

    public function __construct()
    {
        $this->users = [
            hash('sha256', self::TOKEN) => new AuthenticatedUser('bench-user', 1),
        ];
    }

    public function authenticate(string $token): AuthenticatedUser
    {
        $user = $this->users[hash('sha256', $token)] ?? null;
        if (!$user instanceof AuthenticatedUser) {
            throw new UnauthenticatedException();
        }

        return $user;
    }
}
