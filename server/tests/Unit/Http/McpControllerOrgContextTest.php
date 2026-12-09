<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Http;

use PHPUnit\Framework\TestCase;
use Sandadmin\Domain\Mcp\McpIdentity;
use Sandadmin\Domain\Tenancy\DefaultShardResolver;
use Sandadmin\Domain\Tenancy\OrgContextException;
use Sandadmin\Domain\Tenancy\SingleOrgContextProvider;
use Sandadmin\Domain\Tenancy\SingleRequestContext;
use Sandadmin\Http\McpController;
use Sandadmin\Http\OrgContextStore;
use support\Request;

/** MCP 组织上下文只在单次协议调用内有效，结束后不能残留到常驻 worker。 */
final class McpControllerOrgContextTest extends TestCase
{
    public function testSingleOrgContextIsBoundAndClearedAfterwards(): void
    {
        $controller = new McpController(orgProvider: new SingleOrgContextProvider(), shards: new DefaultShardResolver());
        $store = new OrgContextStore();
        self::assertFalse($store->has());

        $context = $this->bindSingleOrg($controller);
        self::assertSame(1, $store->requireCurrent()->org()->orgId());
        self::assertSame($context, $store->requireCurrent());

        $this->clearSingleOrg($controller, $context);
        self::assertFalse($store->has());
    }

    public function testSingleOrgContextIsClearedWhenCallFails(): void
    {
        $controller = new McpController(orgProvider: new SingleOrgContextProvider(), shards: new DefaultShardResolver());
        $store = new OrgContextStore();
        $context = $this->bindSingleOrg($controller);

        try {
            try {
                throw new \RuntimeException('probe failure');
            } finally {
                $this->clearSingleOrg($controller, $context);
            }
        } catch (\RuntimeException $error) {
            self::assertSame('probe failure', $error->getMessage());
        }
        self::assertFalse($store->has());
    }

    public function testSingleOrgContextRejectsNestedBinding(): void
    {
        $controller = new McpController(orgProvider: new SingleOrgContextProvider(), shards: new DefaultShardResolver());
        $context = $this->bindSingleOrg($controller);

        try {
            $this->bindSingleOrg($controller);
            self::fail('同一次请求里不允许嵌套绑定组织上下文');
        } catch (\RuntimeException $error) {
            self::assertSame('organization context is already bound', $error->getMessage());
        } finally {
            $this->clearSingleOrg($controller, $context);
        }
    }

    public function testMachineSubjectThatCannotBindAUserIsRejected(): void
    {
        $controller = new McpController(orgProvider: new SingleOrgContextProvider(), shards: new DefaultShardResolver());
        $method = new \ReflectionMethod(McpController::class, 'bindMachineOrg');
        $request = new Request("POST /api/admin/mcp HTTP/1.1\r\nHost: example.test\r\n\r\n");

        $this->expectException(OrgContextException::class);
        $method->invoke($controller, new McpIdentity('machine-without-user', 'api-token-test', ['mcp'], []), $request, 'req-mcp-org');
    }

    private function bindSingleOrg(McpController $controller): SingleRequestContext
    {
        $method = new \ReflectionMethod(McpController::class, 'bindMachineOrg');
        $request = new Request("POST /api/admin/mcp HTTP/1.1\r\nHost: example.test\r\n\r\n");
        $result = $method->invoke($controller, new McpIdentity('user:7', 'api-token-test', ['mcp'], []), $request, 'req-mcp-org');
        if (!$result instanceof SingleRequestContext) {
            throw new \RuntimeException('MCP 组织上下文绑定必须返回 SingleRequestContext');
        }

        return $result;
    }

    private function clearSingleOrg(McpController $controller, SingleRequestContext $context): void
    {
        $method = new \ReflectionMethod(McpController::class, 'clearSingleOrg');
        $method->invoke($controller, $context);
    }
}
