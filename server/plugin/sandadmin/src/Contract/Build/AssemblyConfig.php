<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Contract\Build;

/**
 * 不可变 assembly 构建配置。
 * 受管插件集合显式传入，构建期绝不靠扫描目录兜底猜测。
 */
final class AssemblyConfig
{
    /**
     * @param list<string> $managedPlugins 受管插件 app 集合（空数组表示纯核心零插件）
     * @param array<string, string> $pluginVersions 可选插件版本覆盖（app => version）
     */
    public function __construct(
        public readonly string $releaseId = '',
        public readonly array $managedPlugins = [],
        public readonly string $kernelVersion = '1.0.0',
        public readonly string $kernelApiVersion = '1.0.0',
        public readonly string $buildKind = 'development',
        public readonly array $pluginVersions = [],
        public readonly ?int $maxConnections = null,
        public readonly ?string $signingSecret = null,
    ) {
    }

    /**
     * 生成合法的代次标识；已显式指定时校验格式并返回。
     */
    public function resolveReleaseId(): string
    {
        if ($this->releaseId !== '') {
            if (preg_match('/^[A-Za-z0-9._-]{3,64}$/', $this->releaseId) !== 1) {
                throw new \RuntimeException('装配代次标识格式非法：' . $this->releaseId);
            }

            return $this->releaseId;
        }

        return 'rel_' . gmdate('YmdHis') . '_' . bin2hex(random_bytes(4));
    }
}
