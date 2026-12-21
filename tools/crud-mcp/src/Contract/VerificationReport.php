<?php

declare(strict_types=1);

namespace Sandadmin\CrudMcp\Contract;

/**
 * 验证门禁汇总报告 DTO。
 */
final readonly class VerificationReport
{
    /**
     * @param list<VerifyCheck> $checks
     */
    public function __construct(
        public string $runId,
        public bool $passed,
        public array $checks,
        public string $summary,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'run_id' => $this->runId,
            'passed' => $this->passed,
            'checks' => array_map(static fn (VerifyCheck $check): array => $check->toArray(), $this->checks),
            'summary' => $this->summary,
        ];
    }
}
