<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Contract\Build;

/** 构建、发布与启动共用的装配验证口径。 */
final class AssemblyVerification
{
    /**
     * @param list<string>|null $expectedPlugins 权威安装状态给出的受管插件集合
     * @param array<string, string>|null $hostFileContents 已冻结或待激活的宿主文件字节（server 相对路径或绝对路径 => 字节）
     */
    public function __construct(
        public readonly ?string $trustFile = null,
        public readonly ?array $expectedPlugins = null,
        public readonly bool $requireSignature = false,
        public readonly ?string $expectedBuildKind = null,
        public readonly ?int $maxConnections = null,
        public readonly ?string $serverRoot = null,
        public readonly ?int $workerProcesses = null,
        public readonly ?array $hostFileContents = null,
    ) {
    }

    /** @param list<string> $expectedPlugins */
    public static function production(
        string $trustFile,
        array $expectedPlugins,
        string $serverRoot,
        ?int $maxConnections = null,
        ?int $workerProcesses = null,
    ): self {
        return new self(
            trustFile: $trustFile,
            expectedPlugins: $expectedPlugins,
            requireSignature: true,
            expectedBuildKind: 'compiled',
            maxConnections: $maxConnections,
            serverRoot: $serverRoot,
            workerProcesses: $workerProcesses,
        );
    }
}
