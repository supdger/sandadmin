<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Contract\Build;

use Sandadmin\Contract\KernelApi\KernelApiVersion;

/**
 * 不可变 assembly 构建配置。
 * 受管插件集合显式传入，构建期绝不靠扫描目录兜底猜测。
 */
final class AssemblyConfig
{
    /**
     * @param list<string> $managedPlugins 受管插件 app 集合（空数组表示纯核心零插件）
     * @param array<string, string> $pluginVersions 可选插件版本覆盖（app => version）
     * @param ?int $maxConnections 数据库总连接容量；与 workerProcesses 一起按多进程核对
     */
    public function __construct(
        public readonly string $releaseId = '',
        public readonly array $managedPlugins = [],
        public readonly string $kernelVersion = '1.0.0',
        public readonly string $kernelApiVersion = KernelApiVersion::CURRENT,
        public readonly string $buildKind = 'development',
        public readonly array $pluginVersions = [],
        public readonly ?int $maxConnections = null,
        public readonly ?int $workerProcesses = null,
        public readonly ?string $signingKey = null,
        public readonly ?string $signingKeyId = null,
        public readonly ?string $trustFile = null,
    ) {
        if (!in_array($this->buildKind, ['development', 'compiled'], true)) {
            throw new \RuntimeException('装配构建形态只能是 development 或 compiled');
        }
        if (($this->signingKey === null) !== ($this->signingKeyId === null)) {
            throw new \RuntimeException('装配签名私钥与 key id 必须同时提供');
        }
    }

    /** 生成合法的代次标识；已显式指定时校验格式并返回。 */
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

    /** 构建后自检和发布共用的验证口径。 */
    public function verification(string $serverRoot): AssemblyVerification
    {
        return new AssemblyVerification(
            trustFile: $this->trustFile,
            expectedPlugins: $this->managedPlugins,
            requireSignature: $this->buildKind === 'compiled' || $this->signingKey !== null,
            expectedBuildKind: $this->buildKind,
            maxConnections: $this->maxConnections,
            serverRoot: $serverRoot,
            workerProcesses: $this->workerProcesses,
        );
    }
}
