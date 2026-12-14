<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Module\SandIam;

use PHPUnit\Framework\TestCase;
use Sandadmin\Infra\Auth\IamTokenBoundary;

/** 跨体系护栏只按声明识别，不信任 payload 内容。 */
final class IamTokenBoundaryTest extends TestCase
{
    public function testRecognizesIamAccessTokenShape(): void
    {
        $payload = strtr(base64_encode((string) json_encode(['typ' => 'iam_access', 'aud' => 'sandiam'])), '+/', '-_');
        $token = 'header.' . $payload . '.signature';

        self::assertTrue(IamTokenBoundary::isSandIamCredential($token));
    }

    public function testRejectsOpaqueAndOtherTokens(): void
    {
        self::assertFalse(IamTokenBoundary::isSandIamCredential('dev-platform-token'));
        $payload = strtr(base64_encode((string) json_encode(['typ' => 'admin_access', 'aud' => 'sandadmin'])), '+/', '-_');
        self::assertFalse(IamTokenBoundary::isSandIamCredential('header.' . $payload . '.signature'));
    }
}
