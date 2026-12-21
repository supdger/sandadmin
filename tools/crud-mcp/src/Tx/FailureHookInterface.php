<?php

declare(strict_types=1);

namespace Sandadmin\CrudMcp\Tx;

/**
 * 事务执行故障注入钩子接口（用于测试中途异常与崩溃恢复）。
 */
interface FailureHookInterface
{
    public function beforeWrite(string $relativePath, int $index): void;

    public function afterWrite(string $relativePath, int $index): void;

    public function beforeCompensate(string $relativePath): void;
}
