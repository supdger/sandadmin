<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace app\support;

/** 把 0.x 定时任务默认进程入口替换成宿主降级外壳；宿主改过的配置不动。 */
final class LegacyCrontabConfigPatch
{
    private const SOURCE = "'handler' => plugin\\sandadmin\\process\\Task::class";

    private const TARGET = "'handler' => app\\process\\LegacyCrontabWorker::class";

    public static function patch(string $root): bool
    {
        $path = rtrim($root, '/') . '/plugin/sandadmin/config/process.php';
        if (!is_file($path)) {
            return false;
        }
        $contents = file_get_contents($path);
        if (!is_string($contents)) {
            throw new \RuntimeException('无法读取旧定时任务进程配置');
        }
        if (str_contains($contents, self::TARGET) || !str_contains($contents, self::SOURCE)) {
            return false;
        }
        if (file_put_contents($path, str_replace(self::SOURCE, self::TARGET, $contents)) === false) {
            throw new \RuntimeException('无法写入旧定时任务进程配置');
        }

        return true;
    }

    private function __construct()
    {
    }
}
