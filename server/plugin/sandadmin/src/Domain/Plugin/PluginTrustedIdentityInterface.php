<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Plugin;

/**
 * controlled_service 可信调用身份。实现必须由内核执行域签发；
 * 服务实现仍会把对象收窄到内核连接身份并复核当前执行有效，防止插件自造实现冒用。
 */
interface PluginTrustedIdentityInterface
{
    public function code(): string;

    public function actorId(): string;

    public function orgId(): int;

    public function authzVersion(): int;

    public function requestId(): string;
}
