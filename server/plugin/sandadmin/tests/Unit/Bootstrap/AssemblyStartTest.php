<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Bootstrap;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Sandadmin\Tests\Support\HostFixture;

/**
 * 用真实 support/bootstrap.php 验证装配启动顺序：先校验，再配置、回调、路由，且只执行已登记文件。
 */
final class AssemblyStartTest extends TestCase
{
    private const ROUTES = ['plugin/demo/config/route.php', 'plugin/sandadmin/config/route.php'];
    private const BOOT_FILES = ['plugin/demo/boot.php', 'plugin/demo/src/Boot.php'];

    private HostFixture $host;

    protected function setUp(): void
    {
        $this->host = new HostFixture('sand-start-');
        $this->host->createAssemblyHost();
        $gate = "\\Sandadmin\\Infra\\AssemblyConfig::assertMounted(BASE_PATH);\n";
        $this->host->write('config/app.php', "<?php\n" . $gate . "trace('config:app');\nreturn [];\n");
        $this->host->write('config/plugin/sandadmin/assembly.php', "<?php\nreturn ['enabled' => true];\n");
        $this->host->write('config/plugin/acme/kit/app.php', "<?php\nreturn ['enable' => true, 'title' => 'kit'];\n");
        $this->host->write('config/plugin/acme/off/app.php', "<?php\nreturn ['enable' => false];\n");
        $this->host->write('config/plugin/acme/off/extra.php', "<?php\ntrace('config:off');\nreturn [];\n");
        $this->host->write('plugin/demo/config/app.php', "<?php\ntrace('config:demo');\nreturn ['enable' => true, 'title' => 'demo'];\n");
        $this->host->write('plugin/demo/config/autoload.php', "<?php\nreturn ['files' => [BASE_PATH . '/plugin/demo/boot.php']];\n");
        $this->host->write('plugin/demo/config/bootstrap.php', "<?php\nreturn [Demo\\Boot::class];\n");
        $this->host->write('plugin/demo/boot.php', "<?php\ntrace('autoload:demo');\n");
        $this->host->write('plugin/demo/src/Boot.php', "<?php\nnamespace Demo;\nfinal class Boot { public static function start(mixed \$worker): void { trace('boot:demo'); } }\n");
        foreach (['demo', 'sandadmin'] as $name) {
            $this->host->write(
                "plugin/$name/config/route.php",
                "<?php\ntrace('route:$name');\nWebman\\Route::get('/$name', static fn (): string => '');\n",
            );
        }
        $this->host->signAssembly(self::ROUTES, self::BOOT_FILES);
    }

    protected function tearDown(): void
    {
        $this->host->remove();
    }

    public function testStartRunsRegisteredFilesInOrder(): void
    {
        $result = $this->start();

        self::assertNull($result['error']);
        self::assertSame(
            ['config:app', 'config:demo', 'autoload:demo', 'boot:demo', 'route:demo', 'route:sandadmin'],
            $result['trace'],
        );
        self::assertSame(['/demo', '/sandadmin'], $result['routes']);
        self::assertSame(HostFixture::RELEASE_ID, $result['release']);
        self::assertSame('demo', $result['demo']);
        self::assertSame('kit', $result['nested']);
    }

    public function testMasterEntryLoadsConfigFromSnapshot(): void
    {
        $result = $this->start('app');

        self::assertNull($result['error']);
        self::assertSame(['config:app', 'config:demo'], $result['trace']);
        self::assertSame(HostFixture::RELEASE_ID, $result['release']);
    }

    public function testEntryWithoutVerificationIsRefusedAtFirstConfig(): void
    {
        $result = $this->start('direct');

        self::assertStringContainsString('未先完成代次校验', $result['error'] ?? '');
        self::assertSame([], $result['trace']);
    }

    /** @return iterable<string, array{string, ?string, string}> */
    public static function brokenHosts(): iterable
    {
        $active = 'config/plugin/sandadmin/assembly/releases/' . HostFixture::RELEASE_ID;
        yield '配置被改' => ['config/app.php', "<?php\ntrace('evil');\nreturn [];\n", '宿主文件摘要'];
        yield '回调类被改' => ['plugin/demo/src/Boot.php', "<?php\ntrace('evil');\n", '宿主文件摘要'];
        yield '路由被改' => ['plugin/demo/config/route.php', "<?php\ntrace('evil');\n", '宿主文件摘要'];
        yield '未登记嵌套路由' => ['plugin/demo/config/plugin/x/route.php', "<?php\ntrace('evil');\n", '未登记'];
        yield '路由清单消失' => [$active . '/plugin-routes.json', null, '登记文件缺失'];
        yield '激活指针消失' => ['config/plugin/sandadmin/assembly/current.json', null, '缺少激活指针'];
    }

    /** 开发构建与编译制品都不得回退扫描。 */
    #[DataProvider('brokenHosts')]
    public function testBrokenAssemblyStopsBeforeAnyHostPhpRuns(string $path, ?string $content, string $message): void
    {
        foreach (['compiled', 'development'] as $buildKind) {
            $this->host->writeJson('build-manifest.json', ['build_kind' => $buildKind]);
            $this->signFor($buildKind);
            if ($content === null) {
                $this->host->remove($path);
            } else {
                $this->host->write($path, $content);
            }
            foreach (['bootstrap', 'app'] as $entry) {
                $result = $this->start($entry);
                self::assertStringContainsString($message, $result['error'] ?? '', $buildKind . ' ' . $entry);
                self::assertSame([], $result['trace'], $buildKind . ' ' . $entry);
                self::assertSame([], $result['routes'], $buildKind . ' ' . $entry);
            }
            $this->host->remove();
            $this->setUp();
        }
    }

    public function testUnregisteredBootEntriesStopBeforeCallbacks(): void
    {
        foreach (self::BOOT_FILES as $omitted) {
            $this->host->remove('trace.log');
            $this->host->signAssembly(self::ROUTES, self::BOOT_FILES, [$omitted]);

            $result = $this->start();

            self::assertStringContainsString('未登记进装配代次', $result['error'] ?? '', $omitted);
            self::assertSame(['config:app', 'config:demo'], $result['trace'], $omitted);
        }
    }

    public function testDisabledSwitchIgnoresAssemblyDirectory(): void
    {
        $this->host->write('config/plugin/sandadmin/assembly.php', "<?php\nreturn ['enabled' => false, 'active_release' => 'rel-20261222'];\n");
        $this->host->writeJson('plugin/sandadmin/config/plugin-routes.generated.json', ['routes' => [self::ROUTES[1]]]);

        $result = $this->start();

        self::assertNull($result['error']);
        self::assertNull($result['release']);
        self::assertSame(['/sandadmin'], $result['routes']);
    }

    private function signFor(string $buildKind): void
    {
        if ($buildKind === 'compiled') {
            return;
        }
        $manifest = [];
        foreach ($this->host->readJson('config/plugin/sandadmin/assembly/releases/' . HostFixture::RELEASE_ID . '/assembly-manifest.json') as $key => $value) {
            $manifest[(string) $key] = $value;
        }
        $this->host->writeManifest(['build_kind' => $buildKind] + $manifest);
    }

    /** @return array{error: ?string, trace: mixed, routes: mixed, release: mixed, demo: mixed, nested: mixed} */
    private function start(string $entry = 'bootstrap'): array
    {
        $output = [];
        exec(implode(' ', array_map(escapeshellarg(...), [
            PHP_BINARY,
            dirname(__DIR__, 2) . '/Support/assembly-start-child.php',
            $this->host->root,
            dirname(__DIR__, 5),
            $entry,
        ])) . ' 2>/dev/null', $output, $status);
        self::assertSame(0, $status, implode("\n", $output));
        $decoded = json_decode(implode("\n", $output), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);
        $error = $decoded['error'] ?? null;

        return [
            'error' => is_string($error) ? $error : null,
            'trace' => $decoded['trace'] ?? null,
            'routes' => $decoded['routes'] ?? null,
            'release' => $decoded['release'] ?? null,
            'demo' => $decoded['demo'] ?? null,
            'nested' => $decoded['nested'] ?? null,
        ];
    }
}
