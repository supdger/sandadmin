<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Module\Package;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Sandadmin\Contract\Generated\ErrorCodeRegistry;
use Sandadmin\Module\Package\MemoryPluginRegistry;
use Sandadmin\Module\Package\PackageJournal;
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
                . ' --work-dir ' . escapeshellarg($root . '/work')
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

    /** @return iterable<string, array{string, string}> 命令与操作对象 */
    public static function pluginChanges(): iterable
    {
        foreach (['install', 'install-enable', 'upgrade'] as $command) {
            yield $command => [$command, 'flow.zip'];
        }
        foreach (['enable', 'disable', 'uninstall'] as $command) {
            yield $command => [$command, 'flow'];
        }
    }

    /** 数据库地址不可达仍得到明确拒绝，证明拒绝发生在开库之前；工作目录没建出来，证明没有暂存安装包。 */
    #[DataProvider('pluginChanges')]
    public function testLeasedHostRefusesPluginChangeBeforeAnyWrite(string $command, string $operand): void
    {
        $root = FileKit::scratchRoot();
        self::assertTrue(mkdir($root, 0700));
        try {
            PackageKit::releaseZip($root . '/flow.zip', 'flow');
            $process = proc_open(
                [PHP_BINARY, PackageKit::repoRoot() . '/tools/package-ops', $command,
                    $operand === 'flow.zip' ? $root . '/flow.zip' : $operand,
                    '--work-dir', $root . '/work', '--plugin-dir', $root . '/plugin', '--trust-dir', $root . '/trust', '--allow-unsigned'],
                [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes,
                null,
                ['DB_LEGACY_SNOWFLAKE_MODE' => 'leased', 'SAND_DB_URL' => 'pgsql://nobody:x@127.0.0.1:1/none'] + getenv(),
            );
            self::assertIsResource($process);
            $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);

            self::assertSame(1, proc_close($process), $output);
            self::assertStringContainsString('error_code: ' . ErrorCodeRegistry::PLUGIN_OPERATION_FORBIDDEN, $output);
            self::assertStringContainsString('legacy-id-cutover.md', $output);
            self::assertStringNotContainsString('Uncaught', $output);
            self::assertSame(['flow.zip'], array_values(array_diff(scandir($root) ?: [], ['.', '..'])));
        } finally {
            FileKit::removeTree($root);
        }
    }

    public function testRepoRootEnvSuppliesDatabaseForSelectedCheckout(): void
    {
        $root = sys_get_temp_dir() . '/sand-package-ops-' . bin2hex(random_bytes(6));
        if (!mkdir($root . '/checkout/server', 0700, true)) {
            self::fail('无法创建临时测试目录');
        }
        try {
            file_put_contents(
                $root . '/checkout/server/.env',
                "SAND_DB_URL=oracle://deploy:s3cr3t-word@db.internal:1521/app\n",
            );
            $script = PackageKit::repoRoot() . '/tools/package-ops';
            $command = 'env -u SAND_DB_URL -u DB_TYPE -u DB_HOST -u DB_PORT -u DB_NAME -u DB_USER -u DB_PASSWORD '
                . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($script)
                . ' trust-add deploy-local /tmp/no-key.pub --repo-root ' . escapeshellarg($root . '/checkout') . ' 2>&1';

            exec($command, $output, $code);

            $stderr = implode("\n", $output);
            self::assertSame(2, $code, $stderr);
            self::assertStringContainsString('协议不支持：oracle', $stderr);
        } finally {
            FileKit::removeTree($root);
        }
    }

    public function testHostDbTypeHyphenAndCaseAreNormalized(): void
    {
        $script = PackageKit::repoRoot() . '/tools/package-ops';
        $command = 'env -u SAND_DB_URL DB_TYPE=pdo-pgsql DB_HOST=127.0.0.1 DB_PORT=1 DB_NAME=package_ops_test DB_USER=package_ops_test DB_PASSWORD=p4ckage-secret '
            . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($script)
            . ' trust-add deploy-local /tmp/no-key.pub 2>&1';

        exec($command, $output, $code);

        $stderr = implode("\n", $output);
        self::assertSame(1, $code, $stderr);
        self::assertStringContainsString('操作中断：', $stderr);
        self::assertStringNotContainsString('协议不支持', $stderr);
        self::assertStringNotContainsString('p4ckage-secret', $stderr);
    }

    public function testDbOptionOnlyAcceptsSupportedDrivers(): void
    {
        $script = PackageKit::repoRoot() . '/tools/package-ops';
        $command = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($script)
            . ' check /tmp/no-package.zip --db oracle 2>&1';

        exec($command, $output, $code);

        $stderr = implode("\n", $output);
        self::assertSame(2, $code, $stderr);
        self::assertStringContainsString('--db 只认 pgsql|mysql', $stderr);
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

    public function testRecoverWithoutDatabaseKeepsJournalAndPluginDirectory(): void
    {
        $root = $this->lifecycleCheckout();
        try {
            $work = $root . '/work';
            self::assertTrue(mkdir($work, 0755, true));
            $plugin = $root . '/server/plugin/sand-hello';
            self::assertTrue(mkdir($plugin, 0755, true));
            file_put_contents($plugin . '/manifest.json', PackageKit::fixtureManifest('sand-hello'));
            $writer = new PackageJournal($work, $root . '/server/plugin', new MemoryPluginRegistry());
            $id = $writer->begin('install', 'sand-hello', 'keep', $plugin);
            $writer->setPaths($id, staged: $work . '/staged-' . $id);
            $writer->mark($id, 'staged');
            $journalFile = $work . '/' . $id . '.json';
            $journal = file_get_contents($journalFile);
            self::assertIsString($journal);

            $script = PackageKit::repoRoot() . '/tools/package-ops';
            $command = 'env -u SAND_DB_URL -u DB_TYPE -u DB_HOST -u DB_PORT -u DB_NAME -u DB_USER -u DB_PASSWORD -u SAND_PLUGIN_DIR '
                . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($script)
                . ' recover --repo-root ' . escapeshellarg($root)
                . ' --work-dir ' . escapeshellarg($work)
                . ' --plugin-dir ' . escapeshellarg($root . '/server/plugin')
                . ' --trust-dir ' . escapeshellarg($root . '/trust') . ' 2>&1';

            exec($command, $output, $code);

            $text = implode("\n", $output);
            self::assertSame(2, $code, $text);
            self::assertStringContainsString('没有可用账本', $text);
            self::assertSame($journal, file_get_contents($journalFile));
            self::assertFileExists($plugin . '/manifest.json');
        } finally {
            FileKit::removeTree($root);
        }
    }

    public function testMemoryLifecycleRequiresExplicitEnableAfterInstallAndReinstall(): void
    {
        $root = $this->lifecycleCheckout();
        try {
            $zip = $root . '/sand-hello.zip';
            PackageKit::fixtureZip($zip, 'sand-hello');
            self::assertSame(0, $this->runLifecycleCli($root, ['install', $zip, '--allow-unsigned'])['code']);
            $registry = $this->readLifecycleSnapshot($root);
            self::assertSame('disabled', $registry['state']);

            self::assertSame(0, $this->runLifecycleCli($root, ['enable', 'sand-hello'])['code']);
            $enabled = $this->readLifecycleSnapshot($root);
            self::assertSame('0.1.0', $enabled['state'] === 'enabled' ? $enabled['version'] : null);

            $upgrade = $root . '/sand-hello-v2.zip';
            PackageKit::fixtureZip($upgrade, 'sand-hello', PackageKit::fixtureManifest('sand-hello', ['version' => '0.2.0']));
            self::assertSame(0, $this->runLifecycleCli($root, ['upgrade', $upgrade, '--allow-unsigned'])['code']);
            $upgraded = $this->readLifecycleSnapshot($root);
            self::assertSame('0.2.0', $upgraded['state'] === 'enabled' ? $upgraded['version'] : null);

            self::assertSame(0, $this->runLifecycleCli($root, ['uninstall', 'sand-hello'])['code']);
            self::assertSame(1, $this->runLifecycleCli($root, ['enable', 'sand-hello'])['code']);
            self::assertSame(0, $this->runLifecycleCli($root, ['install', $upgrade, '--allow-unsigned'])['code']);
            $reinstalled = $this->readLifecycleSnapshot($root);
            self::assertSame('disabled', $reinstalled['state']);
            self::assertSame(0, $this->runLifecycleCli($root, ['enable', 'sand-hello'])['code']);
            self::assertSame('enabled', $this->readLifecycleSnapshot($root)['state']);
            self::assertSame('0.2.0', $this->readLifecycleSnapshot($root)['version']);
        } finally {
            FileKit::removeTree($root);
        }
    }

    public function testEnableRejectsChangedFilesAndCanRetryWithoutReinstall(): void
    {
        $root = $this->lifecycleCheckout();
        try {
            $zip = $root . '/sand-hello.zip';
            PackageKit::fixtureZip($zip, 'sand-hello');
            self::assertSame(0, $this->runLifecycleCli($root, ['install', $zip, '--allow-unsigned'])['code']);
            $path = $root . '/server/plugin/sand-hello/manifest.json';
            $original = file_get_contents($path);
            self::assertIsString($original);
            $before = $this->readLifecycleSnapshot($root);
            file_put_contents($path, $original . "\n");

            $failed = $this->runLifecycleCli($root, ['enable', 'sand-hello']);

            self::assertSame(1, $failed['code']);
            self::assertStringContainsString('插件文件与安装记录不一致', $failed['output']);
            $after = $this->readLifecycleSnapshot($root);
            self::assertSame('disabled', $after['state']);
            self::assertSame($before['state_version'], $after['state_version']);
            file_put_contents($path, $original);
            self::assertSame(0, $this->runLifecycleCli($root, ['enable', 'sand-hello'])['code']);
            $enabled = $this->readLifecycleSnapshot($root);
            self::assertSame('enabled', $enabled['state']);
            self::assertSame($before['state_version'] + 1, $enabled['state_version']);
            self::assertSame(0, $this->runLifecycleCli($root, ['enable', 'sand-hello'])['code']);
            self::assertSame($enabled['state_version'], $this->readLifecycleSnapshot($root)['state_version']);
        } finally {
            FileKit::removeTree($root);
        }
    }

    /** @return array{version: string, state: string, state_version: int} */
    private function readLifecycleSnapshot(string $root): array
    {
        $raw = file_get_contents($root . '/work/registry.state');
        self::assertIsString($raw);
        $rows = json_decode($raw, true);
        self::assertIsArray($rows);
        $row = $rows['sand-hello'] ?? null;
        self::assertIsArray($row);
        self::assertIsString($row['version'] ?? null);
        self::assertIsString($row['state'] ?? null);
        self::assertIsInt($row['state_version'] ?? null);

        return ['version' => $row['version'], 'state' => $row['state'], 'state_version' => $row['state_version']];
    }

    private function lifecycleCheckout(): string
    {
        $root = FileKit::scratchRoot();
        foreach (['contract', 'server/plugin/sandadmin/config'] as $directory) {
            self::assertTrue(mkdir($root . '/' . $directory, 0755, true));
        }
        self::assertTrue(copy(PackageKit::repoRoot() . '/contract/openapi.yaml', $root . '/contract/openapi.yaml'));
        self::assertNotFalse(file_put_contents($root . '/server/build-manifest.json', '{"build_kind":"development"}'));

        return $root;
    }

    /** @param list<string> $arguments
     * @return array{code: int, output: string}
     */
    private function runLifecycleCli(string $root, array $arguments): array
    {
        $command = escapeshellarg(PHP_BINARY) . ' -d ' . escapeshellarg('sys_temp_dir=' . sys_get_temp_dir())
            . ' ' . escapeshellarg(PackageKit::repoRoot() . '/tools/package-ops');
        foreach (array_merge($arguments, ['--registry', 'memory', '--repo-root', $root, '--work-dir', $root . '/work']) as $argument) {
            $command .= ' ' . escapeshellarg($argument);
        }
        exec($command . ' 2>&1', $output, $code);
        $text = implode("\n", $output);
        self::assertStringNotContainsString('Fatal error', $text, $text);

        return ['code' => $code, 'output' => $text];
    }

}
