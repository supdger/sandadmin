<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Application\Error;

use PHPUnit\Framework\TestCase;
use Sandadmin\Application\Error\ErrorText;
use Sandadmin\Contract\Generated\ErrorCodeRegistry;

final class ErrorTextTest extends TestCase
{
    public function testGeneratedCodeCopyIsReadFromErrorDomain(): void
    {
        $text = new ErrorText(dirname(__DIR__, 4) . '/resource/translations');

        self::assertSame('请先登录', $text->text('error', ErrorCodeRegistry::messageKey(ErrorCodeRegistry::UNAUTHENTICATED)));
        self::assertSame('系统出了点问题，请稍后再试', $text->text('error', ErrorCodeRegistry::messageKey(ErrorCodeRegistry::INTERNAL_ERROR)));
    }

    public function testDetailCopyReplacesPlaceholders(): void
    {
        $text = new ErrorText(dirname(__DIR__, 4) . '/resource/translations');

        self::assertSame(
            '必须在 1 到 100 之间',
            $text->text('error_detail', 'integer_between', ['min' => '1', 'max' => '100']),
        );
    }

    public function testMissingKeyFallsBackToKeyInsteadOfCopyPasteText(): void
    {
        $text = new ErrorText(dirname(__DIR__, 4) . '/resource/translations');

        self::assertSame('missing_detail_key', $text->text('error_detail', 'missing_detail_key'));
    }

    public function testSharedReadersUseGeneratedZhCnPack(): void
    {
        self::assertSame('请先登录', ErrorText::forCode(ErrorCodeRegistry::UNAUTHENTICATED));
        self::assertSame('这个手机号已经有人用了', ErrorText::detail('phone_taken'));
    }
}
