<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Module\Ai;

use PHPUnit\Framework\TestCase;
use Sandadmin\Module\Ai\AiSseParser;

final class AiSseParserTest extends TestCase
{
    public function testFragmentedMultilineFrames(): void
    {
        $parser = new AiSseParser();
        self::assertSame([], $parser->feed("event: delta\ndata: {\"a"));
        $events = $parser->feed("\":1}\ndata: second\n\n");
        self::assertCount(1, $events);
        self::assertSame('delta', $events[0]['event']);
        self::assertSame("{\"a\":1}\nsecond", $events[0]['data']);
    }

    public function testCrLfBoundarySplitAcrossReads(): void
    {
        $parser = new AiSseParser();
        self::assertSame([], $parser->feed("data: first\r"));
        $events = $parser->feed("\n\r\n");
        self::assertCount(1, $events);
        self::assertSame('first', $events[0]['data']);
    }

    public function testOversizeUnterminatedEventOverflows(): void
    {
        $parser = new AiSseParser();
        self::assertFalse($parser->isOverflowed());
        $parser->feed('data: ' . str_repeat('x', 262145));
        self::assertTrue($parser->isOverflowed());
        self::assertSame([], $parser->feed("more\n\n"));
    }
}
