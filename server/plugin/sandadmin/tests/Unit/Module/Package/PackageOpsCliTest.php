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

    public function testIndependentDbOptionIsRetired(): void
    {
        $script = PackageKit::repoRoot() . '/tools/package-ops';
        $command = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($script)
            . ' check /tmp/no-package.zip --db pgsql 2>&1';

        exec($command, $output, $code);

        $stderr = implode("\n", $output);
        self::assertSame(2, $code, $stderr);
        self::assertStringContainsString('未知参数：--db', $stderr);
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
