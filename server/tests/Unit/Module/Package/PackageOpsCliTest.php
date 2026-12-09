<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Module\Package;

use PHPUnit\Framework\TestCase;
use Sandadmin\Tests\Support\FileKit;
use Sandadmin\Tests\Support\PackageKit;

/**
 * tools/package-ops 的进程级断言：连接串含口令时，
 * 报错不把整条 SAND_DB_URL 打进 stderr（进日志即泄密）。
 */
final class PackageOpsCliTest extends TestCase
{
    private string|false $dbUrl = false;

    protected function setUp(): void
    {
        $this->dbUrl = getenv('SAND_DB_URL');
    }

    protected function tearDown(): void
    {
        if ($this->dbUrl === false) {
            putenv('SAND_DB_URL');
        } else {
            putenv('SAND_DB_URL=' . $this->dbUrl);
        }
    }

    public function testUnsupportedDbSchemeEchoesSchemeNotConnectionString(): void
    {
        putenv('SAND_DB_URL=oracle://deploy:s3cr3t-word@db.internal:1521/app');
        $script = PackageKit::repoRoot() . '/tools/package-ops';
        $zip = PackageKit::repoRoot() . '/does-not-matter.zip';
        $command = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($script)
            . ' install ' . escapeshellarg($zip) . ' --allow-unsigned 2>&1';

        exec($command, $output, $code);

        $stderr = implode("\n", $output);
        self::assertSame(2, $code, $stderr);
        self::assertStringContainsString('协议不支持：oracle', $stderr);
        foreach (['s3cr3t-word', 'deploy', 'db.internal'] as $secret) {
            self::assertStringNotContainsString($secret, $stderr);
        }
    }


    public function testInstallRunsLifecycleHookThroughCli(): void
    {
        $root = sys_get_temp_dir() . '/sand-package-hook-' . bin2hex(random_bytes(6));
        if (!mkdir($root, 0700, true)) {
            self::fail('无法创建临时测试目录');
        }
        try {
            $marker = $root . '/hook-fired';
            $zip = $root . '/sand-hello.zip';
            $hookCode = '<?php' . "\n\n" . 'declare(strict_types=1);' . "\n\n"
                . 'namespace plugin\\sandhello\\app;' . "\n\n"
                . 'use Sandadmin\\Domain\\Plugin\\Lifecycle\\PluginLifecycleEvent;' . "\n"
                . 'use Sandadmin\\Domain\\Plugin\\Lifecycle\\PluginLifecycleHook;' . "\n\n"
                . 'final class HelloLifecycle implements PluginLifecycleHook' . "\n"
                . '{' . "\n"
                . '    public function handle(PluginLifecycleEvent $event): void' . "\n"
                . '    {' . "\n"
                . '        file_put_contents(' . var_export($marker, true) . ', $event->action->value, LOCK_EX);' . "\n"
                . '    }' . "\n\n"
                . '    public function rollback(PluginLifecycleEvent $event): void' . "\n"
                . '    {' . "\n"
                . '    }' . "\n"
                . '}' . "\n";
            $sandPlugin = [
                'schema_version' => 1,
                'app' => 'sand-hello',
                'version' => '0.1.0',
                'license' => 'MIT',
                'permissions' => [
                    'scopes' => ['sand_hello:page:read'],
                    'paths' => ['read' => ['server', 'web'], 'write' => ['runtime']],
                ],
                'requires' => new \stdClass(),
                'compatibility' => [
                    'kernel' => '>=1.0.0 <2.0.0',
                    'php' => '>=8.4.0 <9.0.0',
                    'extensions' => [],
                    'databases' => ['pgsql', 'mysql'],
                ],
                'hooks' => ['install' => 'plugin\\sandhello\\app\\HelloLifecycle'],
            ];
            $document = json_encode($sandPlugin, JSON_UNESCAPED_SLASHES);
            self::assertIsString($document);
            PackageKit::fixtureZip($zip, 'sand-hello', null, [
                'sand-plugin.json' => $document,
                'plugin/sand-hello/app/HelloLifecycle.php' => $hookCode,
            ]);
            putenv('SAND_DB_URL');
            $script = PackageKit::repoRoot() . '/tools/package-ops';
            $command = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($script)
                . ' install ' . escapeshellarg($zip)
                . ' --registry memory --allow-unsigned'
                . ' --work-dir ' . escapeshellarg($root . '/work')
                . ' --plugin-dir ' . escapeshellarg($root . '/plugin')
                . ' --trust-dir ' . escapeshellarg($root . '/trust') . ' 2>&1';

            exec($command, $output, $code);

            $stderr = implode("\n", $output);
            self::assertSame(0, $code, $stderr);
            self::assertSame('install', is_file($marker) ? file_get_contents($marker) : null, $stderr);
            self::assertFileExists($root . '/plugin/sand-hello/manifest.json');
        } finally {
            FileKit::removeTree($root);
        }
    }


    public function testAfterHookFailureRollsBackCliFilesAndRegistry(): void
    {
        $root = sys_get_temp_dir() . '/sand-package-rollback-cli-' . bin2hex(random_bytes(6));
        if (!mkdir($root, 0700, true)) {
            self::fail('无法创建临时测试目录');
        }
        try {
            $zip = $root . '/sand-hello.zip';
            $hookCode = '<?php' . "\n\n" . 'declare(strict_types=1);' . "\n\n"
                . 'namespace plugin\\sandhello\\app;' . "\n\n"
                . 'use Sandadmin\\Domain\\Plugin\\Lifecycle\\PluginLifecycleEvent;' . "\n"
                . 'use Sandadmin\\Domain\\Plugin\\Lifecycle\\PluginLifecycleHook;' . "\n"
                . 'use Sandadmin\\Domain\\Plugin\\Lifecycle\\PluginLifecyclePhase;' . "\n\n"
                . 'final class HelloLifecycle implements PluginLifecycleHook' . "\n"
                . '{' . "\n"
                . '    public function handle(PluginLifecycleEvent $event): void' . "\n"
                . '    {' . "\n"
                . '        if ($event->phase === PluginLifecyclePhase::After) {' . "\n"
                . '            throw new \\RuntimeException(\'after failed\');' . "\n"
                . '        }' . "\n"
                . '    }' . "\n\n"
                . '    public function rollback(PluginLifecycleEvent $event): void' . "\n"
                . '    {' . "\n"
                . '    }' . "\n"
                . '}' . "\n";
            $sandPlugin = [
                'schema_version' => 1,
                'app' => 'sand-hello',
                'version' => '0.1.0',
                'license' => 'MIT',
                'permissions' => [
                    'scopes' => ['sand_hello:page:read'],
                    'paths' => ['read' => ['server', 'web'], 'write' => ['runtime']],
                ],
                'requires' => new \stdClass(),
                'compatibility' => [
                    'kernel' => '>=1.0.0 <2.0.0',
                    'php' => '>=8.4.0 <9.0.0',
                    'extensions' => [],
                    'databases' => ['pgsql', 'mysql'],
                ],
                'hooks' => ['install' => 'plugin\\sandhello\\app\\HelloLifecycle'],
            ];
            $document = json_encode($sandPlugin, JSON_UNESCAPED_SLASHES);
            self::assertIsString($document);
            PackageKit::fixtureZip($zip, 'sand-hello', null, [
                'sand-plugin.json' => $document,
                'plugin/sand-hello/app/HelloLifecycle.php' => $hookCode,
            ]);
            putenv('SAND_DB_URL');
            $script = PackageKit::repoRoot() . '/tools/package-ops';
            $command = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($script)
                . ' install ' . escapeshellarg($zip)
                . ' --registry memory --allow-unsigned'
                . ' --work-dir ' . escapeshellarg($root . '/work')
                . ' --plugin-dir ' . escapeshellarg($root . '/plugin')
                . ' --trust-dir ' . escapeshellarg($root . '/trust') . ' 2>&1';

            exec($command, $output, $code);

            $stderr = implode("\n", $output);
            self::assertSame(1, $code, $stderr);
            self::assertDirectoryDoesNotExist($root . '/plugin/sand-hello');
            $raw = file_get_contents($root . '/work/registry.state');
            self::assertIsString($raw, $stderr);
            $registry = json_decode($raw, true);
            self::assertIsArray($registry);
            $row = $registry['sand-hello'] ?? null;
            if (!is_array($row)) {
                self::fail('演练账本缺少回滚后的插件记录');
            }
            self::assertSame('uninstalled', $row['state'] ?? null, $stderr);
        } finally {
            FileKit::removeTree($root);
        }
    }

    public function testUnreachablePgsqlDsnPassesDriverResolution(): void
    {
        $root = sys_get_temp_dir() . '/sand-package-ops-' . bin2hex(random_bytes(6));
        if (!mkdir($root, 0700, true)) {
            self::fail('无法创建临时测试目录');
        }
        try {
            $zip = $root . '/sand-hello.zip';
            PackageKit::fixtureZip($zip, 'sand-hello');
            putenv('SAND_DB_URL=pgsql://package_ops_test:p4ckage-secret@127.0.0.1:1/package_ops_test');
            $script = PackageKit::repoRoot() . '/tools/package-ops';
            $command = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($script)
                . ' install ' . escapeshellarg($zip)
                . ' --db pgsql --work-dir ' . escapeshellarg($root . '/work')
                . ' --plugin-dir ' . escapeshellarg($root . '/plugin')
                . ' --trust-dir ' . escapeshellarg($root . '/trust')
                . ' --allow-unsigned 2>&1';

            exec($command, $output, $code);

            $stderr = implode("\n", $output);
            self::assertSame(1, $code, $stderr);
            self::assertStringContainsString('操作中断：', $stderr);
            self::assertStringNotContainsString('DriverRequired', $stderr);
            self::assertStringNotContainsString('The options "driver" or "driverClass" are mandatory', $stderr);
            self::assertStringNotContainsString('p4ckage-secret', $stderr);
        } finally {
            FileKit::removeTree($root);
        }
    }

    public function testPubkeyOptionIsRetired(): void
    {
        $script = PackageKit::repoRoot() . '/tools/package-ops';
        $command = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($script)
            . ' check /tmp/no-package.zip --pubkey /tmp/no-key.pub 2>&1';

        exec($command, $output, $code);

        $stderr = implode("\n", $output);
        self::assertSame(2, $code, $stderr);
        self::assertStringContainsString('未知参数：--pubkey', $stderr);
    }

    public function testTrustAddRejectsMemoryRegistryBeforeDatabaseFallback(): void
    {
        $script = PackageKit::repoRoot() . '/tools/package-ops';
        $command = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($script)
            . ' trust-add deploy-local /tmp/no-key.pub --registry memory 2>&1';

        exec($command, $output, $code);

        $stderr = implode("\n", $output);
        self::assertSame(2, $code, $stderr);
        self::assertStringContainsString('不接受 --registry memory', $stderr);
    }
}
