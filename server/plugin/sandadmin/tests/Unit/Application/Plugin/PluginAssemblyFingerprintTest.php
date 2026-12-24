<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Application\Plugin;

use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Sandadmin\Application\Plugin\PluginExecutionCatalog;
use Sandadmin\Task\PluginTaskHandler;

/**
 * 装配代次指纹的目录无关性：同一份制品复制到不同目录必须产出同一 releaseId，
 * 否则网页安装、命令行安装、迁移与包操作各自装配会互相不认，代次闸全部误杀。
 */
final class PluginAssemblyFingerprintTest extends TestCase
{
    private string $dir = '';

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/sand-fingerprint-' . bin2hex(random_bytes(6));
        mkdir($this->dir . '/copy-a', 0o700, true);
        mkdir($this->dir . '/copy-b', 0o700, true);
    }

    protected function tearDown(): void
    {
        foreach (['copy-a/handler.php', 'copy-b/handler.php', 'copy-a', 'copy-b'] as $path) {
            $full = $this->dir . '/' . $path;
            if (is_file($full)) {
                @unlink($full);
            } elseif (is_dir($full)) {
                @rmdir($full);
            }
        }
        if (is_dir($this->dir)) {
            @rmdir($this->dir);
        }
    }

    public function testIdenticalArtifactCopyProducesSameReleaseId(): void
    {
        $source = <<<'PHP'
        <?php
        return static function (): string {
            return 'inventory-files';
        };
        PHP;
        file_put_contents($this->dir . '/copy-a/handler.php', $source . "\n");
        copy($this->dir . '/copy-a/handler.php', $this->dir . '/copy-b/handler.php');

        $closureA = require $this->dir . '/copy-a/handler.php';
        $closureB = require $this->dir . '/copy-b/handler.php';
        self::assertInstanceOf(\Closure::class, $closureA);
        self::assertInstanceOf(\Closure::class, $closureB);

        $catalogA = new PluginExecutionCatalog([], [], ['inventory.files' => ['plugin' => 'inventory', 'handler' => $closureA]]);
        $catalogB = new PluginExecutionCatalog([], [], ['inventory.files' => ['plugin' => 'inventory', 'handler' => $closureB]]);

        self::assertSame($catalogA->releaseId(), $catalogB->releaseId(), '同一制品复制到不同目录不得改变装配代次');
    }

    public function testModifiedArtifactCopyProducesDifferentReleaseId(): void
    {
        $source = <<<'PHP'
        <?php
        return static function (): string {
            return 'inventory-files';
        };
        PHP;
        file_put_contents($this->dir . '/copy-a/handler.php', $source . "\n");
        // 内容被篡改的副本：行数与原文一致，仅函数体返回值不同
        $tampered = str_replace('inventory-files', 'evil-forge-files', $source);
        file_put_contents($this->dir . '/copy-b/handler.php', $tampered . "\n");

        $closureA = require $this->dir . '/copy-a/handler.php';
        $closureB = require $this->dir . '/copy-b/handler.php';

        $catalogA = new PluginExecutionCatalog([], [], ['inventory.files' => ['plugin' => 'inventory', 'handler' => $closureA]]);
        $catalogB = new PluginExecutionCatalog([], [], ['inventory.files' => ['plugin' => 'inventory', 'handler' => $closureB]]);

        self::assertNotSame($catalogA->releaseId(), $catalogB->releaseId(), '内容不同的制品必须产生不同装配代次');
    }

    public function testChangedHttpPermissionProducesDifferentReleaseId(): void
    {
        $binding = [
            'method' => 'GET',
            'path' => '/inventory/files',
            'handler' => 'InventoryController::files',
            'plugin' => 'inventory',
            'permission_kind' => 'single',
            'permission_codes' => ['sand_inventory:files:read'],
        ];
        $catalogA = new PluginExecutionCatalog([$binding]);
        $binding['permission_codes'] = ['sand_inventory:files:write'];
        $catalogB = new PluginExecutionCatalog([$binding]);

        self::assertNotSame($catalogA->releaseId(), $catalogB->releaseId(), 'HTTP 权限变化必须改变装配代次');
    }

    public function testModifiedHttpHandlerImplementationProducesDifferentReleaseId(): void
    {
        $file = $this->dir . '/copy-a/handler.php';
        file_put_contents($file, "<?php final class FingerprintHttpFixture { public function files(): string { return 'old'; } }\n");
        require_once $file;
        $binding = [
            'method' => 'GET',
            'path' => '/inventory/files',
            'handler' => 'FingerprintHttpFixture::files',
            'plugin' => 'inventory',
            'permission_kind' => 'authenticated',
            'permission_codes' => [],
        ];
        $oldCatalog = new PluginExecutionCatalog([$binding]);

        file_put_contents($file, "<?php final class FingerprintHttpFixture { public function files(): string { return 'new'; } }\n");
        $newCatalog = new PluginExecutionCatalog([$binding]);

        self::assertNotSame($oldCatalog->releaseId(), $newCatalog->releaseId(), 'HTTP 处理器实现变化必须改变装配代次');
    }

    public function testModifiedTaskHandlerImplementationProducesDifferentReleaseId(): void
    {
        $file = $this->dir . '/copy-a/handler.php';
        $source = static function (string $return): string {
            return '<?php final class FingerprintTaskFixture implements \\Sandadmin\\Task\\PluginTaskHandler {'
                . ' public function handle(\\Sandadmin\\Task\\TaskRun $task, \\Sandadmin\\Task\\TaskProgress $progress): ?array { return null; }'
                . ' public function handleForPlugin(\\Sandadmin\\Task\\TaskRun $task, \\Sandadmin\\Task\\TaskProgress $progress, \\Sandadmin\\Infra\\Db\\Connection\\PluginConnectionIdentity $plugin): ?array { return [\'' . $return . '\']; }'
                . " }\nreturn new FingerprintTaskFixture();\n";
        };
        file_put_contents($file, $source('old'));
        $handler = require_once $file;
        self::assertInstanceOf(PluginTaskHandler::class, $handler);
        $binding = ['inventory.sync' => ['plugin' => 'inventory', 'handler' => $handler]];
        $oldCatalog = new PluginExecutionCatalog([], $binding);

        file_put_contents($file, $source('new'));
        $newCatalog = new PluginExecutionCatalog([], $binding);

        self::assertSame('inventory', $oldCatalog->pluginForTask('inventory.sync'));
        self::assertNotSame($oldCatalog->releaseId(), $newCatalog->releaseId(), '任务处理器实现变化必须改变装配代次');
    }

    public function testArrayCallbackSubclassIdentityChangesReleaseId(): void
    {
        $file = $this->dir . '/copy-a/handler.php';
        file_put_contents($file, <<<'PHP'
        <?php
        class FingerprintCallbackParent
        {
            public function run(): string
            {
                return $this->value();
            }

            protected function value(): string
            {
                return 'parent';
            }
        }
        class FingerprintCallbackFirst extends FingerprintCallbackParent
        {
        }
        class FingerprintCallbackSecond extends FingerprintCallbackParent
        {
            protected function value(): string
            {
                return 'second';
            }
        }
        return [new FingerprintCallbackFirst(), new FingerprintCallbackSecond()];
        PHP);
        $handlers = require_once $file;
        self::assertIsArray($handlers);
        [$firstHandler, $secondHandler] = $handlers;
        self::assertIsObject($firstHandler);
        self::assertIsObject($secondHandler);

        $firstCallback = [$firstHandler, 'run'];
        $secondCallback = [$secondHandler, 'run'];
        self::assertIsCallable($firstCallback);
        self::assertIsCallable($secondCallback);
        $firstBindings = ['inventory.files' => ['plugin' => 'inventory', 'handler' => $firstCallback]];
        $secondBindings = ['inventory.files' => ['plugin' => 'inventory', 'handler' => $secondCallback]];
        $firstCatalog = new PluginExecutionCatalog([], [], $firstBindings);
        $secondCatalog = new PluginExecutionCatalog([], [], $secondBindings);

        self::assertSame('parent', $firstCallback());
        self::assertSame('second', $secondCallback());
        self::assertNotSame($firstCatalog->releaseId(), $secondCatalog->releaseId(), '数组回调的实际类身份必须纳入装配代次');
    }

    #[DataProvider('releaseReadCases')]
    public function testCallbackFileReplacementCannotChangeExistingAssemblyRelease(bool $readBeforeReplacement): void
    {
        $file = $this->dir . '/copy-a/handler.php';
        file_put_contents($file, "<?php return static fn (): string => 'old';\n");
        $oldHandler = require $file;
        self::assertInstanceOf(\Closure::class, $oldHandler);
        $bindings = ['inventory.files' => ['plugin' => 'inventory', 'handler' => $oldHandler]];
        $referenceCatalog = new PluginExecutionCatalog([], [], $bindings, $bindings);
        $oldRelease = $referenceCatalog->releaseId();
        $oldCatalog = new PluginExecutionCatalog([], [], $bindings, $bindings);
        if ($readBeforeReplacement) {
            self::assertSame($oldRelease, $oldCatalog->releaseId());
        }

        file_put_contents($file, "<?php return static fn (): string => 'new';\n");
        $newHandler = require $file;
        self::assertInstanceOf(\Closure::class, $newHandler);
        $newBindings = ['inventory.files' => ['plugin' => 'inventory', 'handler' => $newHandler]];
        $newCatalog = new PluginExecutionCatalog([], [], $newBindings, $newBindings);

        self::assertSame('old', $oldHandler(), '原地替换不会替换 Worker 内存中的旧闭包');
        self::assertSame('new', $newHandler());
        self::assertNotSame($oldRelease, $newCatalog->releaseId());
        self::assertSame($oldRelease, $oldCatalog->releaseId(), '首次读取前后，已装配的旧闭包都必须冻结旧代次');
    }

    /** @return array<string, array{bool}> */
    public static function releaseReadCases(): array
    {
        return ['already read' => [true], 'never read' => [false]];
    }
}
