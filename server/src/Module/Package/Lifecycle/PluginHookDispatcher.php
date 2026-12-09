<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Package\Lifecycle;

use Sandadmin\Application\Error\ErrorText;
use Sandadmin\Domain\Plugin\Ecosystem\SandPluginManifestValidator;
use Sandadmin\Domain\Plugin\Lifecycle\PluginHookFailure;
use Sandadmin\Domain\Plugin\Lifecycle\PluginHookReport;
use Sandadmin\Domain\Plugin\Lifecycle\PluginLifecycleEvent;
use Sandadmin\Domain\Plugin\Lifecycle\PluginLifecycleHook;

/**
 * 组织隔离、异常隔离的钩子分发器。每个钩子都在独立 try/catch 中执行：
 * 一个插件钩子的异常只进失败报告，不影响同组织其他钩子，更不会抛回
 * Workerman 常驻进程；purge* 释放注册引用，避免卸载后钩子悬挂在内存里。
 */
final class PluginHookDispatcher
{
    /** @var array<string, array<string, list<PluginLifecycleHook>>> */
    private array $hooks = [];

    public function register(string $orgKey, string $app, PluginLifecycleHook $hook): void
    {
        $this->assertScope($orgKey, $app);
        if (!isset($this->hooks[$orgKey])) {
            $this->hooks[$orgKey] = [];
        }
        if (!isset($this->hooks[$orgKey][$app])) {
            $this->hooks[$orgKey][$app] = [];
        }
        foreach ($this->hooks[$orgKey][$app] as $registered) {
            if ($registered === $hook) {
                return;
            }
        }
        $this->hooks[$orgKey][$app][] = $hook;
    }

    public function dispatch(PluginLifecycleEvent $event): PluginHookReport
    {
        $failures = [];
        foreach ($this->selectHooks($event->orgKey, $event->app) as $hook) {
            try {
                $hook->handle($event);
            } catch (\Throwable $error) {
                $failures[] = new PluginHookFailure($hook::class, $error->getMessage());
            }
        }

        return new PluginHookReport($failures);
    }

    public function rollback(PluginLifecycleEvent $event): PluginHookReport
    {
        $failures = [];
        foreach ($this->selectHooks($event->orgKey, $event->app) as $hook) {
            try {
                $hook->rollback($event);
            } catch (\Throwable $error) {
                $failures[] = new PluginHookFailure($hook::class, $error->getMessage());
            }
        }

        return new PluginHookReport($failures);
    }

    public function purgePlugin(string $orgKey, string $app): void
    {
        unset($this->hooks[$orgKey][$app]);
        if (($this->hooks[$orgKey] ?? []) === []) {
            unset($this->hooks[$orgKey]);
        }
    }

    public function purgeOrg(string $orgKey): void
    {
        unset($this->hooks[$orgKey]);
    }

    /** @return list<PluginLifecycleHook> */
    private function selectHooks(string $orgKey, string $app): array
    {
        return $this->hooks[$orgKey][$app] ?? [];
    }

    private function assertScope(string $orgKey, string $app): void
    {
        if (preg_match('/^[a-z0-9][a-z0-9_-]{0,63}$/', $orgKey) !== 1) {
            throw new \InvalidArgumentException(ErrorText::detail('org_scope_key_invalid_prefix') . $orgKey);
        }
        if (!SandPluginManifestValidator::validApp($app)) {
            throw new \InvalidArgumentException(ErrorText::detail('plugin_key_invalid_prefix') . $app);
        }
    }
}
