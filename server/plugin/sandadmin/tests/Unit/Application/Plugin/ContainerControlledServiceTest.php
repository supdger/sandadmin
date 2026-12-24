<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Application\Plugin;

use PHPUnit\Framework\TestCase;
use Sandadmin\Application\Plugin\PluginSdk;
use Sandadmin\Domain\Plugin\HostAuditSummaryQueryInterface;
use Sandadmin\Domain\Plugin\HostHealthSummaryQueryInterface;
use Sandadmin\Domain\Plugin\HostOrgStatsQueryInterface;
use Sandadmin\Domain\Plugin\HostTaskSummaryQueryInterface;
use Webman\Config;

/** 正式容器必须按 kernel-api-surface.json 冻结符号解析 controlled_service。 */
final class ContainerControlledServiceTest extends TestCase
{
    public function testContainerResolvesFrozenControlledServiceSymbols(): void
    {
        $configDir = sys_get_temp_dir() . '/sand-container-config-' . getmypid();
        if (!is_dir($configDir)) {
            mkdir($configDir, 0777, true);
        }
        $caFile = $configDir . '/ca.pem';
        file_put_contents($caFile, "-----BEGIN CERTIFICATE-----\nMIIB\n-----END CERTIFICATE-----\n");
        $database = var_export(self::databaseConfig($caFile), true);
        file_put_contents($configDir . '/app.php', "<?php\nreturn ['enable' => true];\n");
        file_put_contents($configDir . '/database.php', "<?php\nreturn " . $database . ";\n");

        Config::clear();
        Config::load($configDir);
        try {
            $container = require dirname(__DIR__, 6) . '/config/container.php';
            if (!$container instanceof \Webman\Container) {
                throw new \RuntimeException('正式容器文件必须返回 Webman\Container');
            }
            $expected = [
                HostOrgStatsQueryInterface::class => \Sandadmin\Application\Plugin\HostOrgQueryService::class,
                HostTaskSummaryQueryInterface::class => \Sandadmin\Application\Plugin\HostTaskQueryService::class,
                HostAuditSummaryQueryInterface::class => \Sandadmin\Application\Plugin\HostAuditQueryService::class,
                HostHealthSummaryQueryInterface::class => \Sandadmin\Application\Plugin\HostHealthQueryService::class,
            ];
            foreach ($expected as $symbol => $implementation) {
                self::assertTrue($container->has($symbol), $symbol . ' 未注册');
                self::assertInstanceOf($implementation, $container->get($symbol));
                self::assertInstanceOf($symbol, $container->get($symbol));
            }
            self::assertInstanceOf(PluginSdk::class, $container->get(PluginSdk::class));
        } finally {
            Config::clear();
            @unlink($configDir . '/app.php');
            @unlink($configDir . '/database.php');
            @unlink($caFile);
            @rmdir($configDir);
        }
    }

    /** @return array<string, mixed> */
    private static function databaseConfig(string $caFile): array
    {
        $connection = [
            'driver' => 'pgsql',
            'host' => 'db.example',
            'port' => 5432,
            'database' => 'host_write',
            'username' => 'appuser',
            'password' => 'pass',
            'tls' => ['mode' => 'verify-full', 'ca' => $caFile],
        ];

        return [
            'connections' => [
                'default' => ['write' => $connection, 'read' => $connection],
            ],
            'migration_connections' => ['default' => $connection],
            'external_configs' => [],
            'connection_definitions' => [[
                'name' => 'default',
                'owner' => 'host',
                'owner_plugin' => null,
                'driver' => 'pdo_pgsql',
                'usage' => 'runtime_write',
                'runtime_config_key' => 'database.connections.default.write',
                'migration_config_key' => null,
                'migration_target_key' => 'pgsql://db.example:5432/host_write/public',
                'connections_per_process' => 1,
            ]],
        ];
    }
}
