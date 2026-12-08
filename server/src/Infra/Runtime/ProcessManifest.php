<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Runtime;

use Dotenv\Dotenv;

/** webman 启动口径的进程清单读取；只装载配置，不执行 bootstrap 或连接外部服务。 */
final class ProcessManifest
{
    public static function main(string $serverRoot): int
    {
        self::loadEnvironment($serverRoot);
        \support\App::loadAllConfig(['route', 'container']);
        $processes = config('process', []);
        if (!is_array($processes)) {
            throw new \RuntimeException('config/process.php 必须返回数组');
        }
        $json = json_encode(['processes' => self::filterEnabledNames($processes)], JSON_UNESCAPED_UNICODE);
        if ($json === false) {
            throw new \RuntimeException('启用进程清单 JSON 编码失败');
        }
        fwrite(STDOUT, $json . PHP_EOL);

        return 0;
    }

    /**
     * 与 webman worker_start 同口径：只有存在 enable 且取反为真才跳过；
     * null 因 isset 为 false 仍按启用处理。
     *
     * @param array<string|int, mixed> $processes
     * @return list<string>
     */
    public static function filterEnabledNames(array $processes): array
    {
        $names = [];
        foreach ($processes as $name => $config) {
            if (!is_array($config)) {
                throw new \RuntimeException('process.' . (string) $name . ' 配置必须返回数组');
            }
            if (!(isset($config['enable']) && !$config['enable'])) {
                $names[] = (string) $name;
            }
        }
        sort($names, SORT_STRING);

        return $names;
    }

    private static function loadEnvironment(string $serverRoot): void
    {
        if (class_exists(Dotenv::class) && is_file($serverRoot . '/.env')) {
            Dotenv::createUnsafeImmutable($serverRoot)->load();
        }
    }
}
