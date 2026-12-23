<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Infra\Log;

use PHPUnit\Framework\TestCase;
use Sandadmin\Infra\Log\LogRetentionException;
use Sandadmin\Infra\Log\LogRetentionPolicy;
use Sandadmin\Infra\Log\SizeRotatingFileHandler;

/** 日志留存策略：通道分类、下限校验与文件清理目标解析。 */
final class LogRetentionPolicyTest extends TestCase
{
    /** @return array<string, mixed> */
    private function channel(string $kind, int $days, string $file = '/tmp/x.log'): array
    {
        return [
            'retention' => ['kind' => $kind, 'days' => $days],
            'handlers' => [
                ['class' => 'Monolog\\Handler\\RotatingFileHandler', 'constructor' => [$file, 7]],
            ],
        ];
    }

    public function testBelowSecurityMinIsRejected(): void
    {
        // 183 天曾是旧下限：6 个自然月最长 184 天，183 天可能差一天不足 6 个月
        $policy = LogRetentionPolicy::fromArray(['security' => $this->channel('security', 183)]);
        try {
            $policy->assertValid();
            self::fail('低于下限应抛异常');
        } catch (LogRetentionException $error) {
            self::assertStringContainsString('security', $error->getMessage());
            self::assertStringContainsString('183', $error->getMessage());
            self::assertStringContainsString('184', $error->getMessage());
            self::assertStringContainsString('6 个自然月', $error->getMessage());
        }
    }

    public function testBelowGeneralMinIsRejected(): void
    {
        $policy = LogRetentionPolicy::fromArray(['default' => $this->channel('general', 29)]);
        $this->expectException(LogRetentionException::class);
        $policy->assertValid();
    }

    public function testMinBoundaryIsAccepted(): void
    {
        $policy = LogRetentionPolicy::fromArray([
            'security' => $this->channel('security', 184),
            'default' => $this->channel('general', 30),
        ]);
        $policy->assertValid();
        self::assertSame(184, $policy->resolveDays('security'));
        self::assertSame(30, $policy->resolveDays('default'));
    }

    public function testAboveMinIsAccepted(): void
    {
        $policy = LogRetentionPolicy::fromArray([
            'security' => $this->channel('security', 365),
            'default' => $this->channel('general', 90),
        ]);
        $policy->assertValid();
        self::assertSame(365, $policy->resolveDays('security'));
        self::assertSame(90, $policy->resolveDays('default'));
    }

    public function testMissingRetentionDefaultsToGeneral183(): void
    {
        $policy = LogRetentionPolicy::fromArray([
            'default' => ['handlers' => [['constructor' => ['/tmp/x.log', 7]]]],
        ]);
        $policy->assertValid();
        self::assertSame(183, $policy->resolveDays('default'));
    }

    public function testSecurityChannelMissingDaysDefaultsToMin(): void
    {
        $policy = LogRetentionPolicy::fromArray([
            'security' => [
                'retention' => ['kind' => 'security'],
                'handlers' => [['constructor' => ['/tmp/s.log', 7]]],
            ],
        ]);
        $policy->assertValid();
        self::assertSame(184, $policy->resolveDays('security'));
    }

    public function testSecurityMinCoversAnySixNaturalMonths(): void
    {
        // 折算依据：任意 6 个连续自然月的跨度都不超过下限天数，因此留存
        // MIN_SECURITY_DAYS 天必然覆盖「最近 6 个自然月」。逐月遍历含闰年区间验证。
        $cursor = new \DateTimeImmutable('2023-01-01');
        for ($i = 0; $i < 72; $i++) {
            $span = (int) $cursor->diff($cursor->modify('+6 months'))->format('%a');
            self::assertLessThanOrEqual(
                LogRetentionPolicy::MIN_SECURITY_DAYS,
                $span,
                $cursor->format('Y-m') . ' 起 6 个自然月跨度超下限',
            );
            $cursor = $cursor->modify('+1 month');
        }
    }

    public function testShippedConfigPassesAndHasBoundedRotation(): void
    {
        $logConfig = require dirname(__DIR__, 6) . '/config/log.php';
        self::assertIsArray($logConfig);
        $policy = LogRetentionPolicy::fromArray($logConfig);
        $policy->assertValid();
        foreach ($policy->listChannels() as $channel) {
            $days = $policy->resolveDays($channel['name']);
            $raw = $logConfig[$channel['name']] ?? null;
            self::assertIsArray($raw);
            $handlers = $raw['handlers'] ?? null;
            self::assertIsArray($handlers);
            foreach ($handlers as $handler) {
                self::assertIsArray($handler);
                self::assertSame(
                    SizeRotatingFileHandler::class,
                    $handler['class'] ?? null,
                );
                $constructor = $handler['constructor'] ?? null;
                self::assertIsArray($constructor);
                // 低输出时 maxFiles 仍约等于留存天数 + 1；高输出时同一数值兼任容量安全阀。
                self::assertSame(
                    $days + 1,
                    $constructor[1] ?? null,
                    $channel['name'] . ' 通道 maxFiles 应为天数 + 1',
                );
                self::assertSame(2 * 1024 * 1024, $constructor[3] ?? null);
            }
        }
    }

    public function testUnknownKindIsRejected(): void
    {
        $policy = LogRetentionPolicy::fromArray(['default' => $this->channel('audit', 365)]);
        $this->expectException(LogRetentionException::class);
        $policy->assertValid();
    }

    public function testResolveDaysRejectsUnknownChannel(): void
    {
        $policy = LogRetentionPolicy::fromArray(['default' => $this->channel('general', 60)]);
        $this->expectException(LogRetentionException::class);
        $policy->resolveDays('nope');
    }

    public function testListFileTargetsCollectsHandlerPaths(): void
    {
        $policy = LogRetentionPolicy::fromArray([
            'default' => $this->channel('general', 60, '/tmp/a.log'),
            'security' => [
                'retention' => ['kind' => 'security', 'days' => 200],
                'handlers' => [
                    ['constructor' => ['/tmp/b.log', 7]],
                    // 非文件型 handler（首位参数非字符串）不产出清理目标
                    ['constructor' => [['level' => 'info']]],
                ],
            ],
        ]);
        $targets = $policy->listFileTargets();
        self::assertCount(2, $targets);
        self::assertSame(
            ['channel' => 'default', 'days' => 60, 'path' => '/tmp/a.log'],
            $targets[0],
        );
        self::assertSame(
            ['channel' => 'security', 'days' => 200, 'path' => '/tmp/b.log'],
            $targets[1],
        );
    }
}
