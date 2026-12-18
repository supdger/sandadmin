<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Infra\File;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Sandadmin\Infra\File\CsvCellCodec;

final class CsvCellCodecTest extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function formulaPrefixCases(): array
    {
        return [
            '等号' => ['=1+1', '"\'=1+1"'],
            '加号' => ['+1+1', '"\'+1+1"'],
            '减号' => ['-2-1', '"\'-2-1"'],
            'at 符号' => ['@sum(1)', '"\'@sum(1)"'],
            '全角等号' => ['＝1+1', '"\'＝1+1"'],
            '全角加号' => ['＋1+1', '"\'＋1+1"'],
            '全角减号' => ['－2-1', '"\'－2-1"'],
            '全角 at 符号' => ['＠sum(1)', '"\'＠sum(1)"'],
            'Unicode 减号' => ['−2-1', '"\'−2-1"'],
            '空白后等号' => ["  \t\r\n=HYPERLINK('x')", "\"'  \t\r\n=HYPERLINK('x')\""],
            '控制字符后加号' => ["\x00\x1F+cmd", '"\'' . "\x00\x1F+cmd" . '"'],
            '不换行空格后等号' => ["\u{00A0}=1+1", '"\' =1+1"'],
            '零宽空格后等号' => ["\u{200B}=1+1", '"\'​=1+1"'],
            '非法 UTF-8 前缀' => ["\xFF=1+1", '"\'' . "\xFF=1+1" . '"'],
        ];
    }

    #[DataProvider('formulaPrefixCases')]
    public function testFormulaPrefixesGetTextMarker(string $input, string $expected): void
    {
        self::assertSame($expected, CsvCellCodec::encode($input));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function plainCases(): array
    {
        return [
            '空串' => ['', '""'],
            '普通中文' => ['张三', '"张三"'],
            '开头字母' => ['abc=1+1', '"abc=1+1"'],
            '已是文本标记' => ["'=1+1", '"\'=1+1"'],
            '只有空白' => [" \t\r\n", "\" \t\r\n\""],
        ];
    }

    #[DataProvider('plainCases')]
    public function testPlainTextKeepsOriginalShape(string $input, string $expected): void
    {
        self::assertSame($expected, CsvCellCodec::encode($input));
    }

    public function testCsvEscapingKeepsCommaNewlineAndQuotes(): void
    {
        self::assertSame('"a,""b' . "\n" . 'c"', CsvCellCodec::encode('a,"b' . "\n" . 'c'));
    }

    public function testUserServiceUsesSharedCodec(): void
    {
        $source = file_get_contents(dirname(__DIR__, 4) . '/src/Module/Org/UserService.php');
        self::assertIsString($source);
        self::assertStringContainsString('CsvCellCodec::encode(', $source);
        self::assertStringNotContainsString('private function csvCell(', $source);
    }
}
