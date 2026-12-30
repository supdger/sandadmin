<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Package;

use Sandadmin\Infra\BuildKind;
use Sandadmin\Module\Setup\SetupLayout;

/**
 * 信任来源装配：发行信任根必读，开发测试钥只在 development 构建并入，
 * 部署方白名单缺失时按空集合、损坏时 fail-closed。
 */
final class PackageTrustStore
{
    public function __construct(
        private readonly string $rootFile,
        private readonly ?string $testFile,
        private readonly string $whitelistFile,
        private readonly string $buildManifest,
    ) {
    }

    public static function forRepo(string $repoRoot, string $buildManifest): self
    {
        return new self(
            $repoRoot . '/server/plugin/sandadmin/config/package-trust-root.json',
            $repoRoot . '/server/plugin/sandadmin/config/package-trust-test-keys.json',
            SetupLayout::fromServerRoot($repoRoot . '/server')->runtimePath('package-trust/whitelist.json'),
            $buildManifest,
        );
    }

    public function load(): PackageTrustSet
    {
        $trusted = PackageTrustFile::load($this->rootFile, PackageTrustKey::SOURCE_OFFICIAL, false);
        if ($this->testFile !== null && BuildKind::isDevelopmentForFile($this->buildManifest)) {
            $trusted = $trusted->merge(PackageTrustFile::load($this->testFile, PackageTrustKey::SOURCE_TEST, false));
        }

        return $trusted->merge(PackageTrustFile::load($this->whitelistFile, PackageTrustKey::SOURCE_WHITELIST, true));
    }

    public function whitelistPath(): string
    {
        return $this->whitelistFile;
    }
}
