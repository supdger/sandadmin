<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\App;

use app\bootstrap\RuntimeConfigGuard;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Sandadmin\Tests\Support\FileKit;

/** R61 生产启动自检：源码含关闭 TLS 校验写法时 fail-closed。 */
final class RuntimeConfigGuardTest extends TestCase
{
    /** @var list<string> */
    private array $roots = [];

    protected function tearDown(): void
    {
        foreach ($this->roots as $root) {
            FileKit::removeTree($root);
        }
        $this->roots = [];
    }

    public function testProductionRejectsTlsVerificationBypass(): void
    {
        $root = $this->tree('<?php $options = ["verify" => false];');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('出网 TLS 校验自检失败');
        RuntimeConfigGuard::assertOutboundTls('production', $root);
    }

    public function testProductionRejectsMissingSourceTree(): void
    {
        $root = FileKit::scratchRoot();
        $this->roots[] = $root;
        mkdir($root, 0777, true);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('未找到可扫描');
        RuntimeConfigGuard::assertOutboundTls('production', $root);
    }

    public function testProductionAcceptsForcedTlsVerification(): void
    {
        $root = $this->tree('<?php $options = [CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2];');

        RuntimeConfigGuard::assertOutboundTls('production', $root);
        $this->addToAssertionCount(1);
    }


    public function testProductionRejectsOutboundProxy(): void
    {
        $root = $this->tree('<?php $options = ["verify" => true];');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('不支持代理');
        RuntimeConfigGuard::assertOutboundTls('production', $root, ['proxy' => 'http://proxy.example:8080']);
    }

    public function testProductionRejectsEmptyPortWhitelist(): void
    {
        $root = $this->tree('<?php $options = ["verify" => true];');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('allowed_ports');
        RuntimeConfigGuard::assertOutboundTls('production', $root, ['allowed_ports' => []]);
    }

    public function testProductionRejectsReversedPortRange(): void
    {
        $root = $this->tree('<?php $options = ["verify" => true];');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('范围非法');
        RuntimeConfigGuard::assertOutboundTls('production', $root, ['allowed_ports' => ['9000-8000']]);
    }

    public function testProductionRejectsOutOfBoundsPort(): void
    {
        $root = $this->tree('<?php $options = ["verify" => true];');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('范围非法');
        RuntimeConfigGuard::assertOutboundTls('production', $root, ['allowed_ports' => [65536]]);
    }

    public function testScannerIoFailureIsNormalizedForStartupHalt(): void
    {
        $root = $this->tree('<?php $options = ["verify" => true];');
        chmod($root . '/src', 0000);

        try {
            RuntimeConfigGuard::assertOutboundTls('production', $root);
            self::fail('不可读源码目录必须按启动配置失败处理');
        } catch (InvalidArgumentException $error) {
            self::assertStringContainsString('出网 TLS 校验自检失败', $error->getMessage());
        } finally {
            chmod($root . '/src', 0700);
        }
    }

    public function testStartHaltsMasterOnScannerIoFailure(): void
    {
        $root = $this->tree('<?php $options = ["verify" => true];');
        chmod($root . '/src', 0000);
        $previousEnv = getenv('APP_ENV');
        putenv('APP_ENV=production');
        $halted = false;

        try {
            try {
                RuntimeConfigGuard::start(
                    new \stdClass(),
                    [],
                    null,
                    $root,
                    static function (object $worker) use (&$halted): void {
                        $halted = true;
                    },
                );
                self::fail('启动期 I/O 失败必须拒绝启动');
            } catch (InvalidArgumentException $error) {
                self::assertStringContainsString('出网 TLS 校验自检失败', $error->getMessage());
            }
        } finally {
            chmod($root . '/src', 0700);
            if ($previousEnv === false) {
                putenv('APP_ENV');
            } else {
                putenv('APP_ENV=' . $previousEnv);
            }
        }
        self::assertTrue($halted);
    }

    public function testDevelopmentDoesNotScanAtStartup(): void
    {
        $root = $this->tree('<?php $options = ["verify" => false];');

        RuntimeConfigGuard::assertOutboundTls('development', $root);
        $this->addToAssertionCount(1);
    }

    private function tree(string $code): string
    {
        $root = FileKit::scratchRoot();
        $this->roots[] = $root;
        mkdir($root . '/src', 0777, true);
        file_put_contents($root . '/src/Probe.php', $code);

        return $root;
    }
}
