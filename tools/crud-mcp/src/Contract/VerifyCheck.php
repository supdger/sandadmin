<?php

declare(strict_types=1);

namespace Sandadmin\CrudMcp\Contract;

/**
 * 单项验证检查结果 DTO。
 */
final readonly class VerifyCheck
{
    public function __construct(
        public string $name,
        public bool $passed,
        public string $command,
        public string $summary,
    ) {
    }

    /**
     * @return array{name: string, passed: bool, command: string, summary: string}
     */
    public function toArray(): array
    {
        return [
            'name' => $this->name,
            'passed' => $this->passed,
            'command' => $this->command,
            'summary' => $this->summary,
        ];
    }
}
