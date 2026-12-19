<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

// SandAI 扩展清单：宿主自身不登记插件扩展。业务插件在自己的插件配置里声明
// ['extensions' => [static fn () => new 实现 Sandadmin\Domain\Ai\AiExtension 的类()]]，由 AiExtensionCatalog 收集。
return [
    'extensions' => [],
];
