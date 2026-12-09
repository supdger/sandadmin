<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Plugin\Ecosystem;

/**
 * sand-plugin.json 解析后的强类型清单。它只表达声明，不执行插件代码；
 * 所有集合在构造前完成去重与排序/保序规则，兼容与依赖解析只读这里。
 */
final readonly class SandPluginManifest
{
    /**
     * @param list<string> $scopes
     * @param list<string> $readPaths
     * @param list<string> $writePaths
     * @param array<string, string> $requires
     * @param list<string> $extensions
     * @param list<string> $databases
     * @param array<string, string> $hooks
     */
    public function __construct(
        public int $schemaVersion,
        public string $app,
        public string $version,
        public string $license,
        public array $scopes,
        public array $readPaths,
        public array $writePaths,
        public array $requires,
        public string $kernelConstraint,
        public string $phpConstraint,
        public array $extensions,
        public array $databases,
        public array $hooks,
    ) {
    }

    public function permissionDomain(): string
    {
        return str_replace('-', '_', $this->app);
    }
}
