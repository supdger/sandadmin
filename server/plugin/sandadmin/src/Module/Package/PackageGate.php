<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Package;

use Sandadmin\Infra\BuildKind;

/**
 * 网页安装开关。生产等于编译制品，构建形态只委托 BuildKind 判定；
 * SAND_PACKAGE_OPS 只是未编译开发构建里的网页申请通道开关。
 */
final class PackageGate
{
    public const COMPILED_MESSAGE = '这个后台不能在网页上安装或升级插件，要加插件请找负责部署的人。';

    public const UPDATE_COMPILED_MESSAGE = '这个后台不能在网页上升级，要升级请找负责部署的人。';

    public const COMPILED_PLUGIN_MESSAGE = '这个后台不能在网页上安装或升级插件，要加插件请找负责部署的人。';

    public static function production(?string $buildManifest = null): bool
    {
        return self::compiled($buildManifest);
    }

    public static function compiled(?string $buildManifest = null): bool
    {
        if ($buildManifest !== null) {
            return BuildKind::compiledForFile($buildManifest);
        }

        return BuildKind::compiled();
    }

    public static function opsEnabled(?string $buildManifest = null): bool
    {
        if (self::compiled($buildManifest)) {
            return false;
        }

        return getenv('SAND_PACKAGE_OPS') === '1';
    }
}
