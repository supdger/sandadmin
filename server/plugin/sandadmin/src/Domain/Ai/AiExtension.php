<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Ai;

/**
 * 业务插件接入 SandAI 的唯一入口。实现类必须无参可构造、无副作用，register() 只登记
 * 工具、Agent 与检索引擎，不做 I/O；宿主每次装配 AI 模块都会重新调用，故不得缓存请求态。
 *
 * 声明方式（Webman 插件配置，二选一；每项是实例或返回实例的无参闭包，不收类名字符串）：
 *   server/plugin/<插件>/config/ai.php            return ['extensions' => [static fn () => new DemoAiExtension()]];
 *   server/config/plugin/<vendor>/<插件>/ai.php   return ['extensions' => [new DemoAiExtension()]];
 */
interface AiExtension
{
    /** 插件标识，小写蛇形；工具名、权限码域、Agent 标识都必须以它开头。 */
    public function pluginCode(): string;

    public function register(AiExtensionRegistrar $registrar): void;
}
