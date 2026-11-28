<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Support;

/**
 * 可读但中途失败的测试流：第一次读给真实字节，其后读取返回 false。
 * 用于证明流式写入在临时文件已创建、已写入部分内容之后失败时，
 * 临时文件仍被回收——fread 返回 false 是真实存在的中途失败形态
 * （网络/进程流断开、底层读错误），已关闭流则在前置检查即被拒，覆盖不到。
 */
final class FailMidwayStream
{
    public const SCHEME = 'sandtest-fail';

    /** @var resource|null stream wrapper 协议要求的上下文属性 */
    public $context;

    private int $reads = 0;

    public static function register(): void
    {
        if (!in_array(self::SCHEME, stream_get_wrappers(), true)) {
            stream_wrapper_register(self::SCHEME, self::class);
        }
    }

    /** @param string|null $openedPath stream wrapper 协议要求的出参 */
    public function stream_open(string $path, string $mode, int $options, mixed &$openedPath): bool
    {
        return true;
    }

    /** @return string|false 首读给数据，其后 false 模拟中途读失败 */
    public function stream_read(int $count): string|false
    {
        $this->reads++;
        if ($this->reads === 1) {
            return str_repeat('x', min($count, 256));
        }

        return false;
    }

    public function stream_eof(): bool
    {
        return false;
    }

    public function stream_close(): void
    {
    }
}
