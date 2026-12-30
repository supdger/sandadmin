<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Http;

use PHPUnit\Framework\TestCase;
use Sandadmin\Http\Middleware\PluginStateMiddleware;
use Sandadmin\Module\Package\MemoryPluginRegistry;
use Sandadmin\Tests\Support\FileKit;
use Webman\Http\Request;
use Webman\Http\Response;
use Webman\Route\Route;

/** 插件自带路由不经 BizKernel，停用后也必须立即拒绝。 */
final class PluginStateMiddlewareTest extends TestCase
{
    private string $root = '';

    protected function setUp(): void
    {
        $this->root = FileKit::scratchRoot();
        mkdir($this->root . '/sand-legacy', 0700, true);
        mkdir($this->root . '/sandadmin', 0700, true);
        foreach (['sand-legacy', 'sandadmin'] as $app) {
            file_put_contents("{$this->root}/{$app}/handler.php", "<?php\nreturn static fn (): string => 'ran';\n");
        }
    }

    protected function tearDown(): void
    {
        FileKit::removeTree($this->root);
    }

    public function testPluginOwnedHandlersFollowTheLedger(): void
    {
        $registry = new MemoryPluginRegistry();
        $gate = new PluginStateMiddleware($registry, $this->root);
        $byRoute = self::request();
        $byRoute->route = new Route(['GET'], '/legacy', require $this->root . '/sand-legacy/handler.php');
        $byName = self::request();
        $byName->plugin = 'sand-legacy';

        foreach ([$byRoute, $byName] as $request) {
            self::assertSame(403, $this->statusOf($gate, $request), '没有登记的插件不得执行');
            $registry->recordInstall('sand-legacy', 'sand-legacy', '1.0.0', str_repeat('a', 64));
            self::assertSame(200, $this->statusOf($gate, $request));
            $registry->recordUninstall('sand-legacy', false);
            self::assertSame(403, $this->statusOf($gate, $request));
        }
    }

    public function testHostHandlersAreUntouched(): void
    {
        $gate = new PluginStateMiddleware(new MemoryPluginRegistry(), $this->root);
        $host = self::request();
        $host->route = new Route(['GET'], '/host', require $this->root . '/sandadmin/handler.php');

        self::assertSame(200, $this->statusOf($gate, $host));
        self::assertSame(200, $this->statusOf($gate, self::request()), '未匹配路由照常交给下游');
    }

    private function statusOf(PluginStateMiddleware $gate, Request $request): int
    {
        $entered = false;
        $response = $gate->process($request, static function () use (&$entered): Response {
            $entered = true;

            return new Response(200, [], 'ok');
        });
        self::assertSame($response->getStatusCode() === 200, $entered);
        if (!$entered) {
            self::assertStringContainsString('PLUGIN_DISABLED', $response->rawBody());
            self::assertSame('nosniff', $response->getHeader('X-Content-Type-Options'));
        }

        return $response->getStatusCode();
    }

    private static function request(): Request
    {
        return new Request("GET /legacy HTTP/1.1\r\nHost: example.test\r\n\r\n");
    }
}
