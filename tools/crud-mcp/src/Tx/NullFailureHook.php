<?php

declare(strict_types=1);

namespace Sandadmin\CrudMcp\Tx;

/**
 * 默认无故障注入钩子实现。
 */
final readonly class NullFailureHook implements FailureHookInterface
{
    public function beforeWrite(string $relativePath, int $index): void
    {
    }

    public function afterWrite(string $relativePath, int $index): void
    {
    }

    public function beforeCompensate(string $relativePath): void
    {
    }
}
