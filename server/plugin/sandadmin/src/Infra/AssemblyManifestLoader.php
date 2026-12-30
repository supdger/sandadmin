<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra;

use Sandadmin\Contract\AssemblyRuntime;
use Sandadmin\Contract\Build\AssemblyPublisher;
use Sandadmin\Contract\Build\AssemblyVerification;
use Sandadmin\Contract\GeneratedIntegrity;

/**
 * 当前进程或默认激活指针指向的装配清单读取器。
 * 编译制品必须验签；开发构建没有激活装配时返回 null，不伪造空实例装配。
 */
final class AssemblyManifestLoader
{
    /** @return array<string, mixed>|null */
    public static function active(string $serverRoot): ?array
    {
        $runtime = AssemblyRuntime::current();
        if ($runtime !== null) {
            return $runtime->manifest;
        }
        $defaultRoot = AssemblyPublisher::defaultRoot($serverRoot);
        $pointerFile = AssemblyPublisher::pointerFile($defaultRoot);
        if (!is_file($pointerFile)) {
            return null;
        }
        $compiled = BuildKind::compiledForHost($serverRoot);
        $trustFile = $compiled ? rtrim($serverRoot, '/') . '/plugin/sandadmin/config/package-trust-root.json' : null;

        return GeneratedIntegrity::assertAssembly(
            $pointerFile,
            new AssemblyVerification(
                trustFile: ($trustFile !== null && is_file($trustFile)) ? $trustFile : null,
                requireSignature: $compiled,
                expectedBuildKind: $compiled ? 'compiled' : null,
            ),
        );
    }
}
