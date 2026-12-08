<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Infra\Runtime;

use PHPUnit\Framework\TestCase;
use Sandadmin\Domain\Http\OutboundException;
use Sandadmin\Domain\Http\OutboundRequest;
use Sandadmin\Infra\Http\CurlOutboundClient;
use Sandadmin\Infra\Runtime\ReleaseSequence;
use Sandadmin\Tests\Support\FileKit;

final class ReleaseSequenceTest extends TestCase
{
    /** @var list<string> */
    private array $roots = [];

    /** @var array<string, array{getenv:string|false,env:mixed,env_exists:bool,server:mixed,server_exists:bool}> */
    private array $envBackup = [];

    protected function tearDown(): void
    {
        foreach ($this->roots as $root) {
            FileKit::removeTree($root);
        }
        $this->roots = [];
        foreach ($this->envBackup as $key => $backup) {
            if ($backup['getenv'] === false) {
                putenv($key);
            } else {
                putenv($key . '=' . $backup['getenv']);
            }
            if ($backup['env_exists']) {
                $_ENV[$key] = $backup['env'];
            } else {
                unset($_ENV[$key]);
            }
            if ($backup['server_exists']) {
                $_SERVER[$key] = $backup['server'];
            } else {
                unset($_SERVER[$key]);
            }
        }
        $this->envBackup = [];
    }

    public function testParseArgsAcceptsDocumentedOptions(): void
    {
        $options = ReleaseSequence::parseArgs([
            '--server-root=/tmp/server',
            '--base-url=http://127.0.0.1:19123',
            '--probe-path=/health/release',
            '--flag-file=/tmp/drain.json',
            '--lb-wait-seconds=1',
            '--ready-timeout-seconds=3',
            '--reload-timeout-seconds=40',
            '--drain-ttl-seconds=90',
            '--dry-run',
        ]);

        self::assertSame('/tmp/server', $options['server_root']);
        self::assertSame(19123, ReleaseSequence::readBasePort($options['base_url']));
        self::assertSame(1, $options['lb_wait_seconds']);
        self::assertSame(40, $options['reload_timeout_seconds']);
        self::assertTrue($options['dry_run']);
    }


    public function testFlagFileDefaultFollowsServerRoot(): void
    {
        $options = ReleaseSequence::parseArgs(['--server-root=/tmp/custom-server']);

        self::assertSame('/tmp/custom-server/runtime/release/drain.json', $options['flag_file']);
    }

    public function testParseArgsRejectsNonHealthProbe(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        ReleaseSequence::parseArgs(['--probe-path=/ready']);
    }


    public function testParseArgsRejectsNonLoopbackBaseUrl(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        ReleaseSequence::parseArgs(['--base-url=http://192.168.1.10:8787']);
    }

    public function testReleaseProbeAllowsExactLowLoopbackPort(): void
    {
        $client = self::probeClient(81, []);

        try {
            $client->request(new OutboundRequest('GET', 'http://127.0.0.1:81/x', [], null, 1, false));
            $this->addToAssertionCount(1);
        } catch (OutboundException $error) {
            self::assertNotSame('ssrf', $error->kind());
        }
    }

    public function testReleaseProbeUsesTargetInstanceOutboundTrustConfig(): void
    {
        $this->backupEnv('SAND_OUTBOUND_SYSTEM_CA_BUNDLE_PATH', 'SAND_OUTBOUND_INTERNAL_CA_PATHS', 'SAND_TEST_CA_DIR');
        $root = $this->scratch();
        mkdir($root . '/certs');
        foreach (['SAND_OUTBOUND_SYSTEM_CA_BUNDLE_PATH', 'SAND_OUTBOUND_INTERNAL_CA_PATHS'] as $key) {
            putenv($key . '=/process-env-wrong.pem');
            $_ENV[$key] = '/process-env-wrong.pem';
            $_SERVER[$key] = '/process-env-wrong.pem';
        }
        putenv('SAND_TEST_CA_DIR=certs');
        $_ENV['SAND_TEST_CA_DIR'] = 'certs';
        $_SERVER['SAND_TEST_CA_DIR'] = 'certs';
        $system = $root . '/certs/system.pem';
        $internal = $root . '/certs/internal.pem';
        file_put_contents($system, self::certificate('release-system-root'));
        file_put_contents($internal, self::certificate('release-internal-ca'));
        $internalUrl = 'file://' . $internal;
        file_put_contents($root . '/.env', "SAND_OUTBOUND_SYSTEM_CA_BUNDLE_PATH=\${SAND_TEST_CA_DIR}/system.pem\nSAND_OUTBOUND_INTERNAL_CA_PATHS={$internalUrl}\n");

        $config = self::outboundConfig($root);
        self::assertSame($system, $config['system_ca_bundle_path']);
        self::assertSame([$internalUrl], $config['internal_ca_paths']);
        self::assertSame('/process-env-wrong.pem', getenv('SAND_OUTBOUND_SYSTEM_CA_BUNDLE_PATH'));

        self::probeClient(81, $config);
    }

    public function testUsagePointsAtOperationsCli(): void
    {
        self::assertStringContainsString('php tools/release-sequence.php', ReleaseSequence::usage());
        self::assertStringNotContainsString('server/bin/release-sequence.php', ReleaseSequence::usage());
    }

    public function testParseArgsRejectsAutoForFixedWait(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        ReleaseSequence::parseArgs(['--lb-wait-seconds=auto']);
    }

    public function testProcessTitleMatchersAreExact(): void
    {
        $startFile = '/repo/server/start.php';
        self::assertTrue(ReleaseSequence::isMasterCommand('WorkerMan: master process  start_file=/repo/server/start.php', $startFile));
        self::assertFalse(ReleaseSequence::isMasterCommand('WorkerMan: master process  start_file=/other/start.php', $startFile));
        self::assertSame(19123, ReleaseSequence::readWorkerPort('WorkerMan: worker process  webman http://0.0.0.0:19123'));
        self::assertNull(ReleaseSequence::readWorkerPort('WorkerMan: worker process  monitor none'));
        self::assertNull(ReleaseSequence::readWorkerPort('php server.php webman http://0.0.0.0:19123'));
    }

    public function testWorkersReplacedRequiresSameCountAndNoOverlap(): void
    {
        self::assertTrue(ReleaseSequence::workersReplaced([101, 102], [103, 104]));
        self::assertFalse(ReleaseSequence::workersReplaced([101, 102], [103]));
        self::assertFalse(ReleaseSequence::workersReplaced([101, 102], [102, 103]));
    }

    public function testReloadTimeoutScalesWithWorkerCount(): void
    {
        self::assertSame(45, ReleaseSequence::reloadTimeout(1, 30));
        self::assertSame(75, ReleaseSequence::reloadTimeout(2, 30));
    }

    public function testPidFileParsingRejectsMalformedContent(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'release-sequence-pid-');
        self::assertIsString($path);
        file_put_contents($path, "bad\n");
        self::assertNull(ReleaseSequence::readPidFile($path));
        file_put_contents($path, "12345\n");
        self::assertSame(12345, ReleaseSequence::readPidFile($path));
        unlink($path);
    }

    /** @param array<string, mixed> $config */
    private static function probeClient(int $port, array $config): CurlOutboundClient
    {
        $method = new \ReflectionMethod(ReleaseSequence::class, 'probeClient');
        $client = $method->invokeArgs(null, [$port, $config]);
        self::assertInstanceOf(CurlOutboundClient::class, $client);

        return $client;
    }

    /** @return array<string, mixed> */
    private static function outboundConfig(string $root): array
    {
        $method = new \ReflectionMethod(ReleaseSequence::class, 'outboundConfig');
        $config = $method->invokeArgs(null, [$root]);
        self::assertIsArray($config);
        $outbound = [];
        foreach ($config as $key => $value) {
            if (is_string($key)) {
                $outbound[$key] = $value;
            }
        }

        return $outbound;
    }

    private function scratch(): string
    {
        $root = FileKit::scratchRoot();
        $this->roots[] = $root;
        mkdir($root, 0777, true);

        return $root;
    }

    private function backupEnv(string ...$keys): void
    {
        foreach ($keys as $key) {
            $this->envBackup[$key] = [
                'getenv' => getenv($key),
                'env' => $_ENV[$key] ?? null,
                'env_exists' => array_key_exists($key, $_ENV),
                'server' => $_SERVER[$key] ?? null,
                'server_exists' => array_key_exists($key, $_SERVER),
            ];
        }
    }

    private static function certificate(string $name): string
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        self::assertInstanceOf(\OpenSSLAsymmetricKey::class, $key);
        $signingKey = $key;
        $csr = openssl_csr_new(['commonName' => $name], $signingKey);
        self::assertInstanceOf(\OpenSSLCertificateSigningRequest::class, $csr);
        self::assertInstanceOf(\OpenSSLAsymmetricKey::class, $signingKey);
        $certificate = openssl_csr_sign($csr, null, $signingKey, 1);
        self::assertInstanceOf(\OpenSSLCertificate::class, $certificate);
        $pem = '';
        self::assertTrue(openssl_x509_export($certificate, $pem));
        self::assertIsString($pem);

        return $pem;
    }
}
