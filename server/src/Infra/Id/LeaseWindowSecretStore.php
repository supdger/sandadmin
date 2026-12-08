<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Id;

/**
 * 发号许可敏感材料的进程内保管处。值只以 WeakMap 挂在许可持有的 opaque key 上，
 * 不作为对象属性出现在 var_dump/print_r/var_export 展开里；许可释放后随 GC 消失。
 */
final class LeaseWindowSecretStore
{
    /** @var \WeakMap<\Closure, array{token:string,sessionId:string,target:IdNodeTarget}>|null */
    private static ?\WeakMap $values = null;

    public static function put(\Closure $key, string $token, string $sessionId, IdNodeTarget $target): void
    {
        self::values()[$key] = ['token' => $token, 'sessionId' => $sessionId, 'target' => $target];
    }

    public static function token(\Closure $key): string
    {
        return self::value($key)['token'];
    }

    public static function sessionId(\Closure $key): string
    {
        return self::value($key)['sessionId'];
    }

    public static function target(\Closure $key): IdNodeTarget
    {
        return self::value($key)['target'];
    }

    /** @return array{token:string,sessionId:string,target:IdNodeTarget} */
    private static function value(\Closure $key): array
    {
        $value = self::values()[$key] ?? null;
        if (!is_array($value)) {
            throw new \LogicException('发号许可敏感材料不在本进程内存');
        }

        return $value;
    }

    /** @return \WeakMap<\Closure, array{token:string,sessionId:string,target:IdNodeTarget}> */
    private static function values(): \WeakMap
    {
        if (!self::$values instanceof \WeakMap) {
            self::$values = new \WeakMap();
        }

        return self::$values;
    }
}
