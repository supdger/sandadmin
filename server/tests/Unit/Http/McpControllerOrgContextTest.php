<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Http;

use PHPUnit\Framework\TestCase;
use Sandadmin\Http\McpController;
use Sandadmin\Http\OrgContextStore;
use support\Response;

/** MCP 组织上下文只在单次协议调用内有效，结束后不能残留到常驻 worker。 */
final class McpControllerOrgContextTest extends TestCase
{
    public function testSingleOrgContextIsBoundInsideCallAndClearedAfterwards(): void
    {
        $controller = new McpController();
        $store = new OrgContextStore();
        self::assertFalse($store->has());

        $response = $this->invokeWithinSingleOrg($controller, static function () use ($store): Response {
            self::assertSame(1, $store->requireCurrent()->org()->orgId());

            return new Response(204);
        });

        self::assertSame(204, $response->getStatusCode());
        self::assertFalse($store->has());
    }

    public function testSingleOrgContextIsClearedWhenCallFails(): void
    {
        $controller = new McpController();
        $store = new OrgContextStore();

        try {
            $this->invokeWithinSingleOrg($controller, static function (): Response {
                throw new \RuntimeException('probe failure');
            });
            self::fail('调用失败必须继续外抛');
        } catch (\RuntimeException $error) {
            self::assertSame('probe failure', $error->getMessage());
        }
        self::assertFalse($store->has());
    }

    /** @param \Closure(): Response $work */
    private function invokeWithinSingleOrg(McpController $controller, \Closure $work): Response
    {
        $method = new \ReflectionMethod(McpController::class, 'withinSingleOrg');
        $result = $method->invoke($controller, 'req-mcp-org', $work);
        if (!$result instanceof Response) {
            throw new \RuntimeException('MCP 组织上下文调用必须返回 Response');
        }

        return $result;
    }
}
