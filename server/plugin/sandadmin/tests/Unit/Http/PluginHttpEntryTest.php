<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Http;

use PHPUnit\Framework\TestCase;
use Sandadmin\Application\Plugin\PluginExecutionCatalog;
use Sandadmin\Contract\Build\ContractDoc;
use Sandadmin\Contract\Build\PhpEmit;
use Sandadmin\Http\BizKernel;
use Sandadmin\Http\PluginHttpEntry;
use Sandadmin\Infra\Db\Connection\ConnectionAccessException;
use Webman\Http\Request;
use Webman\Http\Response;

/**
 * 插件 HTTP 入口生成物的形状：包装闭包只收 Request，旧 continuation 攻击面不复存在。
 *
 * @phpstan-import-type Operation from ContractDoc
 */
final class PluginHttpEntryTest extends TestCase
{
    private const HANDLER = 'plugin\\inventory\\controller\\NoteController::index';

    public function testCallbackShape(): void
    {
        $callback = PluginHttpEntry::callback('GET', '/plugin/inventory/notes', self::HANDLER);

        self::assertInstanceOf(\Closure::class, $callback);
        $reflection = new \ReflectionFunction($callback);
        $parameters = $reflection->getParameters();
        self::assertCount(1, $parameters);
        $requestType = $parameters[0]->getType();
        self::assertInstanceOf(\ReflectionNamedType::class, $requestType);
        self::assertSame(Request::class, $requestType->getName());
        $returnType = $reflection->getReturnType();
        self::assertInstanceOf(\ReflectionNamedType::class, $returnType);
        self::assertSame(Response::class, $returnType->getName());
    }

    public function testCallbackWithoutKernelIsRejected(): void
    {
        $callback = PluginHttpEntry::callback('GET', '/plugin/inventory/notes', self::HANDLER);

        $this->expectException(ConnectionAccessException::class);
        $callback(self::request('/plugin/inventory/notes'));
    }

    public function testGeneratedBindingsLoad(): void
    {
        $file = sys_get_temp_dir() . '/sand-plugin-routes-' . bin2hex(random_bytes(6)) . '.json';
        file_put_contents($file, json_encode([
            'routes' => ['plugin/inventory/config/route.php'],
            'bindings' => [[
                'plugin' => 'inventory',
                'method' => 'GET',
                'path' => '/plugin/inventory/notes',
                'handler' => self::HANDLER,
                'permission_kind' => 'single',
                'permission_codes' => ['sand_inventory:note:read'],
            ]],
        ], JSON_UNESCAPED_SLASHES));
        try {
            $catalog = PluginExecutionCatalog::fromGeneratedFile($file);

            self::assertSame('inventory', $catalog->pluginForHttp('GET', '/plugin/inventory/notes', self::HANDLER));
            self::assertNull($catalog->pluginForHttp('GET', '/plugin/inventory/notes', 'plugin\\inventory\\controller\\NoteController::forged'));
            self::assertTrue($catalog->hasHttpRoute('GET', '/plugin/inventory/notes'));
            self::assertSame(
                ['kind' => 'single', 'codes' => ['sand_inventory:note:read']],
                $catalog->httpPermission('GET', '/plugin/inventory/notes', self::HANDLER),
            );
        } finally {
            @unlink($file);
        }
    }

    public function testLegacyHttpExecutionSurfaceIsAbsent(): void
    {
        self::assertFalse(class_exists('Sandadmin\\Http\\PluginHttpContinuation'));
        self::assertFalse(class_exists('Sandadmin\\Http\\Middleware\\PluginExecutionMiddleware'));
        $methods = get_class_methods(BizKernel::class);
        self::assertNotContains('dispatchPluginHttpRoute', $methods);
        self::assertNotContains('dispatchPluginHttpNext', $methods);
        $catalogMethods = get_class_methods(PluginExecutionCatalog::class);
        self::assertNotContains('matchesHttpCallback', $catalogMethods);
        self::assertNotContains('resolveHandlerKey', $catalogMethods);
    }

    public function testPluginRouteEmitterWrapsHandlers(): void
    {
        $source = PhpEmit::emitPluginRouteTable([self::operation()], ['inventory/openapi.yaml'], 'sha256:test');

        self::assertStringContainsString('use Sandadmin\\Http\\PluginHttpEntry;', $source);
        self::assertStringContainsString('PluginHttpEntry::callback(', $source);
        self::assertStringContainsString("Route::get('/plugin/inventory/notes'", $source);
        self::assertStringNotContainsString('[NoteController::class,', $source);
        self::assertStringNotContainsString('use plugin\\inventory\\controller\\NoteController;', $source);
    }

    public function testMiddlewareConfigOmitsLegacyEntry(): void
    {
        $file = dirname(__DIR__, 5) . '/config/middleware.php';
        $config = require $file;

        self::assertIsArray($config);
        $global = $config[''] ?? [];
        self::assertIsArray($global);
        self::assertNotContains('Sandadmin\\Http\\Middleware\\PluginExecutionMiddleware', $global);
        $source = file_get_contents($file);
        self::assertIsString($source);
        self::assertStringNotContainsString('PluginExecutionMiddleware', $source);
    }

    /** @return Operation */
    private static function operation(): array
    {
        return [
            'method' => 'GET',
            'path' => '/plugin/inventory/notes',
            'operation_id' => 'inventoryNoteIndex',
            'summary' => 'inventory notes',
            'description' => '',
            'tags' => ['inventory'],
            'handler' => self::HANDLER,
            'permission_kind' => 'public',
            'permission_codes' => [],
            'error_codes' => [],
            'mcp' => null,
            'parameters' => [],
            'source' => 'inventory',
        ];
    }

    private static function request(string $path): Request
    {
        return new Request('GET ' . $path . " HTTP/1.1\r\nHost: example.test\r\n\r\n");
    }
}
