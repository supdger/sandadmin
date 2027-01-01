<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Bootstrap;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Sandadmin\Contract\Build\ContractBuild;
use Sandadmin\Contract\GeneratedIntegrity;
use Sandadmin\Http\Middleware\PluginStateMiddleware;
use Sandadmin\Tests\Support\FileKit;
use Sandadmin\Tests\Support\HostFixture;
use Sandadmin\Tests\Support\PackageKit;

/**
 * SAND_PLUGIN_DIR 指向默认目录之外时的整机启动：启停状态决定插件启动项与
 * 旧式路由是否装载，契约式路由停用时回 403，启停与启动守卫用同一插件根；
 * 同一 Worker 不重启时，停用与目录/清单移走均立即拦住旧式闭包与控制器路由，宿主路由不受影响。
 */
final class PluginHostBootTest extends TestCase
{
    private string $dir = '';

    protected function setUp(): void
    {
        $this->dir = FileKit::scratchRoot();
        $server = PackageKit::repoRoot() . '/server';
        foreach (['app', 'config', 'support', 'plugin/sandadmin/config', 'plugin/sandadmin/resource', 'plugin/sandadmin/src', 'plugin/sandadmin/contract'] as $sub) {
            self::copyTree($server . '/' . $sub, $this->host() . '/' . $sub);
        }
        foreach (glob($server . '/plugin/sandadmin/*.*') ?: [] as $file) {
            copy($file, $this->host() . '/plugin/sandadmin/' . basename($file));
        }
        $container = $this->host() . '/config/container.php';
        $this->write('server/config/container.php', str_replace(
            'return $container;',
            '$container->addDefinitions([\Sandadmin\Module\Package\PluginRegistry::class => static fn () => '
            . 'new \Sandadmin\Module\Package\MemoryPluginRegistry(' . var_export($this->dir . '/ledger.state', true) . ")]);\nreturn \$container;",
            (string) file_get_contents($container),
        ));
        $this->write('server/config/route.php', <<<'PHP'
<?php
declare(strict_types=1);
final class HostSharedAction
{
    public function index(\Webman\Http\Request $request): \support\Response
    {
        file_put_contents(dirname(BASE_PATH) . '/hits-shared', '1', FILE_APPEND);
        return new \support\Response(200, [], 'shared-ok');
    }

    public static function missing(\Webman\Http\Request $request, int $status): string
    {
        file_put_contents(dirname(BASE_PATH) . '/hits-fallback', '1', FILE_APPEND);
        return 'missing-' . $status;
    }
}
function host_missing(\Webman\Http\Request $request, int $status): string
{
    return HostSharedAction::missing($request, $status);
}
final class HostFallbackMiddleware implements \Webman\MiddlewareInterface
{
    public function process(\Webman\Http\Request $request, callable $handler): \Webman\Http\Response
    {
        file_put_contents(dirname(BASE_PATH) . '/hits-fallback-middleware', '1', FILE_APPEND);
        return $handler($request);
    }
}
final class HostGuardedAction
{
    /** @var list<class-string> */
    protected array $middleware = [HostFallbackMiddleware::class];

    public static function missing(\Webman\Http\Request $request, int $status): string
    {
        return HostSharedAction::missing($request, $status);
    }
}
\Webman\Route::fallback(static fn (): \support\Response => new \support\Response(200, [], 'plain-missing'), 'plainapp');
\Webman\Route::get('/host/shared', [HostSharedAction::class, 'index']);
\Webman\Route::get('/host/ping', static function (): \support\Response {
    file_put_contents(dirname(BASE_PATH) . '/hits-host', '1', FILE_APPEND);
    return new \support\Response(200, [], 'host-ok');
});
PHP);
        $this->write('server/build-manifest.json', '{"build_kind":"development"}');
        $this->write('contract/openapi.yaml', (string) file_get_contents(PackageKit::repoRoot() . '/contract/openapi.yaml'));
        $this->writeLegacyPlugin();
        $this->writeContractPlugin();
        $this->writePlainPlugin();
        $report = ContractBuild::collectPlugins($this->dir, $this->pluginRoot());
        self::assertSame('ok', $report['result'], implode("\n", array_merge($report['problems'], $report['conflicts'])));
    }

    protected function tearDown(): void
    {
        FileKit::removeTree($this->dir);
    }

    public function testGuardMustUseTheSamePluginRootAsGeneration(): void
    {
        GeneratedIntegrity::assert($this->host(), null, $this->pluginRoot());

        $this->expectException(\RuntimeException::class);
        GeneratedIntegrity::assert($this->host());
    }

    public function testDisabledPluginsRunNothingAndContractRouteIsForbidden(): void
    {
        $this->writeLedger('disabled');

        self::assertSame([
            'legacy_status' => 404,
            'closure_status' => 404,
            'legacy_boot' => false,
            'contract_registered' => true,
            'contract_status' => 403,
            'contract_body' => 'PLUGIN_DISABLED',
        ], array_diff_key($this->boot(), ['legacy_body' => true, 'closure_body' => true]));
    }

    public function testUnregisteredPluginsRunNothingAndContractRouteIsForbidden(): void
    {
        self::assertSame([
            'legacy_status' => 404,
            'closure_status' => 404,
            'legacy_boot' => false,
            'contract_registered' => true,
            'contract_status' => 403,
            'contract_body' => 'PLUGIN_DISABLED',
        ], array_diff_key($this->boot(), ['legacy_body' => true, 'closure_body' => true]));
    }

    public function testEnabledPluginsServeAfterRestartAndStopOnDisable(): void
    {
        $this->writeLedger('installed');

        self::assertSame([
            'legacy_status' => 200,
            'legacy_body' => 'legacy-ok',
            'closure_status' => 200,
            'closure_body' => 'closure-ok',
            'legacy_boot' => true,
            'contract_registered' => true,
            'contract_status' => 200,
            'contract_body' => 'contract-ok',
        ], $this->boot());

        $stopped = $this->boot('disable-after-boot');
        self::assertSame(403, $stopped['legacy_status']);
        self::assertSame(403, $stopped['closure_status']);
        self::assertStringContainsString('PLUGIN_DISABLED', json_encode($stopped['legacy_body'], JSON_THROW_ON_ERROR));
        self::assertStringContainsString('PLUGIN_DISABLED', json_encode($stopped['closure_body'], JSON_THROW_ON_ERROR));
    }

    public function testSameWorkerBlocksLegacyClosureAndControllerAfterDisableAndRemoval(): void
    {
        $this->writeLedger('installed');

        $lifecycle = $this->boot('same-worker-lifecycle');

        // 1. 启用态：旧式控制器、旧式闭包、非 plugin\ 命名空间控制器与宿主路由全部正常执行
        $active = $lifecycle['active'] ?? null;
        self::assertIsArray($active);
        self::assertSame(['status' => 200, 'code' => '', 'body' => 'legacy-ok'], $active['controller']);
        self::assertSame(['status' => 200, 'code' => '', 'body' => 'closure-ok'], $active['closure']);
        self::assertSame(['status' => 200, 'code' => '', 'body' => 'custom-ok'], $active['custom']);
        self::assertSame(['status' => 200, 'code' => '', 'body' => 'host-ok'], $active['host']);
        self::assertSame(
            ['controller' => 1, 'closure' => 1, 'custom' => 1, 'cold' => 0, 'host' => 1],
            $active['hits'],
        );

        // 2. 同一 Worker 不重启，插件停用提交后：热缓存与冷路径旧式路由全部返回 403 PLUGIN_DISABLED，处理器零新增执行
        $disabled = $lifecycle['disabled'] ?? null;
        self::assertIsArray($disabled);
        foreach (['controller', 'closure', 'custom', 'cold_controller', 'cold_closure'] as $routeKind) {
            self::assertIsArray($disabled[$routeKind]);
            self::assertSame(403, $disabled[$routeKind]['status'], "停用后 {$routeKind} 必须返回 403");
            self::assertSame('PLUGIN_DISABLED', $disabled[$routeKind]['code'], "停用后 {$routeKind} 必须返回 PLUGIN_DISABLED");
        }
        self::assertSame(['status' => 200, 'code' => '', 'body' => 'host-ok'], $disabled['host']);
        self::assertSame(
            ['controller' => 1, 'closure' => 1, 'custom' => 1, 'cold' => 0, 'host' => 2],
            $disabled['hits'],
            '停用后插件处理器不得执行，宿主路由正常递增',
        );

        // 3. 同一 Worker 不重启，单独移走清单 manifest.json 后：即使账本为启用态，驻留路由仍返回 403 PLUGIN_DISABLED
        $manifestMoved = $lifecycle['manifest_moved'] ?? null;
        self::assertIsArray($manifestMoved);
        foreach (['controller', 'closure', 'custom'] as $routeKind) {
            self::assertIsArray($manifestMoved[$routeKind]);
            self::assertSame(403, $manifestMoved[$routeKind]['status'], "清单移走后 {$routeKind} 必须返回 403");
            self::assertSame('PLUGIN_DISABLED', $manifestMoved[$routeKind]['code']);
        }
        self::assertSame(['status' => 200, 'code' => '', 'body' => 'host-ok'], $manifestMoved['host']);
        self::assertSame(
            ['controller' => 1, 'closure' => 1, 'custom' => 1, 'cold' => 0, 'host' => 3],
            $manifestMoved['hits'],
        );

        // 4. 同一 Worker 不重启，整个插件目录移走后（无论账本是否仍留行或已 purge 删行）：驻留路由继续拒绝，宿主正常
        foreach (['dir_removed_enabled_ledger', 'dir_removed_purged_ledger'] as $stageKey) {
            $stage = $lifecycle[$stageKey] ?? null;
            self::assertIsArray($stage);
            foreach (['controller', 'closure', 'custom', 'cold_controller', 'cold_closure'] as $routeKind) {
                self::assertIsArray($stage[$routeKind]);
                self::assertSame(403, $stage[$routeKind]['status'], "{$stageKey} 下 {$routeKind} 必须返回 403");
                self::assertSame('PLUGIN_DISABLED', $stage[$routeKind]['code']);
            }
            self::assertSame(['status' => 200, 'code' => '', 'body' => 'host-ok'], $stage['host']);
        }
        $purged = $lifecycle['dir_removed_purged_ledger'];
        self::assertIsArray($purged);
        self::assertSame(
            ['controller' => 1, 'closure' => 1, 'custom' => 1, 'cold' => 0, 'host' => 5],
            $purged['hits'],
            '目录移走后任何驻留插件路由处理器均不得执行，宿主路由正常响应',
        );
    }

    public function testSameWorkerBlocksEveryPluginRegistrationForm(): void
    {
        $this->writeLedger('installed');
        $this->assertRegistrationForms($this->bootWithSpa());
    }

    public function testSameWorkerBlocksSymlinkedPluginRoutes(): void
    {
        $this->writeLedger('installed');
        $linked = $this->dir . '/linked-legacy';
        self::assertTrue(rename($this->pluginRoot() . '/sand-legacy', $linked));
        self::assertTrue(symlink($linked, $this->pluginRoot() . '/sand-legacy'));

        $this->assertRegistrationForms($this->bootWithSpa());
    }

    /** @return iterable<string, array{string, int}> 注册语句、每次执行经过的中间件次数 */
    public static function defaultFallbacks(): iterable
    {
        yield '宿主共享处理器' => ['\Webman\Route::fallback([\HostSharedAction::class, "missing"]);', 0];
        yield '宿主公共函数' => ['\Webman\Route::fallback("host_missing");', 0];
        yield '注册后追加中间件' => ['\Webman\Route::fallback([\HostSharedAction::class, "missing"])->middleware(\HostFallbackMiddleware::class);', 1];
        yield '处理器类自带中间件' => ['\Webman\Route::fallback([\HostGuardedAction::class, "missing"]);', 1];
    }

    #[DataProvider('defaultFallbacks')]
    public function testSameWorkerBlocksDefaultFallbackRegisteredByPlugin(string $register, int $middlewareRuns): void
    {
        $this->appendLegacyRoute($register);
        $this->writeLedger('installed');
        $served = static fn (string $body): array => ['status' => 200, 'code' => '', 'body' => $body];

        $stages = $this->boot('default-fallback');

        self::assertSame([
            'hot' => $served('missing-404'),
            'cold' => $served('missing-404'),
            'post' => $served('missing-404'),
            'other_owner' => $served('plain-missing'),
            'host' => $served('host-ok'),
            'hits' => ['fallback' => 3, 'fallback_middleware' => 3 * $middlewareRuns],
        ], $stages['active'] ?? null);
        $this->assertFallbackBlocked($stages, ['fallback' => 3, 'fallback_middleware' => 3 * $middlewareRuns]);

        // 换新进程：兜底路由首次使用就发生在停用之后
        array_map(unlink(...), glob($this->dir . '/hits-*') ?: []);
        self::assertTrue(rename($this->dir . '/sand-legacy-moved', $this->pluginRoot() . '/sand-legacy'));
        $this->writeLedger('installed');
        $this->assertFallbackBlocked($this->boot('cold-default-fallback'), ['fallback' => 0, 'fallback_middleware' => 0]);
    }

    public function testHostDefaultFallbackReturnsAfterRestartWithPluginDisabled(): void
    {
        $this->appendLegacyRoute('\Webman\Route::fallback([\HostSharedAction::class, "missing"]);');
        $this->writeLedger('disabled');

        $forms = $this->bootWithSpa();

        self::assertIsArray($forms['disabled'] ?? null);
        self::assertSame(['status' => 302, 'code' => '', 'body' => ''], $forms['disabled']['host_fallback']);
    }

    /**
     * @param array<mixed>       $stages
     * @param array<string, int> $hits 停用前的累计执行次数，之后不得再增加
     */
    private function assertFallbackBlocked(array $stages, array $hits): void
    {
        foreach (['disabled', 'removed'] as $stage) {
            $after = $stages[$stage] ?? null;
            self::assertIsArray($after);
            foreach (['hot', 'cold', 'post'] as $form) {
                self::assertIsArray($after[$form]);
                self::assertSame(403, $after[$form]['status'], "{$stage}：{$form}");
                self::assertSame('PLUGIN_DISABLED', $after[$form]['code']);
            }
            self::assertSame(['status' => 200, 'code' => '', 'body' => 'plain-missing'], $after['other_owner']);
            self::assertSame(['status' => 200, 'code' => '', 'body' => 'host-ok'], $after['host']);
            self::assertSame($hits, $after['hits'], '停用后处理器及其中间件都不得执行');
        }
    }

    /** @return iterable<string, array{string, string}> 已启用插件、停用插件 */
    public static function sameNamePlugins(): iterable
    {
        yield '停用的不带连字符' => ['sand-legacy', 'sandlegacy'];
        yield '停用的带连字符' => ['sandlegacy', 'sand-legacy'];
    }

    #[DataProvider('sameNamePlugins')]
    public function testBootRefusesPluginsThatDifferOnlyByHyphen(string $enabled, string $disabled): void
    {
        $this->write('custom-plugins/sandlegacy/manifest.json', '{}');
        $this->write('custom-plugins/sandlegacy/config/app.php', "<?php\nreturn ['enable' => true];\n");
        $this->write('custom-plugins/sandlegacy/config/autoload.php', "<?php\nreturn ['files' => [dirname(__DIR__) . '/boot.php']];\n");
        $this->write('custom-plugins/sandlegacy/boot.php', "<?php\nfile_put_contents(dirname(BASE_PATH) . '/legacy-booted', '1');\n");
        $this->write('ledger.state', (string) json_encode([
            $enabled => ['version' => '0.1.0', 'state' => 'enabled', 'state_version' => 1],
            $disabled => ['version' => '0.1.0', 'state' => 'disabled', 'state_version' => 1],
        ]));

        exec($this->bootCommand('') . ' 2>&1', $output, $code);

        self::assertNotSame(0, $code);
        self::assertStringContainsString('插件标识冲突：sand-legacy、sandlegacy', implode("\n", $output));
        self::assertFileDoesNotExist($this->dir . '/legacy-booted', '拒绝启动前不得执行任何插件启动项');
    }

    public function testRunningWorkerBlocksDefaultRouteOnceDisabledSameNamePluginAppears(): void
    {
        $this->write('ledger.state', (string) json_encode([
            'sand-legacy' => ['version' => '0.1.0', 'state' => 'enabled', 'state_version' => 1],
            'sandlegacy' => ['version' => '0.1.0', 'state' => 'disabled', 'state_version' => 1],
        ]));

        $result = $this->boot('same-name-after-boot');

        self::assertSame(['status' => 200, 'code' => '', 'body' => 'home-ok'], $result['before'] ?? null);
        foreach (['after', 'cold'] as $form) {
            self::assertIsArray($result[$form]);
            self::assertSame(403, $result[$form]['status']);
            self::assertSame('PLUGIN_DISABLED', $result[$form]['code']);
        }
        self::assertSame(1, $result['hits']);
    }

    /** @param array<mixed> $forms */
    private function assertRegistrationForms(array $forms): void
    {
        $served = static fn (string $body): array => ['status' => 200, 'code' => '', 'body' => $body];
        self::assertSame([
            'closure' => $served('closure-ok'),
            'shared' => $served('shared-ok'),
            'shared_head' => $served('shared-ok'),
            'default_route' => $served('home-ok'),
            'fallback' => $served('fallback-ok'),
            'host_fallback' => ['status' => 302, 'code' => '', 'body' => ''],
            'host_shared' => $served('shared-ok'),
            'plain' => $served('plain-ok'),
            'hits' => ['closure' => 1, 'shared' => 3, 'fallback' => 1],
        ], $forms['active'] ?? null);

        foreach (['disabled', 'removed'] as $stage) {
            $after = $forms[$stage] ?? null;
            self::assertIsArray($after);
            foreach (['closure', 'shared', 'shared_head', 'default_route', 'fallback'] as $form) {
                self::assertIsArray($after[$form]);
                self::assertSame(403, $after[$form]['status'], "{$stage}：{$form}");
                self::assertSame('PLUGIN_DISABLED', $after[$form]['code']);
            }
            self::assertSame(['status' => 302, 'code' => '', 'body' => ''], $after['host_fallback'], '宿主自己的兜底路由不受插件停用影响');
            self::assertSame($served('shared-ok'), $after['host_shared']);
            self::assertSame($served('plain-ok'), $after['plain']);
            self::assertSame(
                ['closure' => 1, 'shared' => $stage === 'disabled' ? 4 : 5, 'fallback' => 1],
                $after['hits'],
                '只有宿主自己的共享路由可以继续执行',
            );
        }
    }

    public function testAssemblyModeBlocksLegacyClosureAndControllerAfterDisableAndRemoval(): void
    {
        $assemblyHost = new HostFixture('sand-asm-route-gate-');
        try {
            $assemblyHost->createAssemblyHost();
            $serverRoot = PackageKit::repoRoot() . '/server';
            $assemblyHost->write('support/bootstrap.php', "<?php\nrequire " . var_export($serverRoot . '/support/bootstrap.php', true) . ";\n");
            $assemblyHost->write('config/plugin/sandadmin/assembly.php', "<?php\nreturn ['enabled' => true];\n");
            $assemblyHost->write(
                'config/middleware.php',
                "<?php\nreturn ['@' => [" . var_export(PluginStateMiddleware::class, true) . "]];\n",
            );
            $assemblyHost->write(
                'config/container.php',
                "<?php\nfinal class AsmSharedAction\n{\n"
                . "    public static function missing(): \\support\\Response\n    {\n"
                . "        file_put_contents(BASE_PATH . '/hits-fallback', '1', FILE_APPEND);\n"
                . "        return new \\support\\Response(200, [], 'asm-fallback-ok');\n    }\n}\n"
                . "\$container = new Webman\\Container();\n"
                . "\$container->addDefinitions([\\Sandadmin\\Module\\Package\\PluginRegistry::class => static fn () => "
                . 'new \Sandadmin\Module\Package\MemoryPluginRegistry(' . var_export($assemblyHost->root . '/ledger.state', true) . ")]);\n"
                . "return \$container;\n",
            );
            $assemblyHost->write('config/log.php', <<<'PHP'
<?php
return ['default' => ['handlers' => [['class' => Monolog\Handler\NullHandler::class, 'constructor' => []]]]];
PHP);
            $assemblyHost->write('plugin/sandadmin/config/route.php', <<<'PHP'
<?php
declare(strict_types=1);
\Webman\Route::get('/asm-host/ping', static function (): \support\Response {
    file_put_contents(BASE_PATH . '/hits-host', '1', FILE_APPEND);
    return new \support\Response(200, [], 'asm-host-ok');
});
PHP);
            $assemblyHost->write('plugin/sand-legacy/manifest.json', '{}');
            $assemblyHost->write('plugin/sand-legacy/config/app.php', "<?php\nreturn ['enable' => true];\n");
            $assemblyHost->write('plugin/sand-legacy/config/autoload.php', "<?php\nreturn ['files' => [BASE_PATH . '/plugin/sand-legacy/classes.php']];\n");
            $assemblyHost->write('plugin/sand-legacy/classes.php', <<<'PHP'
<?php
namespace plugin\sandlegacy\controller;
final class AsmPingController
{
    public function index(\Webman\Http\Request $request): \support\Response
    {
        file_put_contents(BASE_PATH . '/hits-controller', '1', FILE_APPEND);
        return new \support\Response(200, [], 'asm-legacy-ok');
    }
}
PHP);
            $assemblyHost->write('plugin/sand-legacy/config/route.php', <<<'PHP'
<?php
\Webman\Route::get('/asm-legacy/ping', [\plugin\sandlegacy\controller\AsmPingController::class, 'index']);
\Webman\Route::get('/asm-legacy/closure', static function (): \support\Response {
    file_put_contents(BASE_PATH . '/hits-closure', '1', FILE_APPEND);
    return new \support\Response(200, [], 'asm-closure-ok');
});
\Webman\Route::fallback([\AsmSharedAction::class, 'missing']);
PHP);
            $assemblyHost->writeJson('ledger.state', [
                'sand-legacy' => ['version' => '0.1.0', 'state' => 'installed', 'state_version' => 1],
            ]);
            $assemblyHost->signAssembly(
                ['plugin/sand-legacy/config/route.php', 'plugin/sandadmin/config/route.php'],
                ['plugin/sand-legacy/classes.php'],
            );

            $command = 'env APP_ENV=test '
                . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__, 2) . '/Support/plugin-assembly-route-child.php')
                . ' ' . escapeshellarg($assemblyHost->root) . ' ' . escapeshellarg($serverRoot) . ' 2>&1';
            exec($command, $output, $code);
            $result = json_decode((string) end($output), true);
            self::assertSame(0, $code, implode("\n", $output));
            self::assertIsArray($result, implode("\n", $output));

            $active = $result['active'] ?? null;
            self::assertIsArray($active);
            self::assertSame(['status' => 200, 'code' => '', 'body' => 'asm-legacy-ok'], $active['controller']);
            self::assertSame(['status' => 200, 'code' => '', 'body' => 'asm-closure-ok'], $active['closure']);
            self::assertSame(['status' => 200, 'code' => '', 'body' => 'asm-fallback-ok'], $active['fallback']);
            self::assertSame(['status' => 200, 'code' => '', 'body' => 'asm-host-ok'], $active['host']);
            self::assertSame(['controller' => 1, 'closure' => 1, 'fallback' => 1, 'host' => 1], $active['hits']);

            $disabled = $result['disabled'] ?? null;
            self::assertIsArray($disabled);
            self::assertIsArray($disabled['controller']);
            self::assertIsArray($disabled['closure']);
            self::assertSame(403, $disabled['controller']['status']);
            self::assertSame('PLUGIN_DISABLED', $disabled['controller']['code']);
            self::assertSame(403, $disabled['closure']['status']);
            self::assertSame('PLUGIN_DISABLED', $disabled['closure']['code']);
            self::assertIsArray($disabled['fallback']);
            self::assertSame(403, $disabled['fallback']['status']);
            self::assertSame('PLUGIN_DISABLED', $disabled['fallback']['code']);
            self::assertSame(['status' => 200, 'code' => '', 'body' => 'asm-host-ok'], $disabled['host']);
            self::assertSame(['controller' => 1, 'closure' => 1, 'fallback' => 1, 'host' => 2], $disabled['hits']);

            $removed = $result['removed'] ?? null;
            self::assertIsArray($removed);
            self::assertIsArray($removed['controller']);
            self::assertIsArray($removed['closure']);
            self::assertSame(403, $removed['controller']['status']);
            self::assertSame('PLUGIN_DISABLED', $removed['controller']['code']);
            self::assertSame(403, $removed['closure']['status']);
            self::assertSame('PLUGIN_DISABLED', $removed['closure']['code']);
            self::assertIsArray($removed['fallback']);
            self::assertSame(403, $removed['fallback']['status']);
            self::assertSame('PLUGIN_DISABLED', $removed['fallback']['code']);
            self::assertSame(['status' => 200, 'code' => '', 'body' => 'asm-host-ok'], $removed['host']);
            self::assertSame(['controller' => 1, 'closure' => 1, 'fallback' => 1, 'host' => 3], $removed['hits']);
        } finally {
            $assemblyHost->remove();
        }
    }

    /** 按演练账本的落盘格式写状态；账本锁由子进程持有到退出，父进程不实例化账本。 */
    private function writeLedger(string $state): void
    {
        $row = ['version' => '0.1.0', 'state' => $state, 'state_version' => 1];
        $this->write('ledger.state', (string) json_encode(['sand-legacy' => $row, 'sand-contract' => $row]));
    }

    /** @return array<mixed> */
    private function boot(string $mode = ''): array
    {
        exec($this->bootCommand($mode) . ' 2>&1', $output, $code);
        $result = json_decode((string) end($output), true);
        self::assertSame(0, $code, implode("\n", $output));
        self::assertIsArray($result, implode("\n", $output));

        return $result;
    }

    /**
     * 放好前端入口文件，宿主自带的 SPA 兜底才会应答（未安装时跳转安装页）。
     *
     * @return array<mixed>
     */
    private function bootWithSpa(): array
    {
        $this->write('server/public/index.html', 'spa');

        return $this->boot('registration-forms');
    }

    private function bootCommand(string $mode): string
    {
        return 'env APP_ENV=test SAND_PLUGIN_DIR=' . escapeshellarg($this->pluginRoot()) . ' '
            . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__, 2) . '/Support/plugin-host-child.php')
            . ' ' . escapeshellarg($this->host()) . ' ' . escapeshellarg($mode);
    }

    private function appendLegacyRoute(string $statement): void
    {
        self::assertNotFalse(file_put_contents($this->pluginRoot() . '/sand-legacy/config/route.php', $statement . "\n", FILE_APPEND));
    }

    private function writeLegacyPlugin(): void
    {
        $this->write('custom-plugins/sand-legacy/manifest.json', '{}');
        $this->write('custom-plugins/sand-legacy/config/app.php', "<?php\nreturn ['enable' => true];\n");
        $this->write('custom-plugins/sand-legacy/config/autoload.php', "<?php\nreturn ['files' => [dirname(__DIR__) . '/classes.php']];\n");
        $this->write('custom-plugins/sand-legacy/config/bootstrap.php', "<?php\nreturn [\\plugin\\sandlegacy\\Boot::class];\n");
        $this->write('custom-plugins/sand-legacy/classes.php', <<<'PHP'
<?php
namespace plugin\sandlegacy {
    final class Boot implements \Webman\Bootstrap
    {
        public static function start(mixed $worker): void
        {
            file_put_contents(dirname(BASE_PATH) . '/legacy-booted', '1');
        }
    }
}
namespace plugin\sandlegacy\controller {
    final class PingController
    {
        public function index(\Webman\Http\Request $request): \support\Response
        {
            file_put_contents(dirname(BASE_PATH) . '/hits-controller', '1', FILE_APPEND);
            return new \support\Response(200, [], 'legacy-ok');
        }

        public function cold(\Webman\Http\Request $request): \support\Response
        {
            file_put_contents(dirname(BASE_PATH) . '/hits-cold', '1', FILE_APPEND);
            return new \support\Response(200, [], 'cold-controller-ok');
        }
    }
}
namespace plugin\sandlegacy\app\controller {
    final class Home
    {
        public function index(\Webman\Http\Request $request): \support\Response
        {
            file_put_contents(dirname(BASE_PATH) . '/hits-home', '1', FILE_APPEND);
            return new \support\Response(200, [], 'home-ok');
        }
    }
}
namespace SandLegacyCustom\Http {
    final class CustomController
    {
        public function index(\Webman\Http\Request $request): \support\Response
        {
            file_put_contents(dirname(BASE_PATH) . '/hits-custom', '1', FILE_APPEND);
            return new \support\Response(200, [], 'custom-ok');
        }
    }
}
PHP);
        $this->write('custom-plugins/sand-legacy/config/route.php', <<<'PHP'
<?php
\Webman\Route::get('/legacy/ping', [\plugin\sandlegacy\controller\PingController::class, 'index']);
\Webman\Route::get('/legacy/cold-controller', [\plugin\sandlegacy\controller\PingController::class, 'cold']);
\Webman\Route::get('/legacy/custom', [\SandLegacyCustom\Http\CustomController::class, 'index']);
\Webman\Route::get('/legacy/closure', static function (): \support\Response {
    file_put_contents(dirname(BASE_PATH) . '/hits-closure', '1', FILE_APPEND);
    return new \support\Response(200, [], 'closure-ok');
});
\Webman\Route::get('/legacy/cold-closure', static function (): \support\Response {
    file_put_contents(dirname(BASE_PATH) . '/hits-cold', '1', FILE_APPEND);
    return new \support\Response(200, [], 'cold-closure-ok');
});
\Webman\Route::group('/legacy', static function (): void {
    \Webman\Route::get('/shared/{id}', [\HostSharedAction::class, 'index']);
});
\Webman\Route::fallback(static function (): \support\Response {
    file_put_contents(dirname(BASE_PATH) . '/hits-fallback', '1', FILE_APPEND);
    return new \support\Response(200, [], 'fallback-ok');
}, 'sand-legacy');
PHP);
    }

    /** 没有清单的普通 Webman 插件不归账本管理。 */
    private function writePlainPlugin(): void
    {
        $this->write('custom-plugins/plainapp/config/app.php', "<?php\nreturn ['enable' => true];\n");
        $this->write('custom-plugins/plainapp/config/autoload.php', "<?php\nreturn ['files' => [dirname(__DIR__) . '/classes.php']];\n");
        $this->write('custom-plugins/plainapp/classes.php', "<?php\nnamespace plugin\\plainapp\\controller;\n"
            . "final class PlainController {\n"
            . "    public function index(\$request) { return new \\support\\Response(200, [], 'plain-ok'); }\n}\n");
        $this->write('custom-plugins/plainapp/config/route.php', "<?php\n"
            . "\\Webman\\Route::get('/plain/ping', [\\plugin\\plainapp\\controller\\PlainController::class, 'index']);\n");
    }

    private function writeContractPlugin(): void
    {
        $this->write('custom-plugins/sand-contract/manifest.json', '{}');
        $this->write('custom-plugins/sand-contract/config/app.php', "<?php\nreturn ['enable' => true];\n");
        $this->write('custom-plugins/sand-contract/config/autoload.php', "<?php\nreturn ['files' => [dirname(__DIR__) . '/classes.php']];\n");
        $this->write('custom-plugins/sand-contract/classes.php', "<?php\nnamespace plugin\\sandcontract\\controller;\n"
            . "final class NoteController {\n"
            . "    public function index(\$request) { return new \\support\\Response(200, [], 'contract-ok'); }\n}\n");
        $this->write('custom-plugins/sand-contract/contract/openapi.yaml', <<<'YAML'
            openapi: 3.1.0
            info: {title: contract, version: "0.1"}
            paths:
              /api/admin/v1/plugin/sand-contract/notes:
                get:
                  operationId: sandContractNotesIndex
                  summary: 示例记录列表
                  tags: [sand-contract]
                  x-handler: 'plugin\sandcontract\controller\NoteController::index'
                  x-permission: public
                  responses: {'200': {description: ok}}
            YAML);
    }

    private function host(): string
    {
        return $this->dir . '/server';
    }

    private function pluginRoot(): string
    {
        return $this->dir . '/custom-plugins';
    }

    private function write(string $path, string $content): void
    {
        $file = $this->dir . '/' . $path;
        if (!is_dir(dirname($file))) {
            self::assertTrue(mkdir(dirname($file), 0755, true));
        }
        file_put_contents($file, $content);
    }

    private static function copyTree(string $from, string $to): void
    {
        if (!is_dir($to)) {
            self::assertTrue(mkdir($to, 0755, true));
        }
        foreach (array_diff(scandir($from) ?: [], ['.', '..']) as $item) {
            is_dir("{$from}/{$item}") ? self::copyTree("{$from}/{$item}", "{$to}/{$item}") : copy("{$from}/{$item}", "{$to}/{$item}");
        }
    }
}
