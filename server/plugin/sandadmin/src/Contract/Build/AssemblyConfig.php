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
     * @param string $pluginSetMode host_baseline 为干净宿主发行基线；instance 为实例账本重编装配
     * @param array<string, mixed>|null $runtimeBackup 本代次运行期产物快照；随清单签名保护，供回退恢复
     * @param array<string, string>|null $hostFileOverrides 候选构建期尚未落盘的宿主文件字节（server 相对路径 => 字节）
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
        public readonly ?string $signingCommand = null,
        public readonly string $pluginSetMode = 'instance',
        public readonly ?array $runtimeBackup = null,
        public readonly ?array $hostFileOverrides = null,
    ) {
        if (!in_array($this->buildKind, ['development', 'compiled'], true)) {
            throw new \RuntimeException('装配构建形态只能是 development 或 compiled');
        }
        if (!in_array($this->pluginSetMode, ['host_baseline', 'instance'], true)) {
            throw new \RuntimeException('装配插件集合形态只能是 host_baseline 或 instance');
        }
        if ($this->pluginSetMode === 'host_baseline' && $this->managedPlugins !== []) {
            throw new \RuntimeException('干净宿主发行基线必须是零插件装配');
        }
        if ($this->signingKey !== null && $this->signingCommand !== null) {
            throw new \RuntimeException('装配签名私钥与外部签名命令只能二选一');
        }
        $hasSigner = $this->signingKey !== null || $this->signingCommand !== null;
        if ($hasSigner !== ($this->signingKeyId !== null)) {
            throw new \RuntimeException('装配签名接口与 key id 必须同时提供');
        }
    }

    /** 生成合法的代次标识；已显式指定时校验格式并返回。 */
    public function resolveReleaseId(): string
    {
        if ($this->releaseId !== '') {
            if (!AssemblyPublisher::validReleaseId($this->releaseId)) {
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
            requireSignature: $this->buildKind === 'compiled' || $this->signingKey !== null || $this->signingCommand !== null,
            expectedBuildKind: $this->buildKind,
            maxConnections: $this->maxConnections,
            serverRoot: $serverRoot,
            workerProcesses: $this->workerProcesses,
            hostFileContents: $this->hostFileOverrides,
        );
    }
}
