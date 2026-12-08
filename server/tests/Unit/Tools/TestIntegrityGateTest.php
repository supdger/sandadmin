<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Tools;

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 4) . '/tools/check-test-integrity.php';

/** 测试完整性门禁的正反例回归：只喂源码与计数表，不碰仓库真实文件。 */
final class TestIntegrityGateTest extends TestCase
{
    /** @return array<string,int> */
    private function scanCounts(string $code): array
    {
        return testIntegrityCounts(testIntegrityScanCode($code, 'server/tests/Integration/Example/ExampleTest.php'));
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
        self::assertSame(1, $counts['server/tests/Integration/Example/ExampleTest.php|memory-double|FakeClient'] ?? 0);
        self::assertSame(1, $counts['server/tests/Integration/Example/ExampleTest.php|memory-double|InMemoryStore'] ?? 0);
        self::assertSame(1, $counts['server/tests/Integration/Example/ExampleTest.php|memory-double|StubRepository'] ?? 0);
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
        self::assertSame(1, $counts['server/tests/Integration/Example/ExampleTest.php|test-incomplete|markTestIncomplete'] ?? 0);
        self::assertSame(1, $counts['server/tests/Integration/Example/ExampleTest.php|test-skip|markTestSkipped'] ?? 0);
    }

    public function testUnregisteredViolationFailsBaselineCoverage(): void
    {
        $counts = ['server/tests/Integration/Example/ExampleTest.php|memory-double|FakeClient' => 1];
        $missing = testIntegrityUnregistered($counts, []);
        self::assertCount(1, $missing);
        self::assertSame(1, $missing[0]['current']);
        self::assertSame(0, $missing[0]['baseline']);
    }

    public function testRegisteredBaselineEntryIsAllowed(): void
    {
        $key = 'server/tests/Integration/Example/ExampleTest.php|memory-double|FakeClient';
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
        $source = "<?php\nprivate const ALLOWLIST = [\n    'Sandadmin\\\\Infra\\\\OneRuntime' => ['list' => '理由'],\n];\n";
        self::assertSame(
            ['Sandadmin\\Infra\\OneRuntime::$list'],
            testIntegrityParseResidentAllowlist($source),
        );
    }

    public function testCompactResidentAllowlistWithoutTrailingCommaIsParsed(): void
    {
        $source = <<<'PHP'
            <?php
            private const ALLOWLIST = ['Sandadmin\\Infra\\OneRuntime' => ['list' => '理由']];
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
            private const ALLOWLIST = array("Sandadmin\\Infra\\OneRuntime" => array("list" => "理由"));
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
            private const ALLOWLIST = ["Sandadmin\u{5c}Infra\u{5c}OneRuntime" => ['list' => '理由']];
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
            private const ALLOWLIST = ['Sandadmin\\Infra\\' . 'OneRuntime' => ['list' => '理由']];
            PHP;
        $this->expectException(\RuntimeException::class);
        testIntegrityParseResidentAllowlist($source);
    }

    public function testTypephpAllowAdditionIsBlocked(): void
    {
        $base = "server/src/One.php:8 # 到期 2027-01-01\n";
        $current = $base . "server/src/Two.php:* # 新增豁免\n";
        $growth = testIntegrityGrowth(testIntegrityParseTypephpAllow($current), testIntegrityParseTypephpAllow($base));
        self::assertCount(1, $growth);
        self::assertSame('server/src/Two.php:*', $growth[0]['key']);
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
        $key = 'server/tests/Integration/Example/ExampleTest.php|test-skip|markTestSkipped';
        $base = testIntegrityParseBaseline($key . "|2 # 历史存量\n", 'base');
        $current = testIntegrityParseBaseline($key . "|1 # 历史存量\n", 'current');
        self::assertSame([], testIntegrityGrowth($current, $base));
    }

    public function testRemovingOldExemptionEntriesPasses(): void
    {
        $base = "server/src/One.php:8 # 到期 2027-01-01\nserver/src/Two.php:* # 到期 2027-01-01\n";
        $current = "server/src/One.php:8 # 到期 2027-01-01\n";
        self::assertSame([], testIntegrityGrowth(testIntegrityParseTypephpAllow($current), testIntegrityParseTypephpAllow($base)));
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
        return "<?php\nprivate const ALLOWLIST = [\n" . $body . "    ];\n";
    }
}
