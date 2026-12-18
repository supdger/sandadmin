<?php

declare(strict_types=1);

namespace Sandadmin\Bootstrap;

/** 守护进程会关闭 STDERR；启动守卫写诊断前先确认流仍可用。 */
final class Stderr
{
    public static function write(string $message): void
    {
        if (!defined('STDERR') || !is_resource(STDERR)) {
            return;
        }
        fwrite(STDERR, $message);
    }
}
