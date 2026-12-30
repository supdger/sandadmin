<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Contract;

/**
 * 插件标识与 Webman 插件名的对应：Webman 的命名空间与 /app/ 路径都不含连字符，
 * 去掉连字符后同名的两个插件包无法区分归属，只能保留一个。
 */
final class PluginName
{
    /** 宿主自身占用的插件名 */
    private const string HOST = 'sandadmin';

    public static function compact(string $app): string
    {
        return str_replace('-', '', $app);
    }

    /** @return list<string> 带 manifest.json 的插件目录名，不含宿主自身 */
    public static function packaged(string $pluginRoot): array
    {
        clearstatcache();
        $apps = [];
        foreach (glob($pluginRoot . '/*/manifest.json') ?: [] as $manifest) {
            $app = basename(dirname($manifest));
            if ($app !== self::HOST) {
                $apps[] = $app;
            }
        }

        return $apps;
    }

    /**
     * @param list<string> $apps
     * @return list<string> 每组重名一条说明；空表示没有冲突
     */
    public static function conflicts(array $apps): array
    {
        $groups = [self::HOST => [self::HOST]];
        foreach ($apps as $app) {
            $groups[self::compact($app)][] = $app;
        }
        $conflicts = [];
        foreach ($groups as $name => $group) {
            if (count($group) > 1) {
                $conflicts[] = '插件标识冲突：' . implode('、', $group) . ' 去掉连字符后同名，系统无法区分它们；'
                    . ($name === self::HOST ? '请移除与宿主同名的插件目录' : '请只保留其中一个插件目录');
            }
        }

        return $conflicts;
    }
}
