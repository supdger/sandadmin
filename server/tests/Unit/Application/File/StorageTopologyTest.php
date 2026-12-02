<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Application\File;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Sandadmin\Application\File\StorageTopology;
use stdClass;

/** C7 部署副本数严格解析与启动行为表。 */
final class StorageTopologyTest extends TestCase
{
    /** @return iterable<string, array{mixed, ?int}> */
    public static function acceptedValues(): iterable
    {
        yield '未声明' => [null, null];
        yield '整数 1' => [1, 1];
        yield '字符串 1' => ['1', 1];
        yield '整数 2' => [2, 2];
        yield '字符串 3' => ['3', 3];
        yield '多位数' => ['12', 12];
        yield '整数上限' => [PHP_INT_MAX, PHP_INT_MAX];
        yield '字符串整数上限' => [(string) PHP_INT_MAX, PHP_INT_MAX];
    }

    #[DataProvider('acceptedValues')]
    public function testParsesStrictPositiveInteger(mixed $value, ?int $expected): void
    {
        $topology = StorageTopology::parse($value);
        self::assertSame($expected, $topology->instances);
        self::assertSame($expected !== null, $topology->isDeclared());
    }

    /** @return iterable<string, array{mixed}> */
    public static function rejectedValues(): iterable
    {
        yield '空串' => [''];
        yield '空白' => [' '];
        yield '前导空白' => [' 1'];
        yield '尾随换行' => ["1\n"];
        yield '整数 0' => [0];
        yield '字符串 0' => ['0'];
        yield '整数负数' => [-1];
        yield '字符串负数' => ['-1'];
        yield '正号' => ['+1'];
        yield '前导零' => ['01'];
        yield '浮点 1.0' => [1.0];
        yield '字符串小数' => ['1.0'];
        yield '科学计数' => ['1e2'];
        yield '十六进制' => ['0x1'];
        yield '非数字' => ['abc'];
        yield '数字后缀' => ['1abc'];
        yield '布尔真' => [true];
        yield '布尔假' => [false];
        yield '字面 true' => ['true'];
        yield '字面 null' => ['null'];
        yield '数组' => [[1]];
        yield '对象' => [new stdClass()];
        yield '溢出' => ['9223372036854775808'];
        yield '远超溢出' => ['99999999999999999999999'];
    }

    #[DataProvider('rejectedValues')]
    public function testRejectsInvalidValueWithoutEchoingIt(mixed $value): void
    {
        try {
            StorageTopology::parse($value);
            self::fail('非法副本数未被拒绝');
        } catch (InvalidArgumentException $error) {
            self::assertStringContainsString(StorageTopology::ENV_KEY, $error->getMessage());
            self::assertStringContainsString(StorageTopology::CONFIG_KEY, $error->getMessage());
            if (is_string($value) && !in_array(trim($value), ['', '0', '1'], true)) {
                self::assertStringNotContainsString(trim($value), $error->getMessage());
            }
        }
    }

    /** @return iterable<string, array{mixed, bool, string}> */
    public static function behaviorTable(): iterable
    {
        foreach (['生产' => true, '非生产' => false] as $label => $isProduction) {
            yield "{$label}-未声明" => [null, $isProduction, $isProduction ? 'warn' : 'pass'];
            yield "{$label}-整数 1" => [1, $isProduction, 'pass'];
            yield "{$label}-字符串 1" => ['1', $isProduction, 'pass'];
            yield "{$label}-整数 2" => [2, $isProduction, $isProduction ? 'reject' : 'warn'];
            yield "{$label}-字符串 3" => ['3', $isProduction, $isProduction ? 'reject' : 'warn'];
        }
    }

    #[DataProvider('behaviorTable')]
    public function testFollowsBehaviorTable(mixed $value, bool $isProduction, string $expected): void
    {
        $topology = StorageTopology::parse($value);
        if ($expected === 'reject') {
            try {
                $topology->checkStartup($isProduction);
                self::fail('生产多副本未拒启');
            } catch (RuntimeException $error) {
                self::assertStringContainsString(StorageTopology::ENV_KEY, $error->getMessage());
                self::assertStringContainsString('本地盘', $error->getMessage());
            }

            return;
        }
        $warning = $topology->checkStartup($isProduction);
        if ($expected === 'pass') {
            self::assertNull($warning);

            return;
        }
        self::assertIsString($warning);
        self::assertStringContainsString(StorageTopology::ENV_KEY, $warning);
    }
}
