<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Application\Audit;

/** config/audit.php 的类型化视图；刷盘与背压参数写坏即拒绝启动，不静默降级。 */
final readonly class AuditConfig
{
    private function __construct(
        public bool $enabled,
        public int $batchSize,
        public int $maxBuffered,
        public int $maxBufferedBytes,
        public float $flushSeconds,
        public float $shutdownSweepSeconds,
        public float $shutdownReportSeconds,
    ) {
    }

    /** @param array<array-key, mixed> $config */
    public static function fromArray(array $config, bool $production = false): self
    {
        $enabled = self::boolValue($config['enabled'] ?? true, 'enabled');
        if ($production && !$enabled) {
            throw new \InvalidArgumentException('生产环境禁止关闭安全审计 worker 装配');
        }
        $batchSize = self::intValue($config['batch_size'] ?? 100, 'batch_size', 1, 1000);
        $maxBuffered = self::intValue($config['max_buffered'] ?? 1000, 'max_buffered', $batchSize, 100000);
        $maxBufferedBytes = self::intValue($config['max_buffered_bytes'] ?? 4194304, 'max_buffered_bytes', 262144, 33554432);
        $flushSeconds = self::floatValue($config['flush_seconds'] ?? 1.0, 'flush_seconds', 0.1, 60.0);
        $shutdownSweepSeconds = self::floatValue($config['shutdown_sweep_seconds'] ?? 0.1, 'shutdown_sweep_seconds', 0.05, 5.0);
        $shutdownReportSeconds = self::floatValue($config['shutdown_report_seconds'] ?? 8.0, 'shutdown_report_seconds', 0.5, 60.0);
        if ($shutdownSweepSeconds > $shutdownReportSeconds) {
            throw new \InvalidArgumentException('audit.shutdown_sweep_seconds 不能大于 shutdown_report_seconds');
        }

        return new self($enabled, $batchSize, $maxBuffered, $maxBufferedBytes, $flushSeconds, $shutdownSweepSeconds, $shutdownReportSeconds);
    }

    public static function fromConfig(): self
    {
        $raw = function_exists('config') ? config('audit') : null;

        return self::fromArray(is_array($raw) ? $raw : [], self::isProductionEnvironment());
    }

    /** 主进程加载配置时也要用同一口径，避免非法安全配置到 worker 内才炸。 */
    public static function isProductionEnvironment(): bool
    {
        $env = getenv('APP_ENV');
        $appEnv = $env === false ? ($_ENV['APP_ENV'] ?? '') : $env;
        if (!is_string($appEnv)) {
            return false;
        }

        return in_array(strtolower($appEnv), ['production', 'prod'], true);
    }

    private static function boolValue(mixed $value, string $key): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if (is_string($value)) {
            $normalized = strtolower(trim($value));
            if (in_array($normalized, ['1', 'true', 'yes', 'on'], true)) {
                return true;
            }
            if (in_array($normalized, ['0', 'false', 'no', 'off'], true)) {
                return false;
            }
        }
        throw new \InvalidArgumentException('audit.' . $key . ' 必须是布尔值');
    }

    private static function intValue(mixed $value, string $key, int $min, int $max): int
    {
        if (is_string($value) && preg_match('/^\d+$/', $value) === 1) {
            $value = (int) $value;
        }
        if (!is_int($value) || $value < $min || $value > $max) {
            throw new \InvalidArgumentException('audit.' . $key . ' 必须在 ' . $min . '-' . $max . ' 之间');
        }

        return $value;
    }

    private static function floatValue(mixed $value, string $key, float $min, float $max): float
    {
        if (is_int($value) || (is_string($value) && is_numeric($value))) {
            $value = (float) $value;
        }
        if (!is_float($value) || !is_finite($value) || $value < $min || $value > $max) {
            throw new \InvalidArgumentException('audit.' . $key . ' 必须在 ' . $min . '-' . $max . ' 秒之间');
        }

        return $value;
    }
}
