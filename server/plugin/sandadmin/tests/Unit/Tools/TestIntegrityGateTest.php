<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Tools;

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 6) . '/tools/check-test-integrity.php';

/** 测试完整性门禁的正反例回归：只喂源码与计数表，不碰仓库真实文件。 */
final class TestIntegrityGateTest extends TestCase
{
    /** @return array<string,int> */
    private function scanCounts(string $code): array
    {
        return testIntegrityCounts(testIntegrityScanCode($code, 'server/plugin/sandadmin/tests/Integration/Example/ExampleTest.php'));
    }

    public function testMemoryDoubleInIntegrationTestIsBlocked(): void
    {
        $code = <<<'PHP'
            <?php
            final class FakeClient {}
            $one = new \Vendor\InMemoryStore();
            $two = StubRepository::class;
            PHP;
        $counts = $this->scanCounts($code);
        self::assertSame(1, $counts['server/plugin/sandadmin/tests/Integration/Example/ExampleTest.php|memory-double|FakeClient'] ?? 0);
        self::assertSame(1, $counts['server/plugin/sandadmin/tests/Integration/Example/ExampleTest.php|memory-double|InMemoryStore'] ?? 0);
        self::assertSame(1, $counts['server/plugin/sandadmin/tests/Integration/Example/ExampleTest.php|memory-double|StubRepository'] ?? 0);
    }

    public function testMemoryDoubleWordsInCommentsAndStringsAreAllowed(): void
    {
        $code = <<<'PHP'
            <?php
            // new FakeClient()
            $text = 'StubRepository::class';
            $note = "InMemoryStore";
            PHP;
        self::assertSame([], $this->scanCounts($code));
    }

    public function testIncompleteMarkerInIntegrationTestIsBlocked(): void
    {
        $code = <<<'PHP'
            <?php
            self::markTestIncomplete('还没写完');
            $this->markTestSkipped('环境不满足');
            PHP;
        $counts = $this->scanCounts($code);
        self::assertSame(1, $counts['server/plugin/sandadmin/tests/Integration/Example/ExampleTest.php|test-incomplete|markTestIncomplete'] ?? 0);
        self::assertSame(1, $counts['server/plugin/sandadmin/tests/Integration/Example/ExampleTest.php|test-skip|markTestSkipped'] ?? 0);
    }

    public function testPhpunitNativeDoubleCallIsBlocked(): void
    {
        $code = <<<'PHP'
            <?php
            $stub = $this->createStub(ExampleInterface::class);
            $configured = $this->createConfiguredStub(ExampleInterface::class, []);
            $mock = $this->createMock(ExampleClass::class);
            $partial = $this->createPartialMock(ExampleClass::class, ['method']);
            $builder = $this->getMockBuilder(ExampleClass::class);
            $static = self::createMock(ExampleClass::class);
            PHP;
        $counts = $this->scanCounts($code);
        $prefix = 'server/plugin/sandadmin/tests/Integration/Example/ExampleTest.php|phpunit-double|';
        self::assertSame(1, $counts[$prefix . 'createStub'] ?? 0);
        self::assertSame(1, $counts[$prefix . 'createConfiguredStub'] ?? 0);
        self::assertSame(2, $counts[$prefix . 'createMock'] ?? 0);
        self::assertSame(1, $counts[$prefix . 'createPartialMock'] ?? 0);
        self::assertSame(1, $counts[$prefix . 'getMockBuilder'] ?? 0);
    }

    public function testPhpunitNativeDoubleWordsInCommentsAndStringsAreAllowed(): void
    {
        $code = <<<'PHP'
            <?php
            // $this->createStub(ExampleInterface::class);
            $note = 'createMock(ExampleClass::class)';
            $text = "getMockBuilder";
            PHP;
        self::assertSame([], $this->scanCounts($code));
    }

    public function testArrayMergeResidentAllowlistFailsClosed(): void
    {
        $source = <<<'PHP'
            <?php
            final class ResidentStateRule
            {
                private const ALLOWLIST = array_merge(
                    ['Sandadmin\\Infra\\OneRuntime' => ['list' => '理由']],
                    ['Sandadmin\\Infra\\TwoRuntime' => ['cache' => '藏进去的豁免']],
                );
            }
            PHP;
        $this->expectException(\RuntimeException::class);
        testIntegrityParseResidentAllowlist($source);
    }

    public function testUnionResidentAllowlistFailsClosed(): void
    {
        $source = <<<'PHP'
            <?php
            final class ResidentStateRule
            {
                private const ALLOWLIST = ['Sandadmin\\Infra\\OneRuntime' => ['list' => '理由']]
                    + ['Sandadmin\\Infra\\TwoRuntime' => ['cache' => '藏进去的豁免']];
            }
            PHP;
        $this->expectException(\RuntimeException::class);
        testIntegrityParseResidentAllowlist($source);
    }

    public function testPushBaselineComparisonDetectsNewViolation(): void
    {
        $root = sys_get_temp_dir() . '/test-integrity-push-' . bin2hex(random_bytes(4));
        if (!mkdir($root . '/server/plugin/sandadmin/tests/Integration/Demo', 0777, true)) {
            self::fail('无法创建临时仓库目录');
        }
        try {
            $relative = 'server/plugin/sandadmin/tests/Integration/Demo/DemoTest.php';
            file_put_contents($root . '/' . $relative, "<?php\nfinal class DemoTest {}\n");
            $this->runGit($root, 'init -q');
            $this->runGit($root, 'add ' . escapeshellarg($relative));
            $this->runGit($root, '-c user.name=gate -c user.email=gate@example.test commit -q -m init');
            $before = trim($this->runGit($root, 'rev-parse HEAD'));

            // 模拟一次 push 的新提交：在集成测试里引入 PHPUnit 原生替身调用
            file_put_contents(
                $root . '/' . $relative,
                "<?php\nfinal class DemoTest {\n    public function make(): void {\n        \$x = \$this->createStub(\\stdClass::class);\n    }\n}\n",
            );
            $this->runGit($root, 'add ' . escapeshellarg($relative));
            $this->runGit($root, '-c user.name=gate -c user.email=gate@example.test commit -q -m add-double');
            $after = trim($this->runGit($root, 'rev-parse HEAD'));

            $growth = testIntegrityGrowth(
                testIntegrityScanRef($root, $after),
                testIntegrityScanRef($root, $before),
            );
            self::assertCount(1, $growth);
            self::assertSame($relative . '|phpunit-double|createStub', $growth[0]['key']);
            self::assertSame(0, $growth[0]['base']);
            self::assertSame(1, $growth[0]['current']);
        } finally {
            exec('rm -rf ' . escapeshellarg($root));
        }
    }

    public function testUnregisteredViolationFailsBaselineCoverage(): void
    {
        $counts = ['server/plugin/sandadmin/tests/Integration/Example/ExampleTest.php|memory-double|FakeClient' => 1];
        $missing = testIntegrityUnregistered($counts, []);
        self::assertCount(1, $missing);
        self::assertSame(1, $missing[0]['current']);
        self::assertSame(0, $missing[0]['baseline']);
    }

    public function testRegisteredBaselineEntryIsAllowed(): void
    {
        $key = 'server/plugin/sandadmin/tests/Integration/Example/ExampleTest.php|memory-double|FakeClient';
        $counts = [$key => 1];
        $baseline = testIntegrityParseBaseline($key . "|1 # 历史存量\n", 'fixture');
        self::assertSame([], testIntegrityUnregistered($counts, $baseline));
    }

    public function testResidentAllowlistAdditionIsBlocked(): void
    {
        $base = $this->residentFixture(['Sandadmin\\Infra\\OneRuntime' => ['list']]);
        $current = $this->residentFixture([
            'Sandadmin\\Infra\\OneRuntime' => ['list'],
            'Sandadmin\\Infra\\TwoRuntime' => ['cache'],
        ]);
        $growth = testIntegrityGrowth(
            testIntegrityListCounts(testIntegrityParseResidentAllowlist($current)),
            testIntegrityListCounts(testIntegrityParseResidentAllowlist($base)),
        );
        self::assertCount(1, $growth);
        self::assertSame('Sandadmin\\Infra\\TwoRuntime::$cache', $growth[0]['key']);
    }

    public function testOneLineResidentAllowlistEntryIsParsed(): void
    {
        $source = "<?php\nfinal class ResidentStateRule {\n    private const ALLOWLIST = [\n        'Sandadmin\\\\Infra\\\\OneRuntime' => ['list' => '理由'],\n    ];\n}\n";
        self::assertSame(
            ['Sandadmin\\Infra\\OneRuntime::$list'],
            testIntegrityParseResidentAllowlist($source),
        );
    }

    public function testCompactResidentAllowlistWithoutTrailingCommaIsParsed(): void
    {
        $source = <<<'PHP'
            <?php
            final class ResidentStateRule
            {
                private const ALLOWLIST = ['Sandadmin\\Infra\\OneRuntime' => ['list' => '理由']];
            }
            PHP;
        self::assertSame(
            ['Sandadmin\\Infra\\OneRuntime::$list'],
            testIntegrityParseResidentAllowlist($source),
        );
    }

    public function testDoubleQuotedLongArrayResidentAllowlistIsParsed(): void
    {
        $source = <<<'PHP'
            <?php
            final class ResidentStateRule
            {
                private const ALLOWLIST = array("Sandadmin\\Infra\\OneRuntime" => array("list" => "理由"));
            }
            PHP;
        self::assertSame(
            ['Sandadmin\\Infra\\OneRuntime::$list'],
            testIntegrityParseResidentAllowlist($source),
        );
    }

    public function testUnicodeEscapedBackslashInResidentAllowlistIsDecoded(): void
    {
        $source = <<<'PHP'
            <?php
            final class ResidentStateRule
            {
                private const ALLOWLIST = ["Sandadmin\u{5c}Infra\u{5c}OneRuntime" => ['list' => '理由']];
            }
            PHP;
        self::assertSame(
            ['Sandadmin\\Infra\\OneRuntime::$list'],
            testIntegrityParseResidentAllowlist($source),
        );
    }

    public function testConcatenatedResidentAllowlistKeyFailsClosed(): void
    {
        $source = <<<'PHP'
            <?php
            final class ResidentStateRule
            {
                private const ALLOWLIST = ['Sandadmin\\Infra\\' . 'OneRuntime' => ['list' => '理由']];
            }
            PHP;
        $this->expectException(\RuntimeException::class);
        testIntegrityParseResidentAllowlist($source);
    }

    public function testTypephpAllowAdditionIsBlocked(): void
    {
        $base = "server/plugin/sandadmin/src/One.php:8 # 到期 2027-01-01\n";
        $current = $base . "server/plugin/sandadmin/src/Two.php:* # 新增豁免\n";
        $growth = testIntegrityGrowth(testIntegrityParseTypephpAllow($current), testIntegrityParseTypephpAllow($base));
        self::assertCount(1, $growth);
        self::assertSame('server/plugin/sandadmin/src/Two.php:*', $growth[0]['key']);
    }

    public function testResidentAllowlistRemovalPasses(): void
    {
        $base = $this->residentFixture([
            'Sandadmin\\Infra\\OneRuntime' => ['list'],
            'Sandadmin\\Infra\\TwoRuntime' => ['cache'],
        ]);
        $current = $this->residentFixture(['Sandadmin\\Infra\\OneRuntime' => ['list']]);
        self::assertSame([], testIntegrityGrowth(
            testIntegrityListCounts(testIntegrityParseResidentAllowlist($current)),
            testIntegrityListCounts(testIntegrityParseResidentAllowlist($base)),
        ));
    }

    public function testBaselineReductionPasses(): void
    {
        $key = 'server/plugin/sandadmin/tests/Integration/Example/ExampleTest.php|test-skip|markTestSkipped';
        $base = testIntegrityParseBaseline($key . "|2 # 历史存量\n", 'base');
        $current = testIntegrityParseBaseline($key . "|1 # 历史存量\n", 'current');
        self::assertSame([], testIntegrityGrowth($current, $base));
    }

    public function testRemovingOldExemptionEntriesPasses(): void
    {
        $base = "server/plugin/sandadmin/src/One.php:8 # 到期 2027-01-01\nserver/plugin/sandadmin/src/Two.php:* # 到期 2027-01-01\n";
        $current = "server/plugin/sandadmin/src/One.php:8 # 到期 2027-01-01\n";
        self::assertSame([], testIntegrityGrowth(testIntegrityParseTypephpAllow($current), testIntegrityParseTypephpAllow($base)));
    }

    public function testDecoyClassBeforeRealRuleYieldsRealEntries(): void
    {
        $source = <<<'PHP'
            <?php
            class DecoyRule
            {
                private const ALLOWLIST = ['Safe\One' => ['safe' => 'dummy']];
            }
            final class ResidentStateRule
            {
                private const ALLOWLIST = ['Evil\Runtime' => ['cache' => 'hidden']];
            }
            PHP;
        self::assertSame(
            ['Evil\\Runtime::$cache'],
            testIntegrityParseResidentAllowlist($source),
        );
    }

    public function testDecoyClassWithArrayMergeRealRuleFailsClosed(): void
    {
        $source = <<<'PHP'
            <?php
            class DecoyRule
            {
                private const ALLOWLIST = ['Safe\One' => ['safe' => 'dummy']];
            }
            final class ResidentStateRule
            {
                private const ALLOWLIST = array_merge(
                    ['Sandadmin\Infra\OneRuntime' => ['list' => '理由']],
                    ['Sandadmin\Infra\TwoRuntime' => ['cache' => '藏进去的豁免']],
                );
            }
            PHP;
        $this->expectException(\RuntimeException::class);
        testIntegrityParseResidentAllowlist($source);
    }

    public function testDecoyClassWithUnionRealRuleFailsClosed(): void
    {
        $source = <<<'PHP'
            <?php
            class DecoyRule
            {
                private const ALLOWLIST = ['Safe\One' => ['safe' => 'dummy']];
            }
            final class ResidentStateRule
            {
                private const ALLOWLIST = ['Sandadmin\Infra\OneRuntime' => ['list' => '理由']]
                    + ['Sandadmin\Infra\TwoRuntime' => ['cache' => '藏进去的豁免']];
            }
            PHP;
        $this->expectException(\RuntimeException::class);
        testIntegrityParseResidentAllowlist($source);
    }

    public function testMissingResidentStateRuleClassFailsClosed(): void
    {
        $source = <<<'PHP'
            <?php
            private const ALLOWLIST = ['Sandadmin\Infra\OneRuntime' => ['list' => '理由']];
            PHP;
        $this->expectException(\RuntimeException::class);
        testIntegrityParseResidentAllowlist($source);
    }

    public function testAllowlistOnlyInDecoyClassFailsClosed(): void
    {
        $source = <<<'PHP'
            <?php
            class DecoyRule
            {
                private const ALLOWLIST = ['Safe\One' => ['safe' => 'dummy']];
            }
            PHP;
        $this->expectException(\RuntimeException::class);
        testIntegrityParseResidentAllowlist($source);
    }

    public function testMultipleResidentStateRuleDeclarationsFailClosed(): void
    {
        $source = <<<'PHP'
            <?php
            class ResidentStateRule
            {
                private const ALLOWLIST = ['Safe\One' => ['safe' => 'dummy']];
            }
            final class ResidentStateRule
            {
                private const ALLOWLIST = ['Evil\Runtime' => ['cache' => 'hidden']];
            }
            PHP;
        $this->expectException(\RuntimeException::class);
        testIntegrityParseResidentAllowlist($source);
    }

    public function testMultipleAllowlistCandidatesInRealRuleFailClosed(): void
    {
        $source = <<<'PHP'
            <?php
            final class ResidentStateRule
            {
                private const ALLOWLIST = ['Safe\One' => ['safe' => 'dummy']];
                private const ALLOWLIST = ['Evil\Runtime' => ['cache' => 'hidden']];
            }
            PHP;
        $this->expectException(\RuntimeException::class);
        testIntegrityParseResidentAllowlist($source);
    }

    public function testMethodBodyAllowlistTextIsNotExtractedAsConstant(): void
    {
        $source = <<<'PHP'
            <?php
            final class ResidentStateRule
            {
                private const ALLOWLIST = ['Sandadmin\Infra\OneRuntime' => ['list' => '理由']];

                public function processNode(): void
                {
                    $copy = self::ALLOWLIST;
                    $ALLOWLIST = 'shadow';
                }
            }
            PHP;
        self::assertSame(
            ['Sandadmin\\Infra\\OneRuntime::$list'],
            testIntegrityParseResidentAllowlist($source),
        );
    }

    private function runGit(string $root, string $arguments): string
    {
        exec('git -C ' . escapeshellarg($root) . ' ' . $arguments . ' 2>&1', $lines, $status);
        if ($status !== 0) {
            self::fail('git 执行失败：' . $arguments . '：' . implode("\n", $lines));
        }
        return implode("\n", $lines);
    }

    /** @param array<string,list<string>> $allow */
    private function residentFixture(array $allow): string
    {
        $body = '';
        foreach ($allow as $class => $properties) {
            $body .= "        '{$class}' => [\n";
            foreach ($properties as $property) {
                $body .= "            '{$property}' => '理由',\n";
            }
            $body .= "        ],\n";
        }
        return "<?php\nfinal class ResidentStateRule {\n    private const ALLOWLIST = [\n" . $body . "    ];\n}\n";
    }
}
