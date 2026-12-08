<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Health;

/**
 * 实例内低基数有界数据库指标快照；标签不携带 DSN、主体、参数或 request_id。
 *
 * @phpstan-type MetricsState array{routes: array<string, int>, failures: array<string, int>, writesUnknown: array<string, int>, slowQueries: array<string, int>, replicas: array<string, float|int>}
 */
final class DatabaseMetrics
{
    private const MAX_SERIES = 256;

    private static ?self $shared = null;

    private readonly string $path;

    public function __construct(?string $path = null)
    {
        $this->path = $path ?? self::defaultPath();
    }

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
        $this->incrementState('routes', self::key([$logicalName, $role, $reason, $template]));
    }

    public function noteConnectionFailure(string $logicalName, string $role, string $reason): void
    {
        $this->incrementState('failures', self::key([$logicalName, $role, $reason]));
    }

    public function noteWriteUnknown(string $logicalName): void
    {
        $this->incrementState('writesUnknown', self::key([$logicalName]));
    }

    public function noteSlowQuery(string $logicalName, string $role): void
    {
        $this->incrementState('slowQueries', self::key([$logicalName, $role]));
    }

    public function noteReplica(string $logicalName, float $lagSeconds, bool $eligible): void
    {
        $this->updateState(static function (array $state) use ($logicalName, $lagSeconds, $eligible): array {
            $state = self::sanitizeState($state);
            $replicas = $state['replicas'];
            $key = self::label($logicalName);
            if (count($replicas) < self::MAX_SERIES || isset($replicas[$key . ':lag'])) {
                $replicas[$key . ':lag'] = max(0.0, $lagSeconds);
                $replicas[$key . ':eligible'] = $eligible ? 1 : 0;
                $state['replicas'] = $replicas;
            }

            return $state;
        });
    }

    public function render(): string
    {
        $state = $this->loadState();
        $replicas = $state['replicas'];
        $lines = [
            '# HELP sand_db_replica_lag_seconds Replica lag observed from primary time.',
            '# TYPE sand_db_replica_lag_seconds gauge',
        ];
        foreach ($replicas as $key => $value) {
            $parts = explode(':', $key, 2);
            if (($parts[1] ?? '') === 'lag') {
                $lines[] = 'sand_db_replica_lag_seconds{logical_name="' . $parts[0] . '"} ' . $value;
            }
        }
        $lines[] = '# HELP sand_db_replica_eligible Whether the replica is currently eligible.';
        $lines[] = '# TYPE sand_db_replica_eligible gauge';
        foreach ($replicas as $key => $value) {
            $parts = explode(':', $key, 2);
            if (($parts[1] ?? '') === 'eligible') {
                $lines[] = 'sand_db_replica_eligible{logical_name="' . $parts[0] . '"} ' . $value;
            }
        }
        $this->renderCounter($lines, 'sand_db_read_route_total', $state['routes'], ['logical_name', 'role', 'reason', 'template']);
        $this->renderCounter($lines, 'sand_db_connection_failure_total', $state['failures'], ['logical_name', 'role', 'reason']);
        $this->renderCounter($lines, 'sand_db_write_unknown_total', $state['writesUnknown'], ['logical_name']);
        $this->renderCounter($lines, 'sand_db_slow_query_total', $state['slowQueries'], ['logical_name', 'role']);

        return implode("\n", $lines) . "\n";
    }


    /** 跨 worker 共享实例级快照；文件只在本地运行目录，聚合标签全集有界，不写 DSN/主体/参数。 */
    private function incrementState(string $group, string $key): void
    {
        $this->updateState(static function (array $state) use ($group, $key): array {
            $state = self::sanitizeState($state);
            $series = $state[$group];
            if (isset($series[$key]) || count($series) < self::MAX_SERIES) {
                $series[$key] = ($series[$key] ?? 0) + 1;
                $state[$group] = $series;
            }

            return $state;
        });
    }


    /**
     * 读-改-写必须在同一把文件锁内完成，否则多 worker 会丢计数。
     * @param \Closure(array<string, mixed>): array<string, mixed> $mutator
     */
    private function updateState(\Closure $mutator): void
    {
        $directory = dirname($this->path);
        if (!is_dir($directory)) {
            mkdir($directory, 0775, true);
        }
        $handle = fopen($this->path, 'c+');
        if ($handle === false) {
            return;
        }
        try {
            flock($handle, LOCK_EX);
            $json = stream_get_contents($handle);
            $decoded = is_string($json) && $json !== '' ? json_decode($json, true) : null;
            $slots = is_array($decoded) ? self::sanitizeSlots($decoded['slots'] ?? null) : [];
            $slots = self::activeSlots($slots);
            $slotKey = 'worker_' . (getmypid() ?: 0);
            $current = $slots[$slotKey]['series'] ?? ['routes' => [], 'failures' => [], 'writesUnknown' => [], 'slowQueries' => [], 'replicas' => []];
            $mutated = $mutator->__invoke($current);
            $series = self::sanitizeState(is_array($mutated) ? $mutated : []);
            $slots[$slotKey] = ['seen_time' => time(), 'series' => $series];
            $json = json_encode(['slots' => $slots], JSON_UNESCAPED_SLASHES);
            if (is_string($json)) {
                ftruncate($handle, 0);
                rewind($handle);
                fwrite($handle, $json);
                fflush($handle);
            }
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    /** @return array{routes: array<string, int>, failures: array<string, int>, writesUnknown: array<string, int>, slowQueries: array<string, int>, replicas: array<string, float|int>} */
    private function loadState(): array
    {
        $empty = ['routes' => [], 'failures' => [], 'writesUnknown' => [], 'slowQueries' => [], 'replicas' => []];
        if (!is_file($this->path)) {
            return $empty;
        }
        $json = file_get_contents($this->path);
        if (!is_string($json) || $json === '') {
            return $empty;
        }
        $decoded = json_decode($json, true);
        if (!is_array($decoded)) {
            return $empty;
        }
        $slots = self::activeSlots(self::sanitizeSlots($decoded['slots'] ?? null));
        $merged = $empty;
        foreach ($slots as $slot) {
            foreach (['routes', 'failures', 'writesUnknown', 'slowQueries'] as $group) {
                foreach ($slot['series'][$group] as $key => $count) {
                    $merged[$group][$key] = ($merged[$group][$key] ?? 0) + $count;
                }
            }
            foreach ($slot['series']['replicas'] as $key => $value) {
                $merged['replicas'][$key] = $value;
            }
        }

        return $merged;
    }

    /**
     * @return array<string, array{seen_time: int, series: array{routes: array<string, int>, failures: array<string, int>, writesUnknown: array<string, int>, slowQueries: array<string, int>, replicas: array<string, float|int>}}>
     */
    private static function sanitizeSlots(mixed $candidate): array
    {
        if (!is_array($candidate)) {
            return [];
        }
        $slots = [];
        foreach ($candidate as $key => $value) {
            if (!is_string($key) || !is_array($value)) {
                continue;
            }
            $seenTime = $value['seen_time'] ?? null;
            $series = $value['series'] ?? null;
            if (is_int($seenTime) && is_array($series)) {
                $slots[$key] = ['seen_time' => $seenTime, 'series' => self::sanitizeState($series)];
            }
        }

        return $slots;
    }

    /**
     * 30 秒未再写入的 worker 槽视为过期；渲染时拒收旧槽，避免死 worker 虚报当前状态。
     *
     * @param array<string, array{seen_time: int, series: MetricsState}> $slots
     * @return array<string, array{seen_time: int, series: MetricsState}>
     */
    private static function activeSlots(array $slots): array
    {
        $cutoff = time() - 30;

        return array_filter($slots, static fn (array $slot): bool => $slot['seen_time'] >= $cutoff);
    }

    /**
     * @param array<array-key, mixed> $decoded
     * @phpstan-return MetricsState
     */
    private static function sanitizeState(array $decoded): array
    {
        return [
            'routes' => self::intSeries($decoded['routes'] ?? null),
            'failures' => self::intSeries($decoded['failures'] ?? null),
            'writesUnknown' => self::intSeries($decoded['writesUnknown'] ?? null),
            'slowQueries' => self::intSeries($decoded['slowQueries'] ?? null),
            'replicas' => self::numberSeries($decoded['replicas'] ?? null),
        ];
    }

    /** @return array<string, int> */
    private static function intSeries(mixed $candidate): array
    {
        if (!is_array($candidate)) {
            return [];
        }
        $series = [];
        foreach ($candidate as $key => $value) {
            if (is_string($key) && is_int($value)) {
                $series[$key] = $value;
            }
        }

        return $series;
    }

    /** @return array<string, float|int> */
    private static function numberSeries(mixed $candidate): array
    {
        if (!is_array($candidate)) {
            return [];
        }
        $series = [];
        foreach ($candidate as $key => $value) {
            if (is_string($key) && (is_int($value) || is_float($value))) {
                $series[$key] = $value;
            }
        }

        return $series;
    }

    private static function defaultPath(): string
    {
        if (function_exists('runtime_path')) {
            return runtime_path('sandadmin-db-metrics.json');
        }

        return sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'sandadmin-db-metrics.json';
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
