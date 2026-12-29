<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Integration\Infra\Db;

use PHPUnit\Framework\TestCase;
use plugin\sandadmin\app\command\InstallEnvironment;
use Sandadmin\Infra\Migration\MigrationCommand;
use Sandadmin\Module\Auth\AdminInitializer;
use Sandadmin\Tests\Support\TlsProxyHarness;

/** 生产首装闭环：真实 TLS 空库执行迁移，再由 sand:install 同一连接路径创建初始管理员。 */
final class InstallerTlsTransportTest extends TestCase
{
    private string $scheme = '';

    protected function setUp(): void
    {
        $url = getenv('SAND_TEST_DB_URL');
        if (!is_string($url)) {
            self::fail('需要 SAND_TEST_DB_URL');
        }
        $scheme = (string) (parse_url($url, PHP_URL_SCHEME) ?? '');
        if (!in_array($scheme, ['pgsql', 'mysql'], true)) {
            self::fail('未知测试库方言');
        }
        $this->scheme = $scheme;
    }

    public function testInstallerChainMigratesEmptyDatabaseAndCreatesInitialAdminOverTls(): void
    {
        $fixture = TlsProxyHarness::good($this->scheme);
        $config = $fixture['config'];
        $tls = $config['tls'];
        $values = [
            'APP_ENV' => 'production',
            'DB_TYPE' => $this->scheme,
            'DB_HOST' => $config['host'],
            'DB_PORT' => (string) $config['port'],
            'DB_NAME' => $config['database'],
            'DB_USER' => $config['username'],
            'DB_PASSWORD' => $config['password'],
            'DB_TLS_MODE' => 'verify-full',
            'DB_TLS_CA' => $tls['ca'],
        ];

        ob_start();
        try {
            $migrationExit = MigrationCommand::execute(
                [
                    'migrate.php',
                    'up',
                    '--dsn=' . InstallEnvironment::databaseUrl($values),
                    '--recovery-point=tls-install-' . $this->scheme . '-' . bin2hex(random_bytes(4)),
                ],
                InstallEnvironment::serverRoot(),
                null,
                ['APP_ENV' => 'test', 'SAND_MIGRATION_ACTOR' => 'integration-test'],
            );
        } finally {
            $migrationOutput = (string) ob_get_clean();
        }
        self::assertSame(0, $migrationExit, $migrationOutput);

        $connection = InstallEnvironment::connectDbal($values);
        try {
            $password = 'Aa1' . bin2hex(random_bytes(6));
            $created = (new AdminInitializer($connection))->initialize('admin', $password, '13900001111', '管理员');
            self::assertTrue($created['created']);
            self::assertSame('completed', $connection->fetchOne('SELECT setup_state FROM sand_system_installation WHERE id = 1'));
            $hash = $connection->fetchOne('SELECT password_hash FROM sand_system_user WHERE id = ?', [$created['user_id']]);
            self::assertIsString($hash);
            self::assertTrue(password_verify($password, $hash));
        } finally {
            $connection->close();
        }
    }
}
