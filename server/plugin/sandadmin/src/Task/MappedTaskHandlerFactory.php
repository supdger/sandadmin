<?php

declare(strict_types=1);

/**
 * Copyright (c) 2026 青岛沙盒创意网络科技有限公司
 * SPDX-License-Identifier: MIT
 */

namespace Sandadmin\Task;

/**
 * 按字面量映射表分发处理器。处理器定义只来自代码内的静态清单，
 * 不从数据库读取可执行目标。
 */
final class MappedTaskHandlerFactory implements TaskHandlerFactory, PluginTaskBindingProvider
{
    /**
     * @param array<string, TaskHandler> $handlers
     */
    /** @var array<string, string> */
    private readonly array $pluginBindings;

    /**
     * @param array<string, TaskHandler> $handlers
     * @param array<string, string> $pluginBindings 插件任务类型 => 宿主登记插件主体
     */
    public function __construct(private readonly array $handlers, array $pluginBindings = [])
    {
        foreach ($handlers as $type => $handler) {
            if (preg_match('/^[a-z][a-z0-9_.]{0,63}$/', (string) $type) !== 1) {
                throw new InvalidTaskException('任务类型标识不正确');
            }
        }
        foreach ($pluginBindings as $type => $pluginCode) {
            if (!isset($handlers[$type]) || !$handlers[$type] instanceof PluginTaskHandler) {
                throw new InvalidTaskException('plugin task owner binding must point to a plugin task handler');
            }
            if (preg_match('/^[a-z0-9][a-z0-9_-]{0,63}$/', $pluginCode) !== 1) {
                throw new InvalidTaskException('invalid plugin task owner identifier');
            }
        }
        $this->pluginBindings = $pluginBindings;
    }

    public function pluginCodeForType(string $type): ?string
    {
        return $this->pluginBindings[$type] ?? null;
    }

    /** @return array<string, string> 任务类型 => 宿主登记插件主体 */
    public function pluginBindings(): array
    {
        return $this->pluginBindings;
    }

    /** @return list<string> 归属宿主的任务类型；缺归属绑定的插件处理器不算在内 */
    public function hostTypes(): array
    {
        $types = [];
        foreach ($this->handlers as $type => $handler) {
            if (!$handler instanceof PluginTaskHandler) {
                $types[] = (string) $type;
            }
        }

        return $types;
    }

    public function forType(string $type): TaskHandler
    {
        if (!array_key_exists($type, $this->handlers)) {
            throw new UnknownTaskTypeException($type);
        }

        return $this->handlers[$type];
    }
}
