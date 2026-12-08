<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Health;

/** 进程内低基数有界数据库指标快照；标签不携带 DSN、主体、参数或 request_id。 */
final class DatabaseMetrics
{
    private const MAX_SERIES = 256;

    private static ?self $shared = null;

    /** @var array<string, int> */
    private array $routes = [];

    /** @var array<string, int> */
    private array $failures = [];

    /** @var array<string, int> */
    private array $writesUnknown = [];

    /** @var array<string, int> */
    private array $slowQueries = [];

    /** @var array<string, float|int> */
    private array $replicas = [];

    public static function shared(): self
    {
        return self::$shared ??= new self();
    }

    public static function resetShared(): void
    {
        self::$shared = new self();
    }

    public function noteReadRoute(string $logicalName, string $role, string $reason, string $template): void
    {
        $this->increment($this->routes, self::key([$logicalName, $role, $reason, $template]));
    }

    public function noteConnectionFailure(string $logicalName, string $role, string $reason): void
    {
        $this->increment($this->failures, self::key([$logicalName, $role, $reason]));
    }

    public function noteWriteUnknown(string $logicalName): void
    {
        $this->increment($this->writesUnknown, self::key([$logicalName]));
    }

    public function noteSlowQuery(string $logicalName, string $role): void
    {
        $this->increment($this->slowQueries, self::key([$logicalName, $role]));
    }

    public function noteReplica(string $logicalName, float $lagSeconds, bool $eligible): void
    {
        $key = self::label($logicalName);
        if (count($this->replicas) >= self::MAX_SERIES && !isset($this->replicas[$key . ':lag'])) {
            return;
        }
        $this->replicas[$key . ':lag'] = max(0.0, $lagSeconds);
        $this->replicas[$key . ':eligible'] = $eligible ? 1 : 0;
    }

    public function render(): string
    {
        $lines = [
            '# HELP sand_db_replica_lag_seconds Replica lag observed from primary time.',
            '# TYPE sand_db_replica_lag_seconds gauge',
        ];
        foreach ($this->replicas as $key => $value) {
            $parts = explode(':', $key, 2);
            if (($parts[1] ?? '') === 'lag') {
                $lines[] = 'sand_db_replica_lag_seconds{logical_name="' . $parts[0] . '"} ' . $value;
            }
        }
        $lines[] = '# HELP sand_db_replica_eligible Whether the replica is currently eligible.';
        $lines[] = '# TYPE sand_db_replica_eligible gauge';
        foreach ($this->replicas as $key => $value) {
            $parts = explode(':', $key, 2);
            if (($parts[1] ?? '') === 'eligible') {
                $lines[] = 'sand_db_replica_eligible{logical_name="' . $parts[0] . '"} ' . $value;
            }
        }
        $this->renderCounter($lines, 'sand_db_read_route_total', $this->routes, ['logical_name', 'role', 'reason', 'template']);
        $this->renderCounter($lines, 'sand_db_connection_failure_total', $this->failures, ['logical_name', 'role', 'reason']);
        $this->renderCounter($lines, 'sand_db_write_unknown_total', $this->writesUnknown, ['logical_name']);
        $this->renderCounter($lines, 'sand_db_slow_query_total', $this->slowQueries, ['logical_name', 'role']);

        return implode("\n", $lines) . "\n";
    }

    /**
     * @param list<string> $lines
     * @param array<string, int> $series
     * @param list<string> $names
     */
    private function renderCounter(array &$lines, string $metric, array $series, array $names): void
    {
        $lines[] = '# TYPE ' . $metric . ' counter';
        foreach ($series as $key => $count) {
            $values = explode("\x1f", $key);
            $labels = [];
            foreach ($names as $index => $name) {
                $value = $values[$index] ?? '';
            $labels[] = $name . '="' . self::label($value) . '"';
            }
            $lines[] = $metric . '{' . implode(',', $labels) . '} ' . $count;
        }
    }

    /** @param array<string, int> $series */
    private function increment(array &$series, string $key): void
    {
        if (!isset($series[$key]) && count($series) >= self::MAX_SERIES) {
            return;
        }
        $series[$key] = ($series[$key] ?? 0) + 1;
    }

    /** @param list<string> $parts */
    private static function key(array $parts): string
    {
        return implode("\x1f", array_map(self::label(...), $parts));
    }

    private static function label(string $value): string
    {
        $normalized = preg_replace('/[^a-zA-Z0-9_.-]/', '_', $value);

        return is_string($normalized) ? substr($normalized, 0, 64) : 'unknown';
    }
}
