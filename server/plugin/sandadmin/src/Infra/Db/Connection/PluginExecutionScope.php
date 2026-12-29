<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Db\Connection;

use Sandadmin\Application\File\FileRuntime;
use Sandadmin\Application\Plugin\PluginExecutionCatalog;
use Sandadmin\Application\Stream\StreamSession;
use Sandadmin\Contract\Generated\PluginHttpInvoker;
use Sandadmin\Domain\Plugin\PluginDisabledException;
use Sandadmin\Domain\Plugin\PluginKernelIdentity;
use Sandadmin\Domain\Plugin\PluginRuntimeStatusInterface;
use Sandadmin\Domain\Tenancy\SingleOrgContext;
use Sandadmin\Domain\Auth\RequestContext;
use Sandadmin\Http\RequestContextStore;
use Sandadmin\Infra\Log\RequestScope;
use Sandadmin\Infra\Stream\StreamAuthzProbe;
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
 * 不提供任何接受外部任意回调的通用签发方法；只有 HTTP/文件/任务与受控流式短期域四个类型化入口，
 * 每个入口都在方法内部按权威运行状态完成「资格核验-签发-执行-吊销」原子序列。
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
        StreamSession::class,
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
     * 权威运行状态判定、实例化与调用全部在内部按冻结登记表完成；停用插件返回 403 PLUGIN_DISABLED。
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
        $stateVersion = $this->assertExecutable($pluginCode);

        $state = new PluginIdentityState();
        $grant = new PluginExecutionGrant();
        $this->activeGrants->attach($grant, true);
        try {
            $kernelIdentity = $this->kernelIdentityForHttp($pluginCode, $stateVersion, $request);
            $identity = PluginConnectionIdentity::issueFromKernel(
                $pluginCode,
                PluginExecutionEntrypoint::Http,
                $this->plugins,
                $state,
                $this,
                $grant,
                $stateVersion,
                $kernelIdentity,
            );

            $invoker = $catalog->httpInvoker($method, $path, $handlerKey) ?? new PluginHttpInvoker();

            return $invoker->invoke($handlerKey, $request, $identity, $this->connections, self::routeParams($request));
        } finally {
            $state->revoke();
            $this->activeGrants->detach($grant);
        }
    }

    /**
     * 文件入口：只接受用途键，受信任回调一律取冻结登记表内的宿主登记版本。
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
        $stateVersion = $this->assertExecutable($pluginCode);

        $state = new PluginIdentityState();
        $grant = new PluginExecutionGrant();
        $this->activeGrants->attach($grant, true);
        try {
            $kernelIdentity = $this->kernelIdentityForSystem($pluginCode, $stateVersion, 'file:' . $usageKey);
            $identity = PluginConnectionIdentity::issueFromKernel(
                $pluginCode,
                PluginExecutionEntrypoint::File,
                $this->plugins,
                $state,
                $this,
                $grant,
                $stateVersion,
                $kernelIdentity,
            );
            $closure = $handler instanceof \Closure ? $handler : \Closure::fromCallable($handler);

            return $closure->__invoke($identity, $this->connections);
        } finally {
            $state->revoke();
            $this->activeGrants->detach($grant);
        }
    }

    /**
     * 任务入口：只接受任务类型与运行上下文，处理器与插件主体绑定一律取宿主冻结装配的任务工厂。
     * 执行前资格核验的 PluginDisabledException 原样外传；处理器内部抛出的同一异常包装成
     * PluginHandlerDisabledException，异常类型不能再被处理器用来伪造「未运行」。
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
        $stateVersion = $this->assertExecutable($pluginCode);

        $state = new PluginIdentityState();
        $grant = new PluginExecutionGrant();
        $this->activeGrants->attach($grant, true);
        try {
            $kernelIdentity = $this->kernelIdentityForSystem($pluginCode, $stateVersion, 'task:' . $type);
            $identity = PluginConnectionIdentity::issueFromKernel(
                $pluginCode,
                PluginExecutionEntrypoint::Task,
                $this->plugins,
                $state,
                $this,
                $grant,
                $stateVersion,
                $kernelIdentity,
            );

            try {
                return $handler->handleForPlugin($task, $progress, $identity);
            } catch (PluginDisabledException $exception) {
                // 处理器已经开始执行：包装成边界证据异常，与上方执行前资格拒绝严格分开。
                throw new PluginHandlerDisabledException($pluginCode, $exception);
            }
        } finally {
            $state->revoke();
            $this->activeGrants->detach($grant);
        }
    }

    /**
     * 受控流式短期数据库访问入口（P0-13）：只接受宿主冻结登记的流式操作键与纯数据负载，
     * 严禁接受任意可执行回调输入槽；在内部反查受信任处理器并重新核验插件执行资格与状态版本，
     * 操作结束立即吊销身份并核对无悬挂事务。
     *
     * @param array<string, mixed> $payload
     */
    public function dispatchStreamOperation(
        string $operationKey,
        PluginKernelIdentity $streamIdentity,
        array $payload = [],
    ): mixed {
        self::assertEntrypointCaller([StreamSession::class]);
        $catalog = $this->connections->executionCatalog() ?? PluginExecutionCatalog::empty();
        $pluginCode = $catalog->pluginForStreamOperation($operationKey);
        $handler = $catalog->streamOperationHandler($operationKey);
        if ($pluginCode === null || $handler === null || $pluginCode !== $streamIdentity->pluginCode) {
            throw new ConnectionAccessException('流式短期操作未在宿主冻结登记表绑定目标插件主体');
        }
        if ($streamIdentity->assemblyReleaseId !== $this->assemblyReleaseId()) {
            throw new PluginDisabledException($pluginCode);
        }
        if ($this->plugins instanceof PluginRuntimeStatusInterface) {
            $authoritative = $this->plugins->runtimeSnapshot($pluginCode);
            if (
                !$authoritative instanceof \Sandadmin\Domain\Plugin\PluginRuntimeSnapshot
                || $authoritative->releaseId === ''
                || $authoritative->releaseId !== $this->assemblyReleaseId()
            ) {
                throw new PluginDisabledException($pluginCode);
            }
        }
        $stateVersion = $this->assertExecutable($pluginCode);
        if ($streamIdentity->pluginStateVersion <= 0 || $stateVersion <= 0 || $stateVersion !== $streamIdentity->pluginStateVersion) {
            throw new PluginDisabledException($pluginCode);
        }

        $state = new PluginIdentityState();
        $grant = new PluginExecutionGrant();
        $this->activeGrants->attach($grant, true);
        $this->connections->beginUse();
        $primaryError = null;
        try {
            $identity = PluginConnectionIdentity::issueFromKernel(
                $pluginCode,
                PluginExecutionEntrypoint::Stream,
                $this->plugins,
                $state,
                $this,
                $grant,
                $stateVersion,
                $streamIdentity,
            );
            $closure = $handler instanceof \Closure ? $handler : \Closure::fromCallable($handler);

            return $closure->__invoke($identity, $this->connections, $payload);
        } catch (\Throwable $error) {
            $primaryError = $error;
            throw $error;
        } finally {
            $state->revoke();
            $this->activeGrants->detach($grant);
            try {
                $this->connections->assertNoTransactions();
            } catch (\Throwable $cleanupError) {
                if (!$primaryError instanceof \Throwable) {
                    throw $cleanupError;
                }
            }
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



    /**
     * 流式周期复核用的权威身份一致性判定：装配代次、状态版本、执行资格必须
     * 同时与本进程冻结装配和主库快照一致；任一证据缺失或异常都按失效处理。
     */
    public function isStreamIdentityCurrent(PluginKernelIdentity $identity): bool
    {
        if ($identity->assemblyReleaseId === '' || $identity->assemblyReleaseId !== $this->assemblyReleaseId()) {
            return false;
        }
        if (!$this->plugins instanceof PluginRuntimeStatusInterface) {
            return false;
        }
        try {
            $snapshot = $this->plugins->runtimeSnapshot($identity->pluginCode);
        } catch (\Throwable) {
            return false;
        }

        return $snapshot instanceof \Sandadmin\Domain\Plugin\PluginRuntimeSnapshot
            && $snapshot->isExecutable()
            && $identity->pluginStateVersion > 0
            && $snapshot->stateVersion === $identity->pluginStateVersion
            && $snapshot->releaseId !== ''
            && $snapshot->releaseId === $identity->assemblyReleaseId
            && $snapshot->releaseId === $this->assemblyReleaseId();
    }

    /** 当前冻结执行装配代次；只从注册表内已验证装配读取，绝不接受调用方输入。 */
    public function assemblyReleaseId(): string
    {
        return ($this->connections->executionCatalog() ?? PluginExecutionCatalog::empty())->releaseId();
    }

    public function usesRegistry(PluginRegistry $registry): bool
    {
        return $this->plugins === $registry;
    }

    /** 宿主权威运行状态服务；只读暴露给流式签发链，缺失时一律 fail-closed。 */
    public function runtimeStatus(): ?PluginRuntimeStatusInterface
    {
        return $this->plugins instanceof PluginRuntimeStatusInterface ? $this->plugins : null;
    }

    /** 宿主权威会话权限探针；插件 SSE 开流不得接收调用方自带探针。 */
    public function streamPermissionProbe(string $sessionId): StreamAuthzProbe
    {
        return new StreamAuthzProbe($this->connections->host(), $sessionId);
    }

    private function kernelIdentityForHttp(string $pluginCode, int $stateVersion, Request $request): PluginKernelIdentity
    {
        $contexts = new RequestContextStore();
        $context = $contexts->get();
        if (!$context instanceof RequestContext) {
            // 正式管线已在 PluginHttpEntry 建立请求上下文。手工/测试装配只有显式日志 request_id 时，
            // 必须沿用同一个编号，不能在这里二次 ensure 生成随机号把观测事件写到另一条请求上。
            $bound = (new RequestScope())->fields()['request_id'] ?? null;
            if (is_string($bound) && $bound !== '') {
                $context = new RequestContext(null, $bound);
                $contexts->set($context);
            } else {
                $context = $contexts->ensure($request);
            }
        }
        $user = $context->user;

        return new PluginKernelIdentity(
            $pluginCode,
            $user instanceof \Sandadmin\Domain\Auth\AuthenticatedUser ? $user->id : 'anonymous',
            SingleOrgContext::DEFAULT_ORG_ID,
            $user instanceof \Sandadmin\Domain\Auth\AuthenticatedUser ? $user->authzVersion : 0,
            $stateVersion,
            $this->assemblyReleaseId(),
            $context->requestId,
            $user instanceof \Sandadmin\Domain\Auth\AuthenticatedUser && $user->sessionId !== null ? (string) $user->sessionId : 'anonymous',
        );
    }

    private function kernelIdentityForSystem(string $pluginCode, int $stateVersion, string $requestId): PluginKernelIdentity
    {
        return new PluginKernelIdentity(
            $pluginCode,
            'system',
            SingleOrgContext::DEFAULT_ORG_ID,
            0,
            $stateVersion,
            $this->assemblyReleaseId(),
            $requestId,
            'system',
        );
    }

    public function installedVersion(string $pluginCode): ?string
    {
        return $this->plugins->installedVersion($pluginCode);
    }

    private function assertExecutable(string $pluginCode): int
    {
        if (preg_match('/^[a-z][a-z0-9\-]{0,63}$/', $pluginCode) !== 1) {
            throw new ConnectionAccessException("插件标识 {$pluginCode} 非法");
        }
        if (!$this->plugins instanceof PluginRuntimeStatusInterface) {
            // 权威运行状态不可证明时一律 fail-closed：installedVersion 级别的旧账本
            // 既没有执行资格语义也没有装配代次，绝不能作为签发依据。
            throw new ConnectionAccessException('宿主插件账本不具备权威运行状态判定，不能签发连接身份');
        }
        $snapshot = $this->plugins->runtimeSnapshot($pluginCode);
        if ($snapshot instanceof \Sandadmin\Domain\Plugin\PluginRuntimeSnapshot && $snapshot->isExecutable()) {
            // 每次签发前都把权威快照与本进程冻结装配代次对齐；缺代次或旧代次不得进入处理器。
            if ($snapshot->releaseId === '' || $snapshot->releaseId !== $this->assemblyReleaseId()) {
                throw new PluginDisabledException($pluginCode);
            }

            return $snapshot->stateVersion;
        }
        if ($snapshot instanceof \Sandadmin\Domain\Plugin\PluginRuntimeSnapshot && $snapshot->isInstalled()) {
            throw new PluginDisabledException($pluginCode);
        }
        throw new ConnectionAccessException("插件 {$pluginCode} 未处于内核可运行状态，不能签发连接身份");
    }

    /**
     * 类型化入口的第二道纵深：只许宿主对应调度内核驱动。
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
