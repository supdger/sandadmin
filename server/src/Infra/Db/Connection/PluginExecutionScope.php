<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Db\Connection;

use Sandadmin\Module\Package\PluginRegistry;

/**
 * 内核插件执行边界：唯一有权签发与吊销 PluginConnectionIdentity 的内核入口。
 * 插件代码只接收回调注入的身份对象，无法自行传入插件名或注册表伪造身份。
 */
final class PluginExecutionScope
{
    /** @var \SplObjectStorage<PluginExecutionGrant, true> */
    private readonly \SplObjectStorage $activeGrants;

    public function __construct(private readonly PluginRegistry $registry)
    {
        $this->activeGrants = new \SplObjectStorage();
    }

    /**
     * 在受控边界内执行插件回调：入口校验已安装状态并签发身份，退出无论正常或异常均立即吊销。
     *
     * @template T
     * @param callable(PluginConnectionIdentity): T $callback
     * @return T
     */
    public function execute(string $pluginCode, callable $callback): mixed
    {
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
            $identity = PluginConnectionIdentity::issueFromKernel($pluginCode, $this->registry, $state, $this, $grant);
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
}
