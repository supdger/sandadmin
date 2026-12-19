<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Domain\Exception;

use PHPUnit\Framework\TestCase;
use Sandadmin\Domain\Exception\SessionExpiredException;
use Sandadmin\Domain\Exception\UnauthenticatedException;

final class AuthenticationExceptionCompatibilityTest extends TestCase
{
    public function testConstructorsKeepMessageAndPreviousParameters(): void
    {
        foreach ([SessionExpiredException::class, UnauthenticatedException::class] as $class) {
            $constructor = new \ReflectionMethod($class, '__construct');
            $parameters = $constructor->getParameters();

            self::assertCount(2, $parameters, $class);
            self::assertSame('message', $parameters[0]->getName(), $class);
            self::assertInstanceOf(\ReflectionNamedType::class, $parameters[0]->getType(), $class);
            self::assertSame('string', $parameters[0]->getType()->getName(), $class);
            self::assertTrue($parameters[0]->isDefaultValueAvailable(), $class);
            self::assertSame('previous', $parameters[1]->getName(), $class);
        }
    }

    public function testCustomMessageAndPreviousRemainVisible(): void
    {
        $previous = new \RuntimeException('cause');
        $session = new SessionExpiredException('自定义会话提示', $previous);
        $unauthenticated = new UnauthenticatedException('自定义登录提示', $previous);

        self::assertSame('自定义会话提示', $session->getMessage());
        self::assertSame($previous, $session->getPrevious());
        self::assertSame('自定义登录提示', $unauthenticated->getMessage());
        self::assertSame($previous, $unauthenticated->getPrevious());
    }

    public function testDomainExceptionsDoNotDependOnApplicationErrorText(): void
    {
        $root = dirname(__DIR__, 7);
        foreach ([
            $root . '/server/plugin/sandadmin/src/Domain/Exception/SessionExpiredException.php',
            $root . '/server/plugin/sandadmin/src/Domain/Exception/UnauthenticatedException.php',
            $root . '/server/plugin/sandadmin/src/Domain/File/FileException.php',
        ] as $file) {
            $source = file_get_contents($file);
            self::assertIsString($source);
            self::assertStringNotContainsString('Application\\Error\\ErrorText', $source, $file);
        }
    }
}
