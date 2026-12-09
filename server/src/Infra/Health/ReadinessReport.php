<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Health;

/** 就绪检查报告：只暴露机器可消费的依赖状态与迁移版本，不夹带异常文本或连接信息。 */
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
        public string $databaseReplica = 'not_configured',
    ) {
    }

    public static function unavailable(): self
    {
        return new self(false, false, false, 0, 0, null, null, 'not_configured');
    }

    public function ready(): bool
    {
        return $this->database && $this->migrations && $this->redis !== false;
    }

    /** @return array{database: array{status: string}, database_replica: array{status: string}, redis: array{status: string}, migration: array{status: string, applied: int, pending: int, current: ?string, expected: ?string}} */
    public function checks(): array
    {
        return [
            'database' => ['status' => $this->database ? 'ok' : 'fail'],
            'database_replica' => ['status' => $this->databaseReplica],
            'redis' => ['status' => $this->redis === null ? 'disabled' : ($this->redis ? 'ok' : 'fail')],
            'migration' => [
                'status' => $this->migrations ? 'ok' : 'fail',
                'applied' => $this->appliedMigrations,
                'pending' => $this->pendingMigrations,
                'current' => $this->currentMigration,
                'expected' => $this->expectedMigration,
            ],
        ];
    }
}
