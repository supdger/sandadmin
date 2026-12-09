<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Deployment;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/** deploy/ 与 tools/release/ 的静态契约：双库、健康检查、非 root、发布清单。 */
final class ReleasePackagingComposeTest extends TestCase
{
    private const ROOT = __DIR__ . '/../../../..';

    public function testComposeUsesPostgresRedisAndIsolatedRuntime(): void
    {
        $compose = self::assoc(Yaml::parseFile(self::ROOT . '/deploy/compose.yaml'), 'compose.yaml');
        $services = self::assoc($compose['services'] ?? null, 'services');
        foreach (['app', 'db', 'redis', 'web'] as $service) {
            self::assertArrayHasKey($service, $services);
        }

        $app = self::assoc($services['app'] ?? null, 'app');
        self::assertSame(true, $app['read_only'] ?? null);
        self::assertSame('10001:10001', $app['user'] ?? null);
        self::assertContains('ALL', self::listOf($app['cap_drop'] ?? null, 'app.cap_drop'));
        $volumes = self::assoc($compose['volumes'] ?? null, 'volumes');
        self::assertArrayHasKey('app_runtime', $volumes);
        $healthcheck = self::assoc($app['healthcheck'] ?? null, 'app.healthcheck');
        $healthParts = [];
        foreach (self::listOf($healthcheck['test'] ?? null, 'app.healthcheck.test') as $part) {
            self::assertIsString($part);
            $healthParts[] = $part;
        }
        $health = implode(' ', $healthParts);
        self::assertStringContainsString('/health/live', $health);
        self::assertStringContainsString('/health/ready', $health);

        $db = self::assoc($services['db'] ?? null, 'db');
        $redis = self::assoc($services['redis'] ?? null, 'redis');
        self::assertSame('postgres:${POSTGRES_VERSION:-15}', $db['image'] ?? null);
        self::assertSame('redis:7.4-alpine', $redis['image'] ?? null);
        self::assertSame(true, $db['read_only'] ?? null);
        self::assertSame(true, $redis['read_only'] ?? null);
    }

    public function testMysqlOverrideUsesMysql84AndSeparateVolume(): void
    {
        $compose = self::assoc(Yaml::parseFile(self::ROOT . '/deploy/compose.mysql.yaml'), 'compose.mysql.yaml');
        $services = self::assoc($compose['services'] ?? null, 'services');
        $db = self::assoc($services['db'] ?? null, 'db');
        self::assertSame('mysql:8.4', $db['image'] ?? null);
        $volumes = self::assoc($compose['volumes'] ?? null, 'volumes');
        self::assertArrayHasKey('mysql_data', $volumes);
        $app = self::assoc($services['app'] ?? null, 'app');
        $environment = self::assoc($app['environment'] ?? null, 'app.environment');
        self::assertSame('mysql', $environment['DB_TYPE'] ?? null);
    }

    public function testCaddyExposesHealthAliasesAndDockerfileRunsNonRoot(): void
    {
        $caddy = file_get_contents(self::ROOT . '/deploy/Caddyfile');
        self::assertIsString($caddy);
        self::assertStringContainsString('/healthz', $caddy);
        self::assertStringContainsString('/readyz', $caddy);
        self::assertStringContainsString('/health/live', $caddy);
        self::assertStringContainsString('/health/ready', $caddy);

        $dockerfile = file_get_contents(self::ROOT . '/deploy/Dockerfile');
        self::assertIsString($dockerfile);
        self::assertStringContainsString('USER sandadmin', $dockerfile);
        self::assertStringContainsString('--uid 10001', $dockerfile);
        self::assertStringContainsString('HEALTHCHECK', $dockerfile);
    }

    public function testReleaseScriptsRequireMetadataLicenseNoticeAndChecksums(): void
    {
        foreach (['build-release.sh', 'verify-release.sh'] as $script) {
            $path = self::ROOT . '/tools/release/' . $script;
            self::assertFileExists($path);
            self::assertTrue(is_executable($path), $script . ' 必须可执行');
        }
        $verify = file_get_contents(self::ROOT . '/tools/release/verify-release.sh');
        self::assertIsString($verify);
        foreach (['LICENSE', 'NOTICE', 'release-metadata.json', 'SHA256SUMS', '敏感文件 0', '调试残余 0', 'sha256sum -c'] as $needle) {
            self::assertStringContainsString($needle, $verify);
        }
    }

    /** @return array<string, mixed> */
    private static function assoc(mixed $value, string $label): array
    {
        if (!is_array($value)) {
            self::fail($label . ' 不是关联数组');
        }
        $result = [];
        foreach ($value as $key => $item) {
            if (!is_string($key)) {
                self::fail($label . ' 含有非字符串键');
            }
            $result[$key] = $item;
        }

        return $result;
    }

    /** @return list<mixed> */
    private static function listOf(mixed $value, string $label): array
    {
        if (!is_array($value)) {
            self::fail($label . ' 不是列表');
        }

        return array_values($value);
    }
}
