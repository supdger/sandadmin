<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Module\Ai;

use PHPUnit\Framework\TestCase;
use Sandadmin\Module\Ai\AiBuiltinTools;

final class AiBuiltinToolsTest extends TestCase
{
    public function testEmptyToolInputEncodesPropertiesAsObject(): void
    {
        $encoded = json_encode(AiBuiltinTools::openAiTools(), JSON_THROW_ON_ERROR);

        self::assertStringContainsString('"properties":{}', $encoded);
        self::assertStringNotContainsString('"properties":[]', $encoded);
    }
}
