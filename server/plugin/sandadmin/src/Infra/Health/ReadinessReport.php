<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Health;

/** 就绪检查报告：只暴露低基数依赖状态与迁移版本，不夹带异常文本、恢复点或连接信息。 */
final readonly class ReadinessReport
{
    public function __construct(
        public bool $database,
        public ?bool $redis,
        public bool $migrations,
        public int $appliedMigrations,
        public int $pendingMigrations,
        public ?string $currentMigration,
        public ?string $expectedMigration,
        public bool $idGenerator = false,
        public ?bool $runtimeBudget = null,
    ) {
    }

    public static function unavailable(): self
    {
        return new self(false, false, false, 0, 0, null, null, false, null);
    }

    public function ready(): bool
    {
        return $this->database
            && $this->migrations
            && $this->redis !== false
            && $this->idGenerator
            && $this->runtimeBudget !== false;
    }

    /** @return array<string, array<string, mixed>> */
    public function checks(): array
    {
        $checks = [
            'database' => ['status' => $this->database ? 'ok' : 'fail'],
            'redis' => ['status' => $this->redis === null ? 'disabled' : ($this->redis ? 'ok' : 'fail')],
            'migration' => [
                'status' => $this->migrations ? 'ok' : 'fail',
                'applied' => $this->appliedMigrations,
                'pending' => $this->pendingMigrations,
                'current' => $this->currentMigration,
                'expected' => $this->expectedMigration,
            ],
            'id_generator' => ['status' => $this->idGenerator ? 'ok' : 'fail'],
        ];
        if ($this->runtimeBudget !== null) {
            $checks['runtime_budget'] = ['status' => $this->runtimeBudget ? 'ok' : 'fail'];
        }

        return $checks;
    }
}
