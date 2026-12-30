<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Bootstrap;

use PHPUnit\Framework\TestCase;
use Sandadmin\Contract\Build\ContractBuild;
use Sandadmin\Contract\GeneratedIntegrity;
use Sandadmin\Tests\Support\FileKit;
use Sandadmin\Tests\Support\PackageKit;

/**
 * SAND_PLUGIN_DIR 指向默认目录之外时的整机启动：启停状态决定插件启动项与
 * 旧式路由是否装载，契约式路由停用时回 403，启停与启动守卫用同一插件根。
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
        $this->write('server/build-manifest.json', '{"build_kind":"development"}');
        $this->write('contract/openapi.yaml', (string) file_get_contents(PackageKit::repoRoot() . '/contract/openapi.yaml'));
        $this->writeLegacyPlugin();
        $this->writeContractPlugin();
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
            'legacy_boot' => false,
            'contract_registered' => true,
            'contract_status' => 403,
            'contract_body' => 'PLUGIN_DISABLED',
        ], array_diff_key($this->boot(), ['legacy_body' => true]));
    }

    public function testEnabledPluginsServeAfterRestartAndStopOnDisable(): void
    {
        $this->writeLedger('installed');

        self::assertSame([
            'legacy_status' => 200,
            'legacy_body' => 'legacy-ok',
            'legacy_boot' => true,
            'contract_registered' => true,
            'contract_status' => 200,
            'contract_body' => 'contract-ok',
        ], $this->boot());

        $stopped = $this->boot('disable-after-boot');
        self::assertSame(403, $stopped['legacy_status']);
        self::assertStringContainsString('PLUGIN_DISABLED', json_encode($stopped['legacy_body'], JSON_THROW_ON_ERROR));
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
        $command = 'env APP_ENV=test SAND_PLUGIN_DIR=' . escapeshellarg($this->pluginRoot()) . ' '
            . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__, 2) . '/Support/plugin-host-child.php')
            . ' ' . escapeshellarg($this->host()) . ' ' . escapeshellarg($mode) . ' 2>&1';
        exec($command, $output, $code);
        $result = json_decode((string) end($output), true);
        self::assertSame(0, $code, implode("\n", $output));
        self::assertIsArray($result, implode("\n", $output));

        return $result;
    }

    private function writeLegacyPlugin(): void
    {
        $this->write('custom-plugins/sand-legacy/manifest.json', '{}');
        $this->write('custom-plugins/sand-legacy/config/app.php', "<?php\nreturn ['enable' => true];\n");
        $this->write('custom-plugins/sand-legacy/config/autoload.php', "<?php\nreturn ['files' => [dirname(__DIR__) . '/classes.php']];\n");
        $this->write('custom-plugins/sand-legacy/config/bootstrap.php', "<?php\nreturn [\\plugin\\sandlegacy\\Boot::class];\n");
        $this->write('custom-plugins/sand-legacy/classes.php', "<?php\nnamespace plugin\\sandlegacy {\n"
            . "    final class Boot implements \\Webman\\Bootstrap {\n"
            . "        public static function start(mixed \$worker): void { file_put_contents(dirname(BASE_PATH) . '/legacy-booted', '1'); }\n    }\n}\n"
            . "namespace plugin\\sandlegacy\\controller {\n"
            . "    final class PingController {\n"
            . "        public function index(\$request) { return new \\support\\Response(200, [], 'legacy-ok'); }\n    }\n}\n");
        $this->write('custom-plugins/sand-legacy/config/route.php', "<?php\n"
            . "\\Webman\\Route::get('/legacy/ping', [\\plugin\\sandlegacy\\controller\\PingController::class, 'index']);\n");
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
