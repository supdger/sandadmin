<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Plugin\Ecosystem;

use Sandadmin\Contract\KernelApi\KernelApiVersion;

/**
 * 宿主兼容矩阵：kernel_api、PHP 版本、已加载扩展与目标数据库。
 * 构造参数全部显式注入，测试可固定环境；current() 只是读取当前进程事实。
 */
final readonly class CompatibilityMatrix
{
    public string $kernelVersion;
    public string $phpVersion;
    /** @var list<string> */
    public array $extensions;
    public string $database;

    /** @param list<string> $extensions */
    public function __construct(
        string $kernelVersion,
        string $phpVersion,
        array $extensions,
        string $database,
    ) {
        if (!KernelApiVersion::isSemver($kernelVersion)) {
            throw new \InvalidArgumentException('宿主 kernel_api 版本非法：' . $kernelVersion);
        }
        $phpVersion = self::normalizePhpVersion($phpVersion);
        if (!KernelApiVersion::isSemver($phpVersion)) {
            throw new \InvalidArgumentException('PHP 版本必须是 x.y.z 形态：' . $phpVersion);
        }
        if (!in_array($database, ['pgsql', 'mysql'], true)) {
            throw new \InvalidArgumentException('目标数据库必须是 pgsql 或 mysql：' . $database);
        }
        $this->kernelVersion = $kernelVersion;
        $this->phpVersion = $phpVersion;
        $this->extensions = $extensions;
        $this->database = $database;
    }

    /** @param list<string>|null $extensions */
    public static function current(string $database = 'pgsql', ?array $extensions = null): self
    {
        $loaded = $extensions ?? get_loaded_extensions();
        $normalized = [];
        foreach ($loaded as $extension) {
            $normalized[] = strtolower($extension);
        }

        return new self(KernelApiVersion::CURRENT, PHP_VERSION, $normalized, $database);
    }

    /** 发行版常在 x.y.z 后追加 -/+ 打包后缀；它不是 PHP 语义化预释放号。 */
    private static function normalizePhpVersion(string $version): string
    {
        if (preg_match('/^(\\d+\\.\\d+\\.\\d+)(?:[+-].*)?$/', $version, $match) === 1) {
            return $match[1];
        }

        return $version;
    }

    /** @return list<string> */
    public function check(SandPluginManifest $manifest): array
    {
        $problems = [];
        if (!SemverConstraint::parse($manifest->kernelConstraint)->satisfies($this->kernelVersion)) {
            $problems[] = '插件 ' . $manifest->app . ' 要求 kernel_api ' . $manifest->kernelConstraint
                . '，当前宿主 ' . $this->kernelVersion;
        }
        if (!SemverConstraint::parse($manifest->phpConstraint)->satisfies($this->phpVersion)) {
            $problems[] = '插件 ' . $manifest->app . ' 要求 PHP ' . $manifest->phpConstraint
                . '，当前 PHP ' . $this->phpVersion;
        }
        $loaded = [];
        foreach ($this->extensions as $extension) {
            $loaded[strtolower($extension)] = true;
        }
        foreach ($manifest->extensions as $extension) {
            if (!isset($loaded[strtolower($extension)])) {
                $problems[] = '插件 ' . $manifest->app . ' 需要 PHP 扩展 ' . $extension;
            }
        }
        if (!in_array($this->database, $manifest->databases, true)) {
            $problems[] = '插件 ' . $manifest->app . ' 不支持目标数据库 ' . $this->database;
        }

        return $problems;
    }
}
