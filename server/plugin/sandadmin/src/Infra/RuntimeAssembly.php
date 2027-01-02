<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra;

use Sandadmin\Contract\HostGeneration;

/** 本进程正在使用的装配代次标识与摘要；前端据此判断页面是否落后于后端。 */
final readonly class RuntimeAssembly
{
    public function __construct(
        public string $releaseId,
        public string $sha256,
    ) {
    }

    /** 依次取签名装配、已固定的契约代次；都没有时用内核版本与路由表内容标识宿主。 */
    public static function current(KernelPaths $paths): self
    {
        $snapshot = AssemblyConfig::snapshot();
        if ($snapshot !== null) {
            return new self($snapshot->releaseId, self::digest($snapshot->activeRoot . '/assembly-manifest.json'));
        }
        $generation = HostGeneration::pinned();
        if ($generation !== null) {
            return new self($generation->releaseId, self::digest($generation->manifestFile()));
        }
        $sha256 = hash('sha256', $paths->kernelVersion() . "\n" . self::digest($paths->kernelConfigDir('route.generated.php')));

        return new self('host-' . substr($sha256, 0, 32), $sha256);
    }

    private static function digest(string $file): string
    {
        $sha256 = is_file($file) ? hash_file('sha256', $file) : false;
        if ($sha256 === false) {
            throw new \RuntimeException('assembly file unreadable: ' . $file);
        }

        return $sha256;
    }
}
