<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Infra\Http;

use PHPUnit\Framework\TestCase;
use Sandadmin\Infra\Http\TlsVerificationScanner;
use Sandadmin\Tests\Support\FileKit;

/** R61 TLS 禁用写法扫描：三种危险写法命中，安全写法与注释不误伤。 */
final class TlsVerificationScannerTest extends TestCase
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

    public function testDetectsGuzzleVerifyFalse(): void
    {
        $hits = TlsVerificationScanner::scanCode('<?php $options = ["verify" => false];');

        self::assertCount(1, $hits);
        self::assertSame('verify 关闭证书校验', $hits[0]['rule']);
        self::assertSame(1, $hits[0]['line']);
    }

    public function testDetectsAssignedVerifyFalse(): void
    {
        $hits = TlsVerificationScanner::scanCode('<?php $options["verify"] = false;');

        self::assertCount(1, $hits);
        self::assertSame('verify 关闭证书校验', $hits[0]['rule']);
    }

    public function testDetectsCurlPeerAndHostZero(): void
    {
        $hits = TlsVerificationScanner::scanCode('<?php curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, 0);' . "\n"
            . 'curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 0);');

        self::assertCount(2, $hits);
        self::assertSame('VERIFYPEER 关闭证书链校验', $hits[0]['rule']);
        self::assertSame('VERIFYHOST 未强制主机名校验', $hits[1]['rule']);
        self::assertSame(2, $hits[1]['line']);
    }

    public function testDetectsArrayOptionsAndFullyQualifiedConstants(): void
    {
        $hits = TlsVerificationScanner::scanCode('<?php $options = [\CURLOPT_SSL_VERIFYPEER => false, \CURLOPT_SSL_VERIFYHOST => 1];');

        self::assertCount(2, $hits);
    }

    public function testSafeTlsSettingsDoNotHit(): void
    {
        $hits = TlsVerificationScanner::scanCode('<?php $options = ["verify" => true, CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2];');

        self::assertSame([], $hits);
    }

    public function testCommentsAndProseDoNotHit(): void
    {
        $hits = TlsVerificationScanner::scanCode('<?php // verify => false 只是注释' . "\n"
            . '/** CURLOPT_SSL_VERIFYPEER, 0 也只是文档注释 */' . "\n"
            . '$text = "VERIFYHOST=0 的说明字符串";');

        self::assertSame([], $hits);
    }

    public function testScanCollectsPhpFilesAndRelativePath(): void
    {
        $root = $this->scratch();
        mkdir($root . '/src/Infra', 0777, true);
        file_put_contents($root . '/src/Infra/Bad.php', '<?php $options = ["verify" => false];');
        file_put_contents($root . '/src/Infra/notes.txt', 'verify=false');

        $report = TlsVerificationScanner::scan($root);

        self::assertSame(1, $report['files']);
        self::assertCount(1, $report['findings']);
        self::assertSame('src/Infra/Bad.php', $report['findings'][0]['file']);
    }

    public function testCurrentSourceTreeHasNoTlsVerificationBypass(): void
    {
        $report = TlsVerificationScanner::scan(dirname(__DIR__, 4));

        self::assertGreaterThan(0, $report['files']);
        self::assertSame([], $report['findings']);
    }

    private function scratch(): string
    {
        $root = FileKit::scratchRoot();
        $this->roots[] = $root;

        return $root;
    }
}
