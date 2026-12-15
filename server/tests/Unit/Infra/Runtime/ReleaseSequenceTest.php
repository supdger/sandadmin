<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Infra\Runtime;

use PHPUnit\Framework\TestCase;
use Sandadmin\Domain\Http\OutboundException;
use Sandadmin\Domain\Http\OutboundRequest;
use Sandadmin\Infra\Http\CurlOutboundClient;
use Sandadmin\Infra\Runtime\ProcessManifest;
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

    private static function copyTree(string $source, string $target): void
    {
        mkdir($target, 0700, true);
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($source, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST,
        );
        foreach ($items as $item) {
            if (!$item instanceof \SplFileInfo) {
                continue;
            }
            $destination = $target . '/' . substr($item->getPathname(), strlen($source) + 1);
            if ($item->isDir()) {
                mkdir($destination, 0700, true);
            } else {
                copy($item->getPathname(), $destination);
            }
        }
    }

    /** @return array{exit_code:int,stdout:string,stderr:string} */
    private static function runPhpScript(string $script): array
    {
        $pipes = [];
        $process = proc_open(
            [PHP_BINARY, $script],
            [
                0 => ['file', '/dev/null', 'r'],
                1 => ['pipe', 'w'],
                2 => ['pipe', 'w'],
            ],
            $pipes,
        );
        self::assertIsResource($process);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return [
            'exit_code' => proc_close($process),
            'stdout' => is_string($stdout) ? $stdout : '',
            'stderr' => is_string($stderr) ? $stderr : '',
        ];
    }

    private static function removeTree(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($items as $item) {
            if (!$item instanceof \SplFileInfo) {
                continue;
            }
            if ($item->isDir()) {
                rmdir($item->getPathname());
            } else {
                unlink($item->getPathname());
            }
        }
        rmdir($dir);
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
        self::assertSame('audit_relay', ReleaseSequence::readWorkerProcessName('WorkerMan: worker process  audit_relay none'));
        self::assertSame('webman', ReleaseSequence::readWorkerProcessName('WorkerMan: worker process  webman http://0.0.0.0:19123'));
        self::assertNull(ReleaseSequence::readWorkerProcessName('php server.php webman http://0.0.0.0:19123'));
    }

    public function testEnabledProcessManifestMatchesWebmanEnableSemantics(): void
    {
        self::assertSame(
            ['audit_relay', 'null_worker', 'webman'],
            ProcessManifest::filterEnabledNames([
                'webman' => [],
                'monitor' => ['enable' => false],
                'audit_relay' => ['enable' => true],
                'null_worker' => ['enable' => null],
                'zero_worker' => ['enable' => '0'],
            ]),
        );
    }

    public function testProcessManifestCliReadsRealConfig(): void
    {
        $root = dirname(__DIR__, 4);
        $result = self::runPhpScript($root . '/bin/process-manifest.php');

        self::assertSame(0, $result['exit_code'], $result['stderr']);
        $decoded = json_decode($result['stdout'], true);
        self::assertIsArray($decoded);
        $processes = $decoded['processes'] ?? null;
        self::assertIsArray($processes);
        self::assertContains('webman', $processes);
        self::assertContains('audit_relay', $processes);
    }

    public function testProcessManifestCliRejectsMissingConfigButAllowsDisabledWorkers(): void
    {
        $sourceRoot = dirname(__DIR__, 4);
        $root = sys_get_temp_dir() . '/process_manifest_' . bin2hex(random_bytes(6));
        mkdir($root . '/bin', 0700, true);
        copy($sourceRoot . '/bin/process-manifest.php', $root . '/bin/process-manifest.php');
        file_put_contents($root . '/start.php', "<?php\n");
        self::assertTrue(symlink($sourceRoot . '/vendor', $root . '/vendor'));
        self::copyTree($sourceRoot . '/config', $root . '/config');
        unlink($root . '/config/process.php');

        try {
            $missing = self::runPhpScript($root . '/bin/process-manifest.php');
            self::assertSame(1, $missing['exit_code']);
            self::assertStringContainsString('config/process.php 必须返回数组', $missing['stderr']);

            file_put_contents($root . '/config/process.php', <<<'PHP_FIXTURE'
<?php
return [
    'webman' => [],
    'monitor' => ['enable' => false],
    'audit_relay' => [],
];
PHP_FIXTURE);
            $enabled = self::runPhpScript($root . '/bin/process-manifest.php');
            self::assertSame(0, $enabled['exit_code'], $enabled['stderr']);
            $decoded = json_decode($enabled['stdout'], true);
            self::assertSame(['processes' => ['audit_relay', 'webman']], $decoded);
        } finally {
            unlink($root . '/vendor');
            self::removeTree($root);
        }
    }

    public function testRunningMasterMissingAuditRelayRejectsGracefulReleaseBeforeDrain(): void
    {
        $root = sys_get_temp_dir() . '/release_sequence_' . bin2hex(random_bytes(6));
        mkdir($root . '/config', 0700, true);
        mkdir($root . '/vendor', 0700, true);
        mkdir($root . '/bin', 0700, true);
        mkdir($root . '/runtime', 0700, true);
        file_put_contents($root . '/start.php', "<?php\n");
        file_put_contents($root . '/bin/process-manifest.php', "<?php\n");
        file_put_contents($root . '/vendor/autoload.php', "<?php\n");
        file_put_contents($root . '/config/server.php', "<?php\nreturn ['stop_timeout' => 30];\n");
        file_put_contents($root . '/config/process.php', <<<'PHP_FIXTURE'
<?php
return [
    'webman' => [],
    'audit_relay' => [],
];
PHP_FIXTURE);
        $masterPid = getmypid();
        self::assertIsInt($masterPid);
        file_put_contents($root . '/runtime/webman.pid', (string) $masterPid);
        $startFile = realpath($root . '/start.php');
        self::assertIsString($startFile);
        $runner = static function (array $command, ?string $cwd) use ($masterPid, $startFile, $root): array {
            unset($cwd);
            if ($command === [PHP_BINARY, $root . '/bin/process-manifest.php']) {
                return ['exit_code' => 0, 'stdout' => '{"processes":["webman","audit_relay"]}', 'stderr' => ''];
            }
            if ($command === ['ps', '-axo', 'pid=,ppid=']) {
                return ['exit_code' => 0, 'stdout' => '987001 ' . $masterPid . "\n", 'stderr' => ''];
            }
            if (($command[0] ?? null) === 'ps' && ($command[4] ?? null) === (string) $masterPid) {
                return ['exit_code' => 0, 'stdout' => 'WorkerMan: master process  start_file=' . $startFile . "\n", 'stderr' => ''];
            }
            if (($command[0] ?? null) === 'ps' && ($command[4] ?? null) === '987001') {
                return ['exit_code' => 0, 'stdout' => "WorkerMan: worker process  webman http://0.0.0.0:19123\n", 'stderr' => ''];
            }

            return ['exit_code' => 127, 'stdout' => '', 'stderr' => 'unexpected command'];
        };
        $flagFile = $root . '/runtime/release/drain.json';

        $exitCode = (new ReleaseSequence($runner))->run([
            '--server-root=' . $root,
            '--base-url=http://127.0.0.1:19123',
            '--flag-file=' . $flagFile,
            '--lb-wait-seconds=0',
        ]);

        self::assertSame(ReleaseSequence::EXIT_USAGE, $exitCode);
        self::assertFileDoesNotExist($flagFile);
        self::removeTree($root);
    }

    public function testDisabledMonitorDoesNotBlockGracefulReleasePreflightWithRelativeServerRoot(): void
    {
        $workingDirectory = getcwd();
        self::assertIsString($workingDirectory);
        $root = $workingDirectory . '/release_sequence_' . bin2hex(random_bytes(6));
        mkdir($root . '/config', 0700, true);
        mkdir($root . '/vendor', 0700, true);
        mkdir($root . '/bin', 0700, true);
        mkdir($root . '/runtime', 0700, true);
        file_put_contents($root . '/start.php', "<?php\n");
        file_put_contents($root . '/bin/process-manifest.php', "<?php\n");
        file_put_contents($root . '/vendor/autoload.php', "<?php\n");
        file_put_contents($root . '/config/server.php', "<?php\nreturn ['stop_timeout' => 30];\n");
        $processes = [
            'webman' => [],
            'monitor' => ['enable' => false],
            'audit_relay' => [],
        ];
        file_put_contents(
            $root . '/config/process.php',
            "<?php\nreturn ['webman' => [], 'monitor' => ['enable' => false], 'audit_relay' => []];\n",
        );
        $masterPid = getmypid();
        self::assertIsInt($masterPid);
        file_put_contents($root . '/runtime/webman.pid', (string) $masterPid);
        $startFile = realpath($root . '/start.php');
        self::assertIsString($startFile);
        $runner = static function (array $command, ?string $cwd) use ($masterPid, $startFile, $root, $processes): array {
            if ($command === [PHP_BINARY, $root . '/bin/process-manifest.php']) {
                self::assertNull($cwd);
                return [
                    'exit_code' => 0,
                    'stdout' => (string) json_encode(['processes' => ProcessManifest::filterEnabledNames($processes)]),
                    'stderr' => '',
                ];
            }
            if ($command === ['ps', '-axo', 'pid=,ppid=']) {
                return ['exit_code' => 0, 'stdout' => '987001 ' . $masterPid . "\n" . '987002 ' . $masterPid . "\n", 'stderr' => ''];
            }
            if (($command[0] ?? null) === 'ps' && ($command[4] ?? null) === (string) $masterPid) {
                return ['exit_code' => 0, 'stdout' => 'WorkerMan: master process  start_file=' . $startFile . "\n", 'stderr' => ''];
            }
            if (($command[0] ?? null) === 'ps' && ($command[4] ?? null) === '987001') {
                return ['exit_code' => 0, 'stdout' => "WorkerMan: worker process  webman http://0.0.0.0:19123\n", 'stderr' => ''];
            }
            if (($command[0] ?? null) === 'ps' && ($command[4] ?? null) === '987002') {
                return ['exit_code' => 0, 'stdout' => "WorkerMan: worker process  audit_relay none\n", 'stderr' => ''];
            }

            return ['exit_code' => 127, 'stdout' => '', 'stderr' => 'unexpected command'];
        };
        $flagFile = $root . '/runtime/release/drain.json';

        $exitCode = (new ReleaseSequence($runner))->run([
            '--server-root=' . basename($root),
            '--base-url=http://127.0.0.1:19123',
            '--flag-file=' . $flagFile,
            '--lb-wait-seconds=0',
            '--dry-run',
        ]);

        self::assertSame(ReleaseSequence::EXIT_OK, $exitCode);
        self::assertFileDoesNotExist($flagFile);
        self::removeTree($root);
    }

    public function testReloadWaitsForAuditRelayBeforeRestoringReadiness(): void
    {
        $root = sys_get_temp_dir() . '/release_sequence_' . bin2hex(random_bytes(6));
        mkdir($root . '/config', 0700, true);
        mkdir($root . '/vendor', 0700, true);
        mkdir($root . '/bin', 0700, true);
        mkdir($root . '/runtime', 0700, true);
        file_put_contents($root . '/start.php', "<?php\n");
        file_put_contents($root . '/bin/process-manifest.php', "<?php\n");
        file_put_contents($root . '/vendor/autoload.php', "<?php\n");
        file_put_contents($root . '/config/server.php', "<?php\nreturn ['stop_timeout' => 30];\n");
        file_put_contents($root . '/config/process.php', <<<'PHP_FIXTURE'
<?php
return [
    'webman' => [],
    'audit_relay' => [],
];
PHP_FIXTURE);
        $masterPid = getmypid();
        self::assertIsInt($masterPid);
        file_put_contents($root . '/runtime/webman.pid', (string) $masterPid);
        $startFile = realpath($root . '/start.php');
        self::assertIsString($startFile);

        $socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
        self::assertIsResource($socket);
        $socketName = stream_socket_get_name($socket, false);
        fclose($socket);
        self::assertIsString($socketName);
        $port = (int) substr($socketName, (int) strrpos($socketName, ':') + 1);
        $probeScript = $root . '/probe.php';
        file_put_contents($probeScript, "<?php\nhttp_response_code(503);\n");
        $pipes = [];
        $server = proc_open(
            [PHP_BINARY, '-S', '127.0.0.1:' . $port, $probeScript],
            [
                0 => ['file', '/dev/null', 'r'],
                1 => ['file', '/dev/null', 'a'],
                2 => ['file', '/dev/null', 'a'],
            ],
            $pipes,
        );
        self::assertIsResource($server);

        $reloaded = false;
        $runner = static function (array $command, ?string $cwd) use ($masterPid, $startFile, $port, $root, &$reloaded): array {
            unset($cwd);
            if ($command === [PHP_BINARY, $root . '/bin/process-manifest.php']) {
                return ['exit_code' => 0, 'stdout' => '{"processes":["webman","audit_relay"]}', 'stderr' => ''];
            }
            if ($command === ['ps', '-axo', 'pid=,ppid=']) {
                $children = $reloaded
                    ? '987003 ' . $masterPid . "\n"
                    : '987001 ' . $masterPid . "\n" . '987002 ' . $masterPid . "\n";
                return ['exit_code' => 0, 'stdout' => $children, 'stderr' => ''];
            }
            if (($command[0] ?? null) === 'ps' && ($command[4] ?? null) === (string) $masterPid) {
                return ['exit_code' => 0, 'stdout' => 'WorkerMan: master process  start_file=' . $startFile . "\n", 'stderr' => ''];
            }
            if (($command[0] ?? null) === 'ps' && in_array($command[4] ?? null, ['987001', '987003'], true)) {
                return ['exit_code' => 0, 'stdout' => 'WorkerMan: worker process  webman http://0.0.0.0:' . $port . "\n", 'stderr' => ''];
            }
            if (($command[0] ?? null) === 'ps' && ($command[4] ?? null) === '987002') {
                return ['exit_code' => 0, 'stdout' => "WorkerMan: worker process  audit_relay none\n", 'stderr' => ''];
            }
            if (($command[2] ?? null) === 'reload') {
                $reloaded = true;
                return ['exit_code' => 0, 'stdout' => '', 'stderr' => ''];
            }

            return ['exit_code' => 127, 'stdout' => '', 'stderr' => 'unexpected command'];
        };
        $flagFile = $root . '/runtime/release/drain.json';

        try {
            $exitCode = (new ReleaseSequence($runner))->run([
                '--server-root=' . $root,
                '--base-url=http://127.0.0.1:' . $port,
                '--flag-file=' . $flagFile,
                '--lb-wait-seconds=0',
                '--ready-timeout-seconds=2',
                '--reload-timeout-seconds=1',
            ]);
            $drainRetained = is_file($flagFile);
        } finally {
            proc_terminate($server);
            proc_close($server);
            self::removeTree($root);
        }

        self::assertTrue($reloaded);
        self::assertSame(ReleaseSequence::EXIT_RELOAD_TIMEOUT, $exitCode);
        self::assertTrue($drainRetained);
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
