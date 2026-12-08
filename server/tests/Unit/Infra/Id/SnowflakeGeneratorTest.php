<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Infra\Id;

use PHPUnit\Framework\TestCase;
use Sandadmin\Infra\Id\ClockBackwardsException;
use Sandadmin\Infra\Id\SnowflakeConfigException;
use Sandadmin\Infra\Id\SnowflakeGenerator;

/** 纯编码器：位布局、窗口边界、序列耗尽与回拨拒发；本类自身不等待。 */
final class SnowflakeGeneratorTest extends TestCase
{
    private const BASE = SnowflakeGenerator::EPOCH_MS + 1000;


    public function testLayoutPositiveRangeAndSequenceLimit(): void
    {
        foreach ([0, SnowflakeGenerator::NODE_MAX] as $node) {
            $generator = new SnowflakeGenerator($node);
            $id = $generator->tryIssue(SnowflakeGenerator::EPOCH_MS + 1);
            self::assertNotNull($id);
            self::assertGreaterThan(0, $id);
            self::assertSame($node, SnowflakeGenerator::decode($id)['node_id']);
        }
        $generator = new SnowflakeGenerator(0);
        $zeroCombination = $generator->tryIssue(SnowflakeGenerator::EPOCH_MS);
        self::assertSame(1, $zeroCombination, '毫秒 B、节点 0、序列 0 的全零组合必须跳过');
        $limit = new SnowflakeGenerator(1);
        self::assertNotNull($limit->tryIssue(SnowflakeGenerator::LIMIT_MS - 1));
    }

    public function testBitLayoutMatchesFields(): void
    {
        $generator = new SnowflakeGenerator(513);
        $id = $generator->tryIssue(self::BASE);
        self::assertNotNull($id);
        $decoded = SnowflakeGenerator::decode($id);
        self::assertSame(self::BASE, $decoded['ms']);
        self::assertSame(513, $decoded['node_id']);
        self::assertSame(0, $decoded['sequence']);
        self::assertGreaterThan(0, $id);
        self::assertLessThan(2 ** 63, $id);
    }

    public function testSequenceAdvancesOnlyWithinSameMillisecond(): void
    {
        $generator = new SnowflakeGenerator(1);
        $first = $generator->tryIssue(self::BASE);
        $second = $generator->tryIssue(self::BASE);
        $third = $generator->tryIssue(self::BASE + 1);
        self::assertSame(1, SnowflakeGenerator::decode((int) $second)['sequence']);
        self::assertSame(0, SnowflakeGenerator::decode((int) $third)['sequence']);
        self::assertNotSame($first, $second);
    }

    public function testSequenceExhaustionReturnsNull(): void
    {
        $generator = new SnowflakeGenerator(1);
        for ($sequence = 0; $sequence <= SnowflakeGenerator::SEQUENCE_MAX; $sequence++) {
            self::assertNotNull($generator->tryIssue(self::BASE));
        }
        self::assertNull($generator->tryIssue(self::BASE));
        self::assertNotNull($generator->tryIssue(self::BASE + 1));
    }

    public function testBackwardsNeverReissuesOldValue(): void
    {
        $generator = new SnowflakeGenerator(1);
        $generator->tryIssue(self::BASE + 10);
        $this->expectException(ClockBackwardsException::class);
        $generator->tryIssue(self::BASE + 9);
    }

    public function testBeforeEpochRejected(): void
    {
        $generator = new SnowflakeGenerator(1);
        $this->expectException(ClockBackwardsException::class);
        $generator->tryIssue(SnowflakeGenerator::EPOCH_MS - 1);
    }

    public function testEncodingLimitRejected(): void
    {
        $generator = new SnowflakeGenerator(1);
        $this->expectException(ClockBackwardsException::class);
        $generator->tryIssue(SnowflakeGenerator::LIMIT_MS);
    }

    public function testInvalidNodeRejected(): void
    {
        $this->expectException(SnowflakeConfigException::class);
        new SnowflakeGenerator(SnowflakeGenerator::NODE_MAX + 1);
    }
}
