<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Bootstrap;

use RuntimeException;
use Sandadmin\Contract\GeneratedIntegrity;
use Webman\Bootstrap;

/**
 * 契约产物与不可变 assembly 启动守卫：
 * worker 起之前校验生成物与契约源一致，并在装配指针存在或强制开启时校验全量产物摘要；
 * 任一成员缺失或摘要异常直接拒启（fail-closed）。排在 ProductionDebugGuard 之后。
 */
final class ContractIntegrityGuard implements Bootstrap
{
    public static function start(mixed $worker): void
    {
        try {
            $serverRoot = base_path();
            $pointerEnv = getenv('SAND_ASSEMBLY_POINTER');
            $requireEnv = getenv('SAND_ASSEMBLY_REQUIRED');
            $secretEnv = getenv('SAND_ASSEMBLY_SIGNING_SECRET');
            $signingSecret = is_string($secretEnv) && $secretEnv !== '' ? $secretEnv : null;

            if (is_string($pointerEnv) && $pointerEnv !== '') {
                GeneratedIntegrity::assertAssembly($pointerEnv, $signingSecret, null, $signingSecret !== null);
            } elseif ($requireEnv === '1' || $requireEnv === 'true') {
                $defaultPointer = $serverRoot . '/config/plugin/sandadmin/assembly.php';
                GeneratedIntegrity::assertAssembly($defaultPointer, $signingSecret, null, $signingSecret !== null);
            }

            GeneratedIntegrity::assert($serverRoot);
        } catch (RuntimeException $error) {
            // bootstrap 异常会让进程退出；先把原因打到 stderr 再抛
            Stderr::write('[contract] ' . $error->getMessage() . PHP_EOL);
            throw $error;
        }
    }
}
