<?php

declare(strict_types=1);

namespace Sandadmin\CrudMcp\Tx;

/**
 * 受控契约构建执行结果 DTO。
 */
final readonly class ContractRunResult
{
    /**
     * @param array<string, mixed> $report
     */
    public function __construct(
        public int $exitCode,
        public string $stdout,
        public string $stderr,
        public array $report = [],
    ) {
    }
}
