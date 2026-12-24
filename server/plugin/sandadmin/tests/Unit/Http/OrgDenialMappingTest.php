<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Http;

use Sandadmin\Http\FileController;
use PHPUnit\Framework\TestCase;
use Sandadmin\Contract\Generated\ErrorCodeRegistry;
use Sandadmin\Http\PluginStreamController;
use Sandadmin\Http\TaskController;
use Sandadmin\Module\Org\OrgException;
use support\Response;

/** 待改密拒绝属于业务 403，文件与任务控制器不能把它吞成 500。 */
final class OrgDenialMappingTest extends TestCase
{
    public function testFileControllerMapsPasswordChangeDenialToForbidden(): void
    {
        $response = $this->exceptionResponse(new FileController(), OrgException::passwordChangeRequired());

        self::assertSame(403, $response->getStatusCode());
        $body = json_decode($response->rawBody(), true);
        self::assertIsArray($body);
        self::assertSame(ErrorCodeRegistry::PERMISSION_DENIED, $body['code'] ?? null);
        self::assertSame('请先修改密码，再继续使用其他功能', $body['message'] ?? null);
    }

    public function testTaskControllerMapsPasswordChangeDenialToForbidden(): void
    {
        $response = $this->exceptionResponse(new TaskController(), OrgException::passwordChangeRequired());

        self::assertSame(403, $response->getStatusCode());
        $body = json_decode($response->rawBody(), true);
        self::assertIsArray($body);
        self::assertSame(ErrorCodeRegistry::PERMISSION_DENIED, $body['code'] ?? null);
        self::assertSame('请先修改密码，再继续使用其他功能', $body['message'] ?? null);
    }

    public function testPluginStreamControllerMapsPasswordChangeDenialToForbidden(): void
    {
        $response = $this->exceptionResponse(new PluginStreamController(), OrgException::passwordChangeRequired());

        self::assertSame(403, $response->getStatusCode());
        $body = json_decode($response->rawBody(), true);
        self::assertIsArray($body);
        self::assertSame(ErrorCodeRegistry::PERMISSION_DENIED, $body['code'] ?? null);
        self::assertSame('请先修改密码，再继续使用其他功能', $body['message'] ?? null);
    }

    private function exceptionResponse(object $controller, OrgException $error): Response
    {
        $method = new \ReflectionMethod($controller, 'unexpected');
        $method->setAccessible(true);
        $response = $method->invoke($controller, $error, 'req-org-exception');
        self::assertInstanceOf(Response::class, $response);

        return $response;
    }
}
