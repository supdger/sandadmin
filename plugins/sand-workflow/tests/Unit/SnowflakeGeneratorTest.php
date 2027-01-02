<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace SandWorkflow\Tests\Unit;

use PHPUnit\Framework\TestCase;
use SandWorkflow\Exception\ValidationException;
use SandWorkflow\Infra\SnowflakeGenerator;

final class SnowflakeGeneratorTest extends TestCase
{
    public function testGeneratedIdsArePositiveAndUnique(): void
    {
        $generator = new SnowflakeGenerator(7);
        $ids = [];
        for ($index = 0; $index < 700; $index++) {
            $id = $generator->next();
            self::assertGreaterThan(0, $id);
            $ids[$id] = true;
        }

        self::assertCount(700, $ids);
    }

    public function testNodeNumberHasBounds(): void
    {
        $this->expectException(ValidationException::class);
        new SnowflakeGenerator(8192);
    }
}
