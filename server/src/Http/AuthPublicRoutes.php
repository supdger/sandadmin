<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Http;

/**
 * 契约外公开放行路由的进程级登记表。只在路由启动装配期写入，
 * 请求期只读；表项必须是精确静态路径，不支持通配符。
 */
final class AuthPublicRoutes
{
    /** @var array<string, true> */
    private array $routes = [];

    public function allow(string $method, string $path): void
    {
        [$method, $path] = self::normalize($method, $path);
        $this->routes[$method . ' ' . $path] = true;
    }

    public function has(string $method, string $path): bool
    {
        [$method, $path] = self::normalize($method, $path);

        return isset($this->routes[$method . ' ' . $path]);
    }

    /** @return array{0: string, 1: string} */
    private static function normalize(string $method, string $path): array
    {
        $method = strtoupper(trim($method));
        if (preg_match('/^[A-Z]+$/', $method) !== 1) {
            throw new \InvalidArgumentException('HTTP method must contain only letters');
        }
        if (!str_starts_with($path, '/') || strlen($path) > 2048 || preg_match('/[\x00-\x20]/', $path) === 1) {
            throw new \InvalidArgumentException('public route must be an exact path');
        }

        return [$method, $path];
    }
}
