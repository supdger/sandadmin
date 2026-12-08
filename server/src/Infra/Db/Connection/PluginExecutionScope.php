<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Db\Connection;

use Sandadmin\Application\File\FileRuntime;
use Sandadmin\Http\BizKernel;
use Sandadmin\Module\Package\PluginRegistry;
use Sandadmin\Task\TaskExecutor;
use Sandadmin\Task\TaskRuntime;

/**
 * 宿主受信任插件执行边界：唯一有权签发与吊销 PluginConnectionIdentity 的内核对象。
 * 禁止外部直接实例化或自行签发，只允许由宿主 HTTP/任务/文件调度内核经绑定后的连接注册表调用。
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

    private function __construct(private readonly PluginRegistry $registry)
    {
        $this->activeGrants = new \SplObjectStorage();
    }

    /**
     * @internal 仅供宿主受信任调度内核与 ConnectionRegistry 装配绑定。
     */
    public static function bindForHostScheduler(PluginRegistry $registry): self
    {
        self::assertTrustedCaller();

        return new self($registry);
    }

    /**
     * 在宿主受控边界内执行插件回调：入口校验已安装状态并签发身份，退出无论正常或异常均立即吊销。
     *
     * @template T
     * @param callable(PluginConnectionIdentity): T $callback
     * @return T
     */
    public function dispatch(string $pluginCode, PluginExecutionEntrypoint $entrypoint, callable $callback): mixed
    {
        self::assertTrustedCaller();
        if (preg_match('/^[a-z][a-z0-9\-]{0,63}$/', $pluginCode) !== 1) {
            throw new ConnectionAccessException("插件标识 {$pluginCode} 非法");
        }
        if ($this->registry->installedVersion($pluginCode) === null) {
            throw new ConnectionAccessException("插件 {$pluginCode} 未处于内核已安装状态，不能签发连接身份");
        }
        $state = new PluginIdentityState();
        $grant = new PluginExecutionGrant();
        $this->activeGrants->attach($grant, true);
        try {
            $identity = PluginConnectionIdentity::issueFromKernel($pluginCode, $entrypoint, $this->registry, $state, $this, $grant);
            $closure = $callback instanceof \Closure ? $callback : \Closure::fromCallable($callback);

            return $closure->__invoke($identity);
        } finally {
            $state->revoke();
            $this->activeGrants->detach($grant);
        }
    }

    /** 只认本执行域当前登记的对象实例；插件拿不到令牌，外部新建同名类实例也不能通过。 */
    public function isActiveGrant(PluginExecutionGrant $grant): bool
    {
        return $this->activeGrants->contains($grant);
    }

    public function usesRegistry(PluginRegistry $registry): bool
    {
        return $this->registry === $registry;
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
