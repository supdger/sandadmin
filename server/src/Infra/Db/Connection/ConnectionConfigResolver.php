<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Db\Connection;

/** 按配置引用解析真实连接数组；引用缺失时报错，不用默认连接顶替。 */
final class ConnectionConfigResolver
{
    /** @param array<array-key, mixed> $databaseConfig */
    public function __construct(private readonly array $databaseConfig)
    {
    }

    /** @return array<array-key, mixed> */
    public function resolve(string $configKey): array
    {
        $value = null;
        $found = false;
        if (str_starts_with($configKey, 'database.')) {
            [$value, $found] = $this->readLocal(substr($configKey, strlen('database.')));
        }
        if (!$found) {
            $external = $this->databaseConfig['external_configs'] ?? null;
            if (is_array($external) && array_key_exists($configKey, $external)) {
                $value = $external[$configKey];
                $found = true;
            }
        }
        if (!$found && function_exists('config')) {
            try {
                $configured = config($configKey);
                if (is_array($configured)) {
                    $value = $configured;
                    $found = true;
                }
            } catch (\Throwable) {
                // 裸 CLI/测试没有完整配置系统：继续按缺失引用报错。
            }
        }
        if (!$found || !is_array($value)) {
            throw new ConnectionAccessException("命名连接配置引用 {$configKey} 缺失或不是数组");
        }

        return $value;
    }

    /**
     * @return array{mixed, bool}
     */
    private function readLocal(string $path): array
    {
        $value = $this->databaseConfig;
        foreach (explode('.', $path) as $segment) {
            if ($segment === '' || !is_array($value) || !array_key_exists($segment, $value)) {
                return [null, false];
            }
            $value = $value[$segment];
        }

        return [$value, true];
    }
}
