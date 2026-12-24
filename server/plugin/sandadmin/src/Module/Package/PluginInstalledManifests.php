<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Package;

/**
 * 已装插件清单事实读取：反向依赖判断必须以磁盘上同一批已装 manifest 为准。
 * 账本说已装但清单缺失、坏 JSON、app 不一致或命名非法，都返回 null，
 * 调用方按关键事实缺失 fail-closed 拒绝，不用空依赖表放行。
 */
final class PluginInstalledManifests
{
    /**
     * @param array<string, string> $installedVersions 账本中的 app => version
     * @return array<string, array<string, string>>|null app => (depApp => range)；null 表示关键事实缺失
     */
    public static function requires(string $pluginDir, array $installedVersions): ?array
    {
        $map = [];
        foreach (array_keys($installedVersions) as $app) {
            if (!PluginNamingGuard::validateApp($app)['ok']) {
                return null;
            }
            $file = $pluginDir . '/' . $app . '/manifest.json';
            if (!is_file($file)) {
                return null;
            }
            $raw = file_get_contents($file);
            if (!is_string($raw)) {
                return null;
            }
            $parsed = PluginPackageManifest::parse($raw);
            if ($parsed['manifest'] === null || $parsed['manifest']->app !== $app) {
                return null;
            }
            $map[$app] = $parsed['manifest']->requires;
        }

        return $map;
    }
}
