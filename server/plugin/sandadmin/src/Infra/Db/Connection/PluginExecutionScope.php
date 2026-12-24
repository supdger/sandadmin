<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Db\Connection;

use Sandadmin\Application\File\FileRuntime;
use Sandadmin\Application\Plugin\PluginExecutionCatalog;
use Sandadmin\Contract\Generated\PluginHttpInvoker;
use Sandadmin\Http\BizKernel;
use Sandadmin\Module\Package\PluginRegistry;
use Sandadmin\Task\PluginTaskBindingProvider;
use Sandadmin\Task\PluginTaskHandler;
use Sandadmin\Task\TaskExecutor;
use Sandadmin\Task\TaskHandlerFactory;
use Sandadmin\Task\TaskProgress;
use Sandadmin\Task\TaskRun;
use Sandadmin\Task\TaskRuntime;
use Webman\Http\Request;
use Webman\Http\Response;
use Webman\Route\Route;

/**
 * 宿主受信任插件执行边界：唯一有权签发与吊销 PluginConnectionIdentity 的内核对象。
 * 不提供任何接受回调或可执行输入的通用签发方法；只有 HTTP/文件/任务三个类型化入口，
 * 每个入口只接受登记数据（路由键/用途键/任务类型），在方法内部按宿主冻结装配反查
 * 受信任处理器并完成「签发-调用登记处理器-吊销」的原子序列。进程内代码即使拿到
 * 本对象，也只能触发宿主已登记的处理器，无法让任意回调或未登记控制器获得连接身份。
 */
final class PluginExecutionScope
{
    /** @var list<class-string> */
    private const TRUSTED_SCHEDULERS = [
        BizKernel::class,
        TaskRuntime::class,
        TaskExecutor::class,
        FileRuntime::class,
        ConnectionRegistry::class,
    ];

    /** @var \SplObjectStorage<PluginExecutionGrant, true> */
    private readonly \SplObjectStorage $activeGrants;

    private function __construct(
        private readonly PluginRegistry $plugins,
        private readonly ConnectionRegistry $connections,
    ) {
        $this->activeGrants = new \SplObjectStorage();
    }

    /**
     * @internal 仅供宿主受信任调度内核与 ConnectionRegistry 装配绑定。
     */
    public static function bindForHostScheduler(PluginRegistry $plugins, ConnectionRegistry $connections): self
    {
        self::assertTrustedCaller();

        return new self($plugins, $connections);
    }

    /**
     * HTTP 入口：method+path+handler 是宿主生成路由表的登记数据。处理器反查、存在性核验、
     * 实例化与调用全部在内部按冻结登记表完成；未登记路由当场拒绝，攻击者无法借本入口
     * 让未登记控制器或任意回调获得连接身份。
     */
    public function dispatchHttp(string $method, string $path, string $handlerKey, Request $request): Response
    {
        self::assertEntrypointCaller([BizKernel::class]);
        $catalog = $this->connections->executionCatalog() ?? PluginExecutionCatalog::empty();
        $pluginCode = $catalog->pluginForHttp($method, $path, $handlerKey);
        if ($pluginCode === null) {
            throw new ConnectionAccessException('插件 HTTP 路由未在宿主注册主体绑定，禁止进入执行上下文');
        }
        $parts = explode('::', $handlerKey, 2);
        if (count($parts) !== 2) {
            throw new ConnectionAccessException('插件 HTTP 登记处理器键形状非法');
        }
        [$class, $action] = $parts;
        if (!class_exists($class) || !method_exists($class, $action)) {
            throw new ConnectionAccessException('插件 HTTP 登记处理器不可解析');
        }
        $this->assertExecutable($pluginCode);

        // 签发-调用-吊销必须内联在同一方法体：任何可拆分出去的签发辅助方法都会成为
        // 进程内攻击者经 Closure::bind 复用的独立能力，只有原子序列不构成可复用口径。
        $state = new PluginIdentityState();
        $grant = new PluginExecutionGrant();
        $this->activeGrants->attach($grant, true);
        try {
            $identity = PluginConnectionIdentity::issueFromKernel(
                $pluginCode,
                PluginExecutionEntrypoint::Http,
                $this->plugins,
                $state,
                $this,
                $grant,
            );

            $invoker = $catalog->httpInvoker($method, $path, $handlerKey) ?? new PluginHttpInvoker();

            return $invoker->invoke($handlerKey, $request, $identity, $this->connections, self::routeParams($request));
        } finally {
            $state->revoke();
            $this->activeGrants->detach($grant);
        }
    }

    /**
     * 文件入口：只接受用途键，受信任回调一律取冻结登记表内的宿主登记版本，
     * 调用方传入什么回调在这里没有任何影响。
     */
    public function dispatchFileUsage(string $usageKey): mixed
    {
        self::assertEntrypointCaller([FileRuntime::class]);
        $catalog = $this->connections->executionCatalog() ?? PluginExecutionCatalog::empty();
        $pluginCode = $catalog->pluginForFileUsage($usageKey);
        $handler = $catalog->fileUsageHandler($usageKey);
        if ($pluginCode === null || $handler === null) {
            throw new ConnectionAccessException('插件文件用途未在宿主注册主体绑定，禁止进入执行上下文');
        }
        $this->assertExecutable($pluginCode);

        $state = new PluginIdentityState();
        $grant = new PluginExecutionGrant();
        $this->activeGrants->attach($grant, true);
        try {
            $identity = PluginConnectionIdentity::issueFromKernel(
                $pluginCode,
                PluginExecutionEntrypoint::File,
                $this->plugins,
                $state,
                $this,
                $grant,
            );
            $closure = $handler instanceof \Closure ? $handler : \Closure::fromCallable($handler);

            return $closure->__invoke($identity, $this->connections);
        } finally {
            $state->revoke();
            $this->activeGrants->detach($grant);
        }
    }

    /**
     * 任务入口：只接受任务类型与运行上下文，处理器与插件主体绑定一律取宿主冻结装配的
     * 任务工厂；调用方无法传入或替换处理器，身份只会注入冻结装配解析出的登记处理器。
     *
     * @return array<string, mixed>|null
     */
    public function dispatchTask(string $type, TaskRun $task, TaskProgress $progress): ?array
    {
        self::assertEntrypointCaller([TaskExecutor::class]);
        $factory = $this->connections->taskHandlerFactory();
        if (!$factory instanceof TaskHandlerFactory) {
            throw new ConnectionAccessException('宿主任务处理器装配尚未冻结，不能签发插件连接身份');
        }
        $handler = $factory->forType($type);
        if (!$handler instanceof PluginTaskHandler) {
            throw new ConnectionAccessException('当前任务类型不是宿主登记的插件任务处理器');
        }
        $pluginCode = $factory instanceof PluginTaskBindingProvider ? $factory->pluginCodeForType($type) : null;
        if (!is_string($pluginCode) || $pluginCode === '') {
            throw new ConnectionAccessException('插件任务类型未在宿主任务定义中绑定插件主体');
        }
        $this->assertExecutable($pluginCode);

        $state = new PluginIdentityState();
        $grant = new PluginExecutionGrant();
        $this->activeGrants->attach($grant, true);
        try {
            $identity = PluginConnectionIdentity::issueFromKernel(
                $pluginCode,
                PluginExecutionEntrypoint::Task,
                $this->plugins,
                $state,
                $this,
                $grant,
            );

            return $handler->handleForPlugin($task, $progress, $identity);
        } finally {
            $state->revoke();
            $this->activeGrants->detach($grant);
        }
    }

    /** @return list<mixed> */
    private static function routeParams(Request $request): array
    {
        // webman 的 route 属性文档漏标 null：手工构造或绕过管线时它确实尚未赋值。
        $properties = get_object_vars($request);
        $route = $properties['route'] ?? null;
        if (!$route instanceof Route) {
            return [];
        }
        $params = $route->param();

        return is_array($params) ? array_values($params) : [];
    }

    /** 只认本执行域当前登记的对象实例；插件拿不到令牌，外部新建同名类实例也不能通过。 */
    public function isActiveGrant(PluginExecutionGrant $grant): bool
    {
        return $this->activeGrants->contains($grant);
    }

    public function usesRegistry(PluginRegistry $registry): bool
    {
        return $this->plugins === $registry;
    }

    public function installedVersion(string $pluginCode): ?string
    {
        return $this->plugins->installedVersion($pluginCode);
    }

    public function isExecutable(string $pluginCode): bool
    {
        return $this->plugins->isExecutable($pluginCode);
    }

    private function assertExecutable(string $pluginCode): void
    {
        if (preg_match('/^[a-z][a-z0-9\-]{0,63}$/', $pluginCode) !== 1) {
            throw new ConnectionAccessException("插件标识 {$pluginCode} 非法");
        }
        if ($this->plugins->enabledVersion($pluginCode) === null) {
            throw new ConnectionAccessException("插件 {$pluginCode} 未处于 enabled 状态，不能签发连接身份");
        }
    }

    /**
     * 类型化入口的第二道纵深：只许宿主对应调度内核驱动。主防线是类型化输入槽加
     * 启动期冻结——本检查可被 Closure::bind 伪造调用栈绕过，但伪造者依然只能
     * 触发冻结装配内已登记的处理器；普通「偷到执行域直接调用」在此当场拒绝。
     *
     * @param list<class-string> $trusted
     */
    private static function assertEntrypointCaller(array $trusted): void
    {
        $trace = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 3);
        $caller = $trace[2]['class'] ?? null;
        if (!is_string($caller) || !in_array($caller, $trusted, true)) {
            throw new ConnectionAccessException('禁止绕过宿主受信任调度内核直接进入插件执行域');
        }
    }

    private static function assertTrustedCaller(): void
    {
        $trace = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 3);
        $caller = $trace[2]['class'] ?? null;
        if (!is_string($caller) || !in_array($caller, self::TRUSTED_SCHEDULERS, true)) {
            throw new ConnectionAccessException('禁止绕过宿主受信任调度内核签发插件连接身份');
        }
    }
}
