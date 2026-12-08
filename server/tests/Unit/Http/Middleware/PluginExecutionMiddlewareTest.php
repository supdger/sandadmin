<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Http\Middleware;

use PHPUnit\Framework\TestCase;
use Sandadmin\Application\Plugin\PluginExecutionCatalog;
use Sandadmin\Http\Middleware\PluginExecutionMiddleware;
use Sandadmin\Infra\Db\Connection\ConnectionAccessException;
use Webman\Http\Request;
use Webman\Http\Response;
use Webman\Route\Route;

/** 插件 HTTP 主体绑定的边界：契约外路由放行，同路径换绑处理器必须拒绝。 */
final class PluginExecutionMiddlewareTest extends TestCase
{
    public function testUnregisteredRoutePassesThrough(): void
    {
        $middleware = new PluginExecutionMiddleware(PluginExecutionCatalog::empty());
        $request = self::request('/legacy/plugin');

        $response = $middleware->process($request, static fn (): Response => new Response(200, [], 'ok'));

        self::assertSame(200, $response->getStatusCode());
    }

    public function testMismatchedHandlerOnRegisteredPathIsRejectedBeforeDownstream(): void
    {
        $catalog = new PluginExecutionCatalog([[
            'method' => 'GET',
            'path' => '/plugin/notes',
            'handler' => 'plugin\\inventory\\app\\controller\\NoteController::index',
            'plugin' => 'inventory',
        ]]);
        $middleware = new PluginExecutionMiddleware($catalog);
        $request = self::request('/plugin/notes');
        $downstream = false;

        try {
            $middleware->process($request, static function () use (&$downstream): Response {
                $downstream = true;

                return new Response(200, [], 'ok');
            });
            self::fail('登记路径换成未注册处理器时必须被拒绝');
        } catch (ConnectionAccessException) {
            self::assertFalse($downstream, '处理器不匹配时不得执行下游');
        }
    }

    public function testClosureOnRegisteredPathIsRejectedBeforeDownstream(): void
    {
        $catalog = new PluginExecutionCatalog([[
            'method' => 'GET',
            'path' => '/plugin/notes',
            'handler' => 'plugin\\inventory\\app\\controller\\NoteController::index',
            'plugin' => 'inventory',
        ]]);
        $middleware = new PluginExecutionMiddleware($catalog);
        $request = self::request('/plugin/notes', static fn (): Response => new Response(200, [], 'closure'));
        $downstream = false;

        try {
            $middleware->process($request, static function () use (&$downstream): Response {
                $downstream = true;

                return new Response(200, [], 'ok');
            });
            self::fail('登记路径换成闭包时必须被拒绝');
        } catch (ConnectionAccessException) {
            self::assertFalse($downstream, '闭包换绑时不得执行下游');
        }
    }

    public function testGeneratedArtifactBindingsLoad(): void
    {
        $file = sys_get_temp_dir() . '/sand-plugin-routes-' . bin2hex(random_bytes(6)) . '.json';
        file_put_contents($file, json_encode([
            'routes' => ['plugin/inventory/config/route.php'],
            'bindings' => [[
                'plugin' => 'inventory',
                'method' => 'GET',
                'path' => '/plugin/inventory/notes',
                'handler' => 'plugin\\inventory\\app\\controller\\NoteController::index',
            ]],
        ], JSON_UNESCAPED_SLASHES));
        try {
            $catalog = PluginExecutionCatalog::fromGeneratedFile($file);

            self::assertSame(
                'inventory',
                $catalog->pluginForHttp('GET', '/plugin/inventory/notes', 'plugin\\inventory\\app\\controller\\NoteController::index'),
            );
            self::assertTrue($catalog->hasHttpRoute('GET', '/plugin/inventory/notes'));
        } finally {
            @unlink($file);
        }
    }

    public static function forgedHandler(): Response
    {
        return new Response(200, [], 'forged');
    }

    private static function request(string $path, ?callable $callback = null): Request
    {
        $request = new Request('GET ' . $path . " HTTP/1.1\r\nHost: example.test\r\n\r\n");
        $request->route = new Route(['GET'], $path, $callback ?? [self::class, 'forgedHandler']);

        return $request;
    }
}
