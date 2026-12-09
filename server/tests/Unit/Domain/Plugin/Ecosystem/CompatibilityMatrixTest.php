<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Domain\Plugin\Ecosystem;

use PHPUnit\Framework\TestCase;
use Sandadmin\Domain\Plugin\Ecosystem\CompatibilityMatrix;

final class CompatibilityMatrixTest extends TestCase
{
    public function testDistributionPhpVersionSuffixNormalized(): void
    {
        $matrix = new CompatibilityMatrix('1.0.0', '8.4.2-1+0~debian', [], 'pgsql');

        self::assertSame('8.4.2', $matrix->phpVersion);
    }

    public function testMalformedPhpVersionRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new CompatibilityMatrix('1.0.0', '8.4', [], 'pgsql');
    }
}
