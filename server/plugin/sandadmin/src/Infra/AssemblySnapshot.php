<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra;

/**
 * 已校验通过的装配代次文件集合。
 *
 * 只由 AssemblyIntegrityGuard 在验签与摘要核对后构造；配置、启动回调与路由
 * 共用同一实例，不再读指针、清单或扫描目录。
 */
final readonly class AssemblySnapshot
{
    /**
     * @param array<string, string> $files 宿主相对路径 => 绝对路径
     * @param array<string, string|null> $configRoots 配置目录相对路径 => Webman 配置前缀
     * @param list<string> $routeFiles 路由文件绝对路径，按加载顺序
     */
    public function __construct(
        public string $releaseId,
        public string $activeRoot,
        public array $files,
        public array $configRoots,
        public array $routeFiles,
    ) {
    }

    public function hasFile(string $file): bool
    {
        $resolved = realpath($file);

        return is_string($resolved) && in_array(str_replace('\\', '/', $resolved), $this->files, true);
    }

    /**
     * 某配置目录下的已登记配置文件，键为去掉扩展名的相对路径；路由文件不算配置。
     *
     * @return array<string, string>
     */
    public function configFiles(string $configRoot): array
    {
        $files = [];
        foreach ($this->files as $relative => $file) {
            if (
                str_starts_with($relative, $configRoot . '/')
                && str_ends_with($relative, '.php')
                && basename($relative) !== 'route.php'
            ) {
                $files[substr($relative, strlen($configRoot) + 1, -4)] = $file;
            }
        }

        return $files;
    }
}
