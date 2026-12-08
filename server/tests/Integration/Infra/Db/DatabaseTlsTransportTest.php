<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Integration\Infra\Db;

use PHPUnit\Framework\TestCase;
use Sandadmin\Tests\Support\TlsProxyHarness;

/**
 * 双库真实驱动 TLS 矩阵：正向链路确能完成 SQL；错误主机、错误 CA、过期证书、
 * 无 TLS 都在驱动握手或启动核验阶段失败。代理只绕接本任务隔离库。
 */
final class DatabaseTlsTransportTest extends TestCase
{
    private string $scheme = '';

    protected function setUp(): void
    {
        $url = getenv('SAND_TEST_DB_URL');
        if (!is_string($url)) {
            self::markTestSkipped('需要 SAND_TEST_DB_URL');
        }
        $scheme = (string) (parse_url($url, PHP_URL_SCHEME) ?? '');
        if (!in_array($scheme, ['pgsql', 'mysql'], true)) {
            self::markTestSkipped('未知测试库方言');
        }
        $this->scheme = $scheme;
    }

    protected function tearDown(): void
    {
        TlsProxyHarness::cleanup();
    }

    public function testVerifyFullTlsCompletesRealDriverHandshakeAndQuery(): void
    {
        $fixture = TlsProxyHarness::good($this->scheme);
        $pdo = TlsProxyHarness::connect($fixture['config']);
        $statement = $pdo->query('SELECT 1');
        self::assertNotFalse($statement);
        self::assertContains($statement->fetchColumn(), [1, '1']);
    }

    public function testWrongCertificateHostIsRejectedBeforeSessionUse(): void
    {
        $config = TlsProxyHarness::configForCertificate($this->scheme, 'wronghost');
        self::assertDriverFailure($config);
    }

    public function testWrongCertificateAuthorityIsRejectedBeforeSessionUse(): void
    {
        $fixture = TlsProxyHarness::good($this->scheme);
        $config = $fixture['config'];
        $config['tls']['ca'] = $fixture['certificates']['wrong_ca'];
        self::assertDriverFailure($config);
    }

    public function testExpiredCertificateIsRejectedBeforeSessionUse(): void
    {
        $config = TlsProxyHarness::configForCertificate($this->scheme, 'expired');
        self::assertDriverFailure($config);
    }

    public function testPlaintextEndpointIsRejectedWhenVerifyFullIsRequired(): void
    {
        $config = TlsProxyHarness::directTlsConfig($this->scheme);
        self::assertDriverFailure($config);
    }

    /** @param array<string, mixed> $config */
    private static function assertDriverFailure(array $config): void
    {
        try {
            TlsProxyHarness::connect($config);
        } catch (\PDOException|\RuntimeException $error) {
            self::assertNotSame('', $error->getMessage());

            return;
        }
        self::fail('TLS 身份不符或明文端点必须拒绝连接');
    }
}
