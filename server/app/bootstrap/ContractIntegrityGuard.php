<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace app\bootstrap;

use RuntimeException;
use Sandadmin\Contract\GeneratedIntegrity;
use Sandadmin\Domain\Security\Redactor;
use Sandadmin\Infra\Cli\CliOutput;
use Webman\Bootstrap;

/**
 * 契约产物启动守卫：worker 起之前校验生成物与契约源一致，
 * 不一致直接拒启（fail-closed）。排在 ProductionDebugGuard 之后。
 */
final class ContractIntegrityGuard implements Bootstrap
{
    public static function start(mixed $worker): void
    {
        try {
            GeneratedIntegrity::assert(base_path());
        } catch (RuntimeException $error) {
            // bootstrap 异常会让进程退出；重抛新异常，切断原异常对象的 previous 链与调用细节。
            $redactor = Redactor::standard();
            $message = $redactor->redactText($error->getMessage());
            (new CliOutput($redactor))->error('[contract] ' . $message);
            throw new RuntimeException($message, $error->getCode());
        }
    }
}
