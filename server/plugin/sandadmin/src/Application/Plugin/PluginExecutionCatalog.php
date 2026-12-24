<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Application\Plugin;

use Sandadmin\Task\PluginTaskHandler;

/**
 * 宿主登记的插件执行主体与受信任处理器绑定表。
 * HTTP 绑定来自契约构建产物；任务与文件绑定由宿主装配时显式注入。
 * 调度入口只按绑定表反查插件主体并核验处理器身份，不接受调用方自报插件名。
 */
final readonly class PluginExecutionCatalog
{
    /** @var array<string, array{handler: string, plugin: string, invoker: ?PluginHttpInvokerInterface, permission_kind: string, permission_codes: list<string>}> */
    private array $httpRoutes;

    /** @var array<string, array{plugin: string, handler: string|null}> */
    private array $taskTypes;

    /** @var array<string, array{plugin: string, handler: callable}> */
    private array $fileUsages;

    /** @var array<string, array{plugin: string, handler: callable}> */
    private array $streamOperations;

    /** @var array<string, string> 开放为 SSE 入口的流式操作键 => 宿主登记的开流权限 */
    private array $streamPermissions;

    private string $frozenReleaseId;

    /**
     * @param list<array{method: string, path: string, handler: string, plugin: string, invoker?: mixed, permission_kind?: mixed, permission_codes?: mixed}> $httpBindings
     * @param array<string, mixed> $taskBindings 任务类型 => 插件标识，或宿主登记的 plugin+handler 绑定
     * @param array<array-key, mixed> $fileUsageBindings 文件用途键 => 宿主登记的 plugin+handler 绑定
     * @param array<array-key, mixed> $streamOperationBindings 流式短期操作键 => 宿主登记的 plugin+handler 绑定
     */
    public function __construct(
        array $httpBindings = [],
        array $taskBindings = [],
        array $fileUsageBindings = [],
        array $streamOperationBindings = [],
    ) {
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
        foreach ($taskBindings as $type => $binding) {
            if (preg_match('/^[a-z][a-z0-9_.]{0,63}$/', (string) $type) !== 1) {
                throw new \InvalidArgumentException('invalid plugin task type');
            }
            $handlerFingerprint = null;
            $plugin = $binding;
            if (is_array($binding)) {
                $handler = $binding['handler'] ?? null;
                if (!$handler instanceof PluginTaskHandler) {
                    throw new \InvalidArgumentException('invalid plugin task handler binding');
                }
                $handlerFingerprint = self::objectFingerprint($handler);
                $plugin = $binding['plugin'] ?? null;
            }
            $taskTypes[(string) $type] = [
                'plugin' => self::pluginCode($plugin, 'task.' . (string) $type),
                'handler' => $handlerFingerprint,
            ];
        }

        $this->httpRoutes = $httpRoutes;
        $this->taskTypes = $taskTypes;
        $this->fileUsages = self::normalizeFileUsageBindings($fileUsageBindings);
        $this->streamOperations = self::normalizeFileUsageBindings($streamOperationBindings);
        $streamPermissions = [];
        foreach ($streamOperationBindings as $key => $binding) {
            $permission = is_array($binding) ? ($binding['permission'] ?? null) : null;
            if ($permission === null) {
                continue;
            }
            if (!is_string($permission) || preg_match('/^[a-z0-9][a-z0-9_.:-]{1,95}$/', $permission) !== 1) {
                throw new \InvalidArgumentException('invalid plugin stream permission');
            }
            $streamPermissions[(string) $key] = $permission;
        }
        ksort($streamPermissions);
        $this->streamPermissions = $streamPermissions;
        $this->frozenReleaseId = $this->calculateReleaseId();
    }

    public static function empty(): self
    {
        return new self();
    }

    /**
     * 读取契约构建产物中的 HTTP 路由主体绑定；产物缺 bindings 字段按空表处理。
     *
     * @param array<string, mixed> $taskBindings
     * @param array<array-key, mixed> $fileUsageBindings
     * @param array<array-key, mixed> $streamOperationBindings
     */
    public static function fromGeneratedFile(string $file, array $taskBindings = [], array $fileUsageBindings = [], array $streamOperationBindings = []): self
    {
        $raw = is_file($file) ? file_get_contents($file) : false;
        $decoded = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($decoded)) {
            throw new \RuntimeException('plugin route binding artifact is missing or is not valid JSON');
        }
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

        return new self($bindings, $taskBindings, $fileUsageBindings, $streamOperationBindings);
    }

    /**
     * 宿主 Webman 默认装配使用的执行绑定表：HTTP 来自契约产物，
     * 文件用途回调只能由宿主配置显式登记，不能由调用方现场自报。
     *
     * @param array<array-key, mixed> $fileUsageBindings
     * @param array<array-key, mixed> $streamOperationBindings
     */
    public static function fromDefaultFile(array $fileUsageBindings = [], array $streamOperationBindings = []): self
    {
        return self::fromGeneratedFile(dirname(__DIR__, 3) . '/config/plugin-routes.generated.json', [], $fileUsageBindings, $streamOperationBindings);
    }

    /** 宿主唯一执行装配装载口：HTTP 契约产物、文件与流式操作绑定同一次冻结，禁止各入口各拼一份。 */
    public static function fromHostConfig(?string $generatedFile = null): self
    {
        $fileConfig = function_exists('config') ? config('plugin.sandadmin.file') : [];
        $streamConfig = function_exists('config') ? config('plugin.sandadmin.stream') : [];
        $taskConfig = function_exists('config') ? config('plugin.sandadmin.task') : [];

        return self::fromGeneratedFile(
            $generatedFile ?? dirname(__DIR__, 3) . '/config/plugin-routes.generated.json',
            self::resolveTaskHandlers(is_array($taskConfig) ? $taskConfig : []),
            self::resolveFileUsages(is_array($fileConfig) ? $fileConfig : []),
            self::resolveStreamOperations(is_array($streamConfig) ? $streamConfig : []),
        );
    }

    /**
     * 宿主任务配置里的插件任务绑定：类型 => 插件主体 + 处理器实例；形状非法直接拒绝装配。
     *
     * @param array<array-key, mixed> $taskConfig
     * @return array<string, array{plugin: string, handler: PluginTaskHandler}>
     */
    public static function resolveTaskHandlers(array $taskConfig): array
    {
        $bindings = $taskConfig['plugin_task_handlers'] ?? [];
        if (!is_array($bindings)) {
            throw new \InvalidArgumentException('invalid host plugin task binding table shape');
        }
        $resolved = [];
        foreach ($bindings as $type => $binding) {
            $handler = is_array($binding) ? ($binding['handler'] ?? null) : null;
            if (!is_string($type) || !is_array($binding) || !$handler instanceof PluginTaskHandler) {
                throw new \InvalidArgumentException('invalid host plugin task binding shape');
            }
            $resolved[$type] = ['plugin' => self::pluginCode($binding['plugin'] ?? null, 'task.' . $type), 'handler' => $handler];
        }

        return $resolved;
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
     * 宿主流式配置里的插件短期操作绑定表；键非法或不是数组时 fail-closed。
     *
     * @param array<array-key, mixed> $streamConfig
     * @return array<array-key, mixed>
     */
    public static function resolveStreamOperations(array $streamConfig): array
    {
        $bindings = $streamConfig['plugin_stream_operations'] ?? [];
        if (!is_array($bindings)) {
            throw new \InvalidArgumentException('invalid host plugin stream operation binding table shape');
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
        if (array_keys($this->streamOperations) !== array_keys($other->streamOperations)) {
            return false;
        }
        if ($this->streamPermissions !== $other->streamPermissions) {
            return false;
        }
        foreach ($this->streamOperations as $operationKey => $binding) {
            $candidate = $other->streamOperations[$operationKey];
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

    /**
     * 构造时冻结的装配代次；读取不再检查回调或磁盘，原地替换制品不会提升旧装配代次。
     */
    public function releaseId(): string
    {
        return $this->frozenReleaseId;
    }

    /**
     * 装配时覆盖 HTTP、任务、文件与流式四段绑定；闭包按定义文件内容哈希
     * 加行号参与摘要，同一制品跨进程代次一致，制品内容变化由新装配生成新代次。
     */
    private function calculateReleaseId(): string
    {
        $http = [];
        foreach ($this->httpRoutes as $route => $binding) {
            $http[$route] = [
                'handler' => $binding['handler'],
                'handler_impl' => self::methodFingerprint($binding['handler']),
                'plugin' => $binding['plugin'],
                'invoker' => $binding['invoker'] === null ? null : [
                    'class' => $binding['invoker']::class,
                    'impl' => self::objectFingerprint($binding['invoker']),
                ],
                'permission_kind' => $binding['permission_kind'],
                'permission_codes' => $binding['permission_codes'],
            ];
        }
        $callbacks = self::bindingFingerprints($this->fileUsages);
        $streamCallbacks = self::bindingFingerprints($this->streamOperations);
        ksort($http);
        $tasks = $this->taskTypes;
        ksort($tasks);
        $encoded = json_encode([
            'http' => $http,
            'tasks' => $tasks,
            'files' => $callbacks,
            'streams' => $streamCallbacks,
            'stream_permissions' => $this->streamPermissions,
        ], JSON_UNESCAPED_SLASHES);
        if (!is_string($encoded)) {
            throw new \RuntimeException('plugin execution catalog release fingerprint encode failed');
        }

        return hash('sha256', $encoded);
    }


    /**
     * @param array<string, array{plugin: string, handler: callable}> $bindings
     * @return array<string, array{plugin: string, handler: string}>
     */
    private static function bindingFingerprints(array $bindings): array
    {
        $rows = [];
        foreach ($bindings as $key => $binding) {
            $rows[$key] = [
                'plugin' => $binding['plugin'],
                'handler' => self::callbackFingerprint($binding['handler']),
            ];
        }
        ksort($rows);

        return $rows;
    }

    /** HTTP 声明的 Class::method 处理器：能反射时按定义文件内容参与代次，未装载时保留稳定身份。 */
    private static function methodFingerprint(string $handler): string
    {
        [$class, $method] = explode('::', $handler, 2);
        if (!class_exists($class) || !method_exists($class, $method)) {
            return 'unresolved:' . $handler;
        }
        try {
            return self::reflectionFingerprint('method:' . $handler, new \ReflectionMethod($class, $method));
        } catch (\ReflectionException) {
            return 'unresolved:' . $handler;
        }
    }

    /** 对象处理器按定义文件内容参与代次；同一制品复制到不同目录仍得到同一指纹。 */
    private static function objectFingerprint(object $object): string
    {
        return self::reflectionFingerprint('object:' . $object::class, new \ReflectionClass($object));
    }

    /** @param \ReflectionClass<object>|\ReflectionFunctionAbstract $reflection */
    private static function reflectionFingerprint(string $kind, \ReflectionClass|\ReflectionFunctionAbstract $reflection): string
    {
        $file = $reflection->getFileName();
        $start = $reflection->getStartLine();
        $end = $reflection->getEndLine();
        $lines = (is_int($start) ? (string) $start : '?') . '-' . (is_int($end) ? (string) $end : '?');
        if (!is_string($file) || $file === '') {
            return $kind . ':internal:' . $lines;
        }
        $digest = is_file($file) ? hash_file('sha256', $file) : false;

        return $kind . ':' . (is_string($digest) ? $digest : 'unreadable') . ':' . $lines;
    }

    private static function callbackTargetFingerprint(object|string $target): string
    {
        $class = is_object($target) ? $target::class : $target;
        if (!class_exists($class)) {
            return (is_object($target) ? 'object:' : 'class:') . $class;
        }
        try {
            return self::reflectionFingerprint('callback-class:' . $class, new \ReflectionClass($class));
        } catch (\ReflectionException) {
            return 'class:' . $class;
        }
    }

    /**
     * 装配时按文件内容哈希 + 行号计算处理器指纹：同一制品复制到不同目录代次一致，
     * 新装配读取的文件内容变化（含无关段落）会改变代次，与部署制品的整包替换口径一致。
     *
     * @param callable $handler
     */
    private static function callbackFingerprint(callable $handler): string
    {
        if ($handler instanceof \Closure) {
            return self::reflectionFingerprint('closure', new \ReflectionFunction($handler));
        }
        if (is_string($handler)) {
            if (self::isHandlerKey($handler)) {
                return self::methodFingerprint($handler);
            }
            try {
                return self::reflectionFingerprint('function:' . $handler, new \ReflectionFunction($handler));
            } catch (\ReflectionException) {
                return 'string:' . $handler;
            }
        }
        if (is_array($handler)) {
            $target = $handler[0];
            $method = $handler[1];
            try {
                $methodFingerprint = self::reflectionFingerprint('callback', new \ReflectionMethod($target, (string) $method));

                return $methodFingerprint . '|' . self::callbackTargetFingerprint($target);
            } catch (\ReflectionException) {
                $targetText = is_object($target) ? 'object:' . $target::class : 'class:' . $target;

                return $targetText . '::' . (string) $method;
            }
        }

        return 'unknown';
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
        return $this->taskTypes[$type]['plugin'] ?? null;
    }

    public function pluginForFileUsage(string $usage): ?string
    {
        return $this->fileUsages[$usage]['plugin'] ?? null;
    }

    public function fileUsageHandler(string $usage): ?callable
    {
        return $this->fileUsages[$usage]['handler'] ?? null;
    }

    public function pluginForStreamOperation(string $operationKey): ?string
    {
        return $this->streamOperations[$operationKey]['plugin'] ?? null;
    }

    public function streamOperationHandler(string $operationKey): ?callable
    {
        return $this->streamOperations[$operationKey]['handler'] ?? null;
    }

    /** 未声明开流权限的操作键只供服务端短期访问，不开放 SSE 入口。 */
    public function streamPermission(string $operationKey): ?string
    {
        return $this->streamPermissions[$operationKey] ?? null;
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
