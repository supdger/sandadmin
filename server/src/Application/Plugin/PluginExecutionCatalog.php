<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Application\Plugin;

/**
 * 宿主登记的插件执行主体绑定表。
 * HTTP 绑定来自契约构建产物；任务与文件绑定由宿主装配时显式注入。
 * 调度入口只按绑定表反查插件主体，不接受调用方自报插件名。
 */
final readonly class PluginExecutionCatalog
{
    /** @var array<string, string> */
    private array $httpRoutes;

    /** @var array<string, string> */
    private array $taskTypes;

    /** @var array<string, string> */
    private array $fileUsages;

    /**
     * @param list<array{method: string, path: string, handler: string, plugin: string}> $httpBindings
     * @param array<string, string> $taskBindings 任务类型 => 插件标识
     * @param array<string, string> $fileUsageBindings 文件用途键 => 插件标识
     */
    public function __construct(array $httpBindings = [], array $taskBindings = [], array $fileUsageBindings = [])
    {
        $httpRoutes = [];
        foreach ($httpBindings as $index => $binding) {
            $method = strtoupper($binding['method']);
            $path = $binding['path'];
            $handler = $binding['handler'];
            $plugin = self::pluginCode($binding['plugin'], 'http.' . $index);
            if (!in_array($method, ['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'HEAD', 'OPTIONS'], true)
                || !str_starts_with($path, '/')
                || preg_match('/^[A-Za-z_][A-Za-z0-9_\\\\]*::[A-Za-z_][A-Za-z0-9_]*$/', $handler) !== 1) {
                throw new \InvalidArgumentException('插件 HTTP 执行绑定形状非法');
            }
            $key = self::httpKey($method, $path, $handler);
            if (isset($httpRoutes[$key]) && $httpRoutes[$key] !== $plugin) {
                throw new \InvalidArgumentException('插件 HTTP 执行绑定重复');
            }
            $httpRoutes[$key] = $plugin;
        }

        $taskTypes = [];
        foreach ($taskBindings as $type => $plugin) {
            if (preg_match('/^[a-z][a-z0-9_.]{0,63}$/', $type) !== 1) {
                throw new \InvalidArgumentException('插件任务类型非法');
            }
            $taskTypes[$type] = self::pluginCode($plugin, 'task.' . $type);
        }

        $fileUsages = [];
        foreach ($fileUsageBindings as $usage => $plugin) {
            if (preg_match('/^[a-z][a-z0-9._-]{0,127}$/', $usage) !== 1) {
                throw new \InvalidArgumentException('插件文件用途键非法');
            }
            $fileUsages[$usage] = self::pluginCode($plugin, 'file.' . $usage);
        }

        $this->httpRoutes = $httpRoutes;
        $this->taskTypes = $taskTypes;
        $this->fileUsages = $fileUsages;
    }

    public static function empty(): self
    {
        return new self();
    }

    /** 读取契约构建产物中的 HTTP 路由主体绑定；产物缺 bindings 字段按空表处理。 */
    public static function fromGeneratedFile(string $file): self
    {
        $raw = is_file($file) ? file_get_contents($file) : false;
        $decoded = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($decoded)) {
            throw new \RuntimeException('插件路由主体绑定产物缺失或不是合法 JSON');
        }
        $rows = $decoded['bindings'] ?? [];
        if (!is_array($rows) || !array_is_list($rows)) {
            throw new \RuntimeException('插件路由主体绑定产物的 bindings 不是 list');
        }
        $bindings = [];
        foreach ($rows as $index => $row) {
            if (!is_array($row)) {
                throw new \RuntimeException('插件路由主体绑定产物行不是 map');
            }
            $bindings[] = [
                'method' => is_string($row['method'] ?? null) ? $row['method'] : '',
                'path' => is_string($row['path'] ?? null) ? $row['path'] : '',
                'handler' => is_string($row['handler'] ?? null) ? $row['handler'] : '',
                'plugin' => is_string($row['plugin'] ?? null) ? $row['plugin'] : '',
            ];
        }

        return new self($bindings);
    }

    public static function fromDefaultFile(): self
    {
        return self::fromGeneratedFile(dirname(__DIR__, 3) . '/config/plugin-routes.generated.json');
    }

    public function pluginForHttp(string $method, string $path, string $handler): ?string
    {
        return $this->httpRoutes[self::httpKey(strtoupper($method), $path, $handler)] ?? null;
    }

    public function hasHttpRoute(string $method, string $path): bool
    {
        $prefix = strtoupper($method) . ' ' . $path . ' ';
        foreach (array_keys($this->httpRoutes) as $key) {
            if (str_starts_with($key, $prefix)) {
                return true;
            }
        }

        return false;
    }

    public function pluginForTask(string $type): ?string
    {
        return $this->taskTypes[$type] ?? null;
    }

    public function pluginForFileUsage(string $usage): ?string
    {
        return $this->fileUsages[$usage] ?? null;
    }

    private static function httpKey(string $method, string $path, string $handler): string
    {
        return $method . ' ' . $path . ' ' . $handler;
    }

    private static function pluginCode(mixed $plugin, string $field): string
    {
        if (!is_string($plugin) || preg_match('/^[a-z0-9][a-z0-9_-]{0,63}$/', $plugin) !== 1) {
            throw new \InvalidArgumentException('插件执行绑定主体非法：' . $field);
        }

        return $plugin;
    }
}
