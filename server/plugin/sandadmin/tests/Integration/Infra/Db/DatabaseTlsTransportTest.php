<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Integration\Infra\Db;

use PHPUnit\Framework\TestCase;
use Sandadmin\Tests\Support\TlsProxyHarness;

/**
 * 双库真实驱动 TLS 矩阵：正向链路确能完成 SQL；每个负例在同一代理下均先完成
 * 正确证书成功对照，并精确断言拒绝发生在预期 TLS 握手或证书核验阶段，排除代理故障假通过。
 */
final class DatabaseTlsTransportTest extends TestCase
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

    public function testVerifyFullTlsCompletesRealDriverHandshakeAndQuery(): void
    {
        $this->assertControlProxySucceeds();
    }

    public function testWrongCertificateHostIsRejectedBeforeSessionUse(): void
    {
        $this->assertControlProxySucceeds();
        $config = TlsProxyHarness::configForCertificate($this->scheme, 'wronghost');
        self::assertHandshakeRejection(
            $config,
            '/certificate|host|common name|san|subject|verify|ssl|tls|peer|handshake|身份/i',
            '错主机名证书必须在 TLS 主机核验阶段拒绝',
        );
    }

    public function testWrongCertificateAuthorityIsRejectedBeforeSessionUse(): void
    {
        $fixture = $this->assertControlProxySucceeds();
        $config = $fixture['config'];
        $tls = is_array($config['tls'] ?? null) ? $config['tls'] : [];
        $tls['ca'] = $fixture['certificates']['wrong_ca'];
        $config['tls'] = $tls;
        self::assertHandshakeRejection(
            $config,
            '/certificate|verify|ca|self[- ]signed|unknown|ssl|tls|peer|handshake|信任/i',
            '错误 CA 必须在 TLS 证书链核验阶段拒绝',
        );
    }

    public function testExpiredCertificateIsRejectedBeforeSessionUse(): void
    {
        $this->assertControlProxySucceeds();
        $config = TlsProxyHarness::configForCertificate($this->scheme, 'expired');
        self::assertHandshakeRejection(
            $config,
            '/expired|certificate|verify|ssl|tls|peer|handshake|过期/i',
            '过期证书必须在 TLS 握手阶段拒绝',
        );
    }

    public function testPlaintextEndpointIsRejectedWhenVerifyFullIsRequired(): void
    {
        $this->assertControlProxySucceeds();
        $config = TlsProxyHarness::plaintextEndpointConfig($this->scheme);
        self::assertHandshakeRejection(
            $config,
            '/ssl|tls|secure|does not support|安全传输|握手|未通过验证/i',
            '明文端点必须在 TLS 协商或会话核验阶段拒绝',
        );
    }

    /**
     * 同一代理与正确证书的成功对照：先证实当前代理与后端真实可用，
     * 避免代理未启动或连接被拒导致的负例假通过。
     *
     * @return array{config: array<string, mixed>, certificates: array<string, string>}
     */
    private function assertControlProxySucceeds(): array
    {
        $fixture = TlsProxyHarness::good($this->scheme);
        $lastError = null;
        for ($attempt = 0; $attempt < 3; ++$attempt) {
            try {
                $pdo = TlsProxyHarness::connect($fixture['config']);
                $statement = $pdo->query('SELECT 1');
                self::assertNotFalse($statement);
                self::assertContains($statement->fetchColumn(), [1, '1']);
                $lastError = null;
                break;
            } catch (\PDOException|\RuntimeException $error) {
                // 隔离代理解包 MySQL 首个握手包，偶发后端慢启动会表现为连接被重置；
                // 对照组只负责证明代理链路可用，必须以连续重试后的真实成功为准。
                $lastError = $error;
                usleep(250000);
            }
        }
        if ($lastError instanceof \Throwable) {
            throw $lastError;
        }

        return [
            'config' => $fixture['config'],
            'certificates' => $fixture['certificates'],
        ];
    }

    /** @param array<string, mixed> $config */
    private static function assertHandshakeRejection(array $config, string $expectedPattern, string $description): void
    {
        try {
            TlsProxyHarness::connect($config);
        } catch (\PDOException|\RuntimeException $error) {
            $messages = [$error->getMessage()];
            $prev = $error->getPrevious();
            while ($prev instanceof \Throwable) {
                $messages[] = $prev->getMessage();
                $prev = $prev->getPrevious();
            }
            $combined = implode(' | ', $messages);
            self::assertDoesNotMatchRegularExpression(
                '/connection refused|no route to host|timed out|could not translate host/i',
                $combined,
                '负例测试遇到网络或代理启动故障而非 TLS 握手拒绝：' . $combined,
            );
            self::assertMatchesRegularExpression($expectedPattern, $combined, $description . '，实际错误：' . $combined);

            return;
        }
        self::fail($description);
    }
}
