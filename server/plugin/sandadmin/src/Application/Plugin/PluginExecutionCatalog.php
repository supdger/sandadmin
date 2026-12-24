<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Application\Plugin;

use Sandadmin\Contract\AssemblyRuntime;

/**
 * 宿主登记的插件执行主体与受信任处理器绑定表。
 * HTTP 绑定来自契约构建产物；任务与文件绑定由宿主装配时显式注入。
 * 调度入口只按绑定表反查插件主体并核验处理器身份，不接受调用方自报插件名。
 */
final readonly class PluginExecutionCatalog
{
    /** @var array<string, array{handler: string, plugin: string, invoker: ?PluginHttpInvokerInterface, permission_kind: string, permission_codes: list<string>}> */
    private array $httpRoutes;

    /** @var array<string, string> */
    private array $taskTypes;

    /** @var array<string, array{plugin: string, handler: callable}> */
    private array $fileUsages;

    /**
     * @param list<array{method: string, path: string, handler: string, plugin: string, invoker?: mixed, permission_kind?: mixed, permission_codes?: mixed}> $httpBindings
     * @param array<string, string> $taskBindings 任务类型 => 插件标识
     * @param array<array-key, mixed> $fileUsageBindings 文件用途键 => 宿主登记的 plugin+handler 绑定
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
                || !self::isHandlerKey($handler)) {
                throw new \InvalidArgumentException('invalid plugin HTTP execution binding shape');
            }
            $routeKey = self::httpRouteKey($method, $path);
            if (isset($httpRoutes[$routeKey])) {
                throw new \InvalidArgumentException('duplicate plugin HTTP execution binding');
            }
            $invoker = $binding['invoker'] ?? null;
            if ($invoker !== null && !$invoker instanceof PluginHttpInvokerInterface) {
                throw new \InvalidArgumentException('invalid plugin HTTP static invoker type');
            }
            [$permissionKind, $permissionCodes] = self::permissionRequirement(
                $binding['permission_kind'] ?? null,
                $binding['permission_codes'] ?? null,
            );
            $httpRoutes[$routeKey] = [
                'handler' => $handler,
                'plugin' => $plugin,
                'invoker' => $invoker,
                'permission_kind' => $permissionKind,
                'permission_codes' => $permissionCodes,
            ];
        }

        $taskTypes = [];
        foreach ($taskBindings as $type => $plugin) {
            if (preg_match('/^[a-z][a-z0-9_.]{0,63}$/', (string) $type) !== 1) {
                throw new \InvalidArgumentException('invalid plugin task type');
            }
            $taskTypes[(string) $type] = self::pluginCode($plugin, 'task.' . (string) $type);
        }

        $this->httpRoutes = $httpRoutes;
        $this->taskTypes = $taskTypes;
        $this->fileUsages = self::normalizeFileUsageBindings($fileUsageBindings);
    }

    public static function empty(): self
    {
        return new self();
    }

    /**
     * 读取契约构建产物中的 HTTP 路由主体绑定；产物缺 bindings 字段按空表处理。
     *
     * @param array<string, string> $taskBindings
     * @param array<array-key, mixed> $fileUsageBindings
     */
    public static function fromGeneratedFile(string $file, array $taskBindings = [], array $fileUsageBindings = []): self
    {
        $raw = is_file($file) ? file_get_contents($file) : false;
        $decoded = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($decoded)) {
            throw new \RuntimeException('plugin route binding artifact is missing or is not valid JSON');
        }

        return self::fromGeneratedDocument(self::stringKeyedArray($decoded), $taskBindings, $fileUsageBindings);
    }

    /**
     * 从已经验证过的装配成员内容构造执行绑定表。
     *
     * @param array<string, mixed> $decoded
     * @param array<string, string> $taskBindings
     * @param array<array-key, mixed> $fileUsageBindings
     */
    public static function fromGeneratedDocument(array $decoded, array $taskBindings = [], array $fileUsageBindings = []): self
    {
        $rows = $decoded['bindings'] ?? [];
        if (!is_array($rows) || !array_is_list($rows)) {
            throw new \RuntimeException('plugin route binding artifact bindings must be a list');
        }
        $bindings = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                throw new \RuntimeException('plugin route binding artifact row must be a map');
            }
            $bindings[] = [
                'method' => is_string($row['method'] ?? null) ? $row['method'] : '',
                'path' => is_string($row['path'] ?? null) ? $row['path'] : '',
                'handler' => is_string($row['handler'] ?? null) ? $row['handler'] : '',
                'plugin' => is_string($row['plugin'] ?? null) ? $row['plugin'] : '',
                'permission_kind' => $row['permission_kind'] ?? null,
                'permission_codes' => $row['permission_codes'] ?? null,
            ];
        }

        return new self($bindings, $taskBindings, $fileUsageBindings);
    }

    /**
     * 宿主 Webman 默认装配使用的执行绑定表：HTTP 来自契约产物，
     * 文件用途回调只能由宿主配置显式登记，不能由调用方现场自报。
     *
     * @param array<array-key, mixed> $fileUsageBindings
     */
    public static function fromDefaultFile(array $fileUsageBindings = []): self
    {
        $assembly = AssemblyRuntime::current();
        if ($assembly !== null) {
            return self::fromGeneratedDocument($assembly->pluginRouteDocument(), [], $fileUsageBindings);
        }

        return self::fromGeneratedFile(dirname(__DIR__, 3) . '/config/plugin-routes.generated.json', [], $fileUsageBindings);
    }

    /**
     * JSON 对象解码后的键必须是字符串；数字键或 list 不是绑定表文档。
     *
     * @param array<array-key, mixed> $decoded
     * @return array<string, mixed>
     */
    private static function stringKeyedArray(array $decoded): array
    {
        $normalized = [];
        foreach ($decoded as $key => $value) {
            if (!is_string($key)) {
                throw new \RuntimeException('plugin route binding artifact must be a JSON object');
            }
            $normalized[$key] = $value;
        }

        return $normalized;
    }

    /**
     * 宿主文件配置里的插件用途绑定表；键非法或不是数组时不静默降级为空表。
     * 进程内 HTTP 与文件装配共用同一份提取逻辑，保证两侧拼出的登记表内容一致。
     *
     * @param array<array-key, mixed> $fileConfig
     * @return array<array-key, mixed>
     */
    public static function resolveFileUsages(array $fileConfig): array
    {
        $bindings = $fileConfig['plugin_file_usages'] ?? [];
        if (!is_array($bindings)) {
            throw new \InvalidArgumentException('invalid host plugin file usage binding table shape');
        }

        return $bindings;
    }

    /**
     * 内容级比对：HTTP 路由、任务类型与文件用途三段绑定逐键一致才算同一份登记表。
     * 文件用途回调按宿主登记的同一回调身份比较，字符串键相同但闭包换人不算一致。
     */
    public function hasSameBindings(self $other): bool
    {
        if ($this->httpRoutes !== $other->httpRoutes || $this->taskTypes !== $other->taskTypes) {
            return false;
        }
        if (array_keys($this->fileUsages) !== array_keys($other->fileUsages)) {
            return false;
        }
        foreach ($this->fileUsages as $usage => $binding) {
            $candidate = $other->fileUsages[$usage];
            if ($binding['plugin'] !== $candidate['plugin']) {
                return false;
            }
            if (!self::matchesCallback($binding['handler'], $candidate['handler'])) {
                return false;
            }
        }

        return true;
    }

    /**
     * 校验并规范化文件用途绑定。闭包按对象身份绑定；类方法/函数回调
     * 必须是真实 callable，避免把声明表写成可复制冒用的字符串口令。
     *
     * @param array<array-key, mixed> $bindings
     * @return array<string, array{plugin: string, handler: callable}>
     */
    public static function normalizeFileUsageBindings(array $bindings): array
    {
        $normalized = [];
        foreach ($bindings as $usage => $binding) {
            if (!is_string($usage) || preg_match('/^[a-z][a-z0-9._-]{0,127}$/', $usage) !== 1) {
                throw new \InvalidArgumentException('invalid plugin file usage key');
            }
            if (!is_array($binding)) {
                throw new \InvalidArgumentException('invalid plugin file usage binding shape');
            }
            $handler = $binding['handler'] ?? null;
            if (!is_callable($handler) || (is_object($handler) && !$handler instanceof \Closure)) {
                throw new \InvalidArgumentException('invalid trusted plugin file usage callback');
            }
            $normalized[$usage] = [
                'plugin' => self::pluginCode($binding['plugin'] ?? null, 'file.' . $usage),
                'handler' => $handler,
            ];
        }

        return $normalized;
    }

    public function pluginForHttp(string $method, string $path, string $handler): ?string
    {
        $binding = $this->httpRoutes[self::httpRouteKey(strtoupper($method), $path)] ?? null;
        if ($binding === null || $binding['handler'] !== $handler) {
            return null;
        }

        return $binding['plugin'];
    }

    public function hasHttpRoute(string $method, string $path): bool
    {
        return isset($this->httpRoutes[self::httpRouteKey(strtoupper($method), $path)]);
    }

    /** 已登记路由自带的静态执行器；契约产物装配没有实例时返回 null，由宿主落回生成执行器。 */
    public function httpInvoker(string $method, string $path, string $handler): ?PluginHttpInvokerInterface
    {
        $binding = $this->httpRoutes[self::httpRouteKey(strtoupper($method), $path)] ?? null;
        if ($binding === null || $binding['handler'] !== $handler) {
            return null;
        }

        return $binding['invoker'];
    }

    /**
     * 已登记路由声明的权限门槛；处理器身份不符时视同未登记。
     *
     * @return array{kind: string, codes: list<string>}|null
     */
    public function httpPermission(string $method, string $path, string $handler): ?array
    {
        $binding = $this->httpRoutes[self::httpRouteKey(strtoupper($method), $path)] ?? null;
        if ($binding === null || $binding['handler'] !== $handler) {
            return null;
        }

        return ['kind' => $binding['permission_kind'], 'codes' => $binding['permission_codes']];
    }

    public function pluginForTask(string $type): ?string
    {
        return $this->taskTypes[$type] ?? null;
    }

    public function pluginForFileUsage(string $usage): ?string
    {
        return $this->fileUsages[$usage]['plugin'] ?? null;
    }

    public function fileUsageHandler(string $usage): ?callable
    {
        return $this->fileUsages[$usage]['handler'] ?? null;
    }

    public function matchesFileUsageHandler(string $usage, callable $handler): bool
    {
        $trusted = $this->fileUsageHandler($usage);

        return $trusted !== null && self::matchesCallback($trusted, $handler);
    }

    private static function matchesCallback(callable $trusted, callable $candidate): bool
    {
        if ($trusted instanceof \Closure || $candidate instanceof \Closure) {
            return $trusted === $candidate;
        }
        if (is_string($trusted) && is_string($candidate)) {
            return $trusted === $candidate;
        }
        $trustedKey = is_array($trusted) ? self::resolveStaticCallbackKey($trusted) : (is_string($trusted) ? $trusted : null);
        $candidateKey = is_array($candidate) ? self::resolveStaticCallbackKey($candidate) : (is_string($candidate) ? $candidate : null);
        if ($trustedKey !== null && $candidateKey !== null) {
            return $trustedKey === $candidateKey;
        }
        if (!is_array($trusted) || !is_array($candidate)) {
            return false;
        }
        $trustedTarget = $trusted[0];
        $candidateTarget = $candidate[0];

        return is_object($trustedTarget)
            && is_object($candidateTarget)
            && $trustedTarget === $candidateTarget
            && $trusted[1] === $candidate[1];
    }

    /** @param array<array-key, mixed> $callback */
    private static function resolveStaticCallbackKey(array $callback): ?string
    {
        $target = $callback[0] ?? null;
        $action = $callback[1] ?? null;
        if (!is_string($target) || !is_string($action) || $target === '' || $action === '') {
            return null;
        }

        return $target . '::' . $action;
    }

    private static function httpRouteKey(string $method, string $path): string
    {
        return $method . ' ' . $path;
    }

    private static function isHandlerKey(string $handler): bool
    {
        return preg_match('/^[A-Za-z_][A-Za-z0-9_\\\\]*::[A-Za-z_][A-Za-z0-9_]*$/', $handler) === 1;
    }

    /** @return array{string, list<string>} */
    private static function permissionRequirement(mixed $kind, mixed $codes): array
    {
        if (!is_string($kind) || !in_array($kind, ['public', 'authenticated', 'super', 'single', 'any_of', 'all_of'], true)) {
            throw new \InvalidArgumentException('invalid plugin HTTP permission requirement');
        }
        if (!is_array($codes) || !array_is_list($codes)) {
            throw new \InvalidArgumentException('invalid plugin HTTP permission codes');
        }
        $normalized = [];
        foreach ($codes as $code) {
            if (!is_string($code) || preg_match('/^[a-z][a-z0-9_]*(:[a-z0-9][a-z0-9_-]*)+$/', $code) !== 1) {
                throw new \InvalidArgumentException('invalid plugin HTTP permission code');
            }
            $normalized[] = $code;
        }
        if (in_array($kind, ['public', 'authenticated', 'super'], true)) {
            if ($normalized !== []) {
                throw new \InvalidArgumentException('reserved plugin HTTP permission kind must not carry codes');
            }
        } elseif ($kind === 'single') {
            if (count($normalized) !== 1) {
                throw new \InvalidArgumentException('single plugin HTTP permission must carry exactly one code');
            }
        } elseif (count($normalized) < 2) {
            throw new \InvalidArgumentException('compound plugin HTTP permission must carry at least two codes');
        }

        return [$kind, $normalized];
    }

    private static function pluginCode(mixed $plugin, string $field): string
    {
        if (!is_string($plugin) || preg_match('/^[a-z0-9][a-z0-9_-]{0,63}$/', $plugin) !== 1) {
            throw new \InvalidArgumentException('invalid plugin execution binding owner: ' . $field);
        }

        return $plugin;
    }
}
