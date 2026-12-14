<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Db\Observation;

use Psr\Log\LoggerInterface;

/** 慢查询与失败 SQL 日志出口；事件字段本身已脱敏，日志不拼接原始 SQL、绑定值或异常文本。 */
final class SqlLogObserver implements SqlObserverInterface
{
    public function __construct(
        private readonly ?LoggerInterface $logger = null,
        private readonly int $slowThresholdMs = 1000,
    ) {
    }

    public static function fromWebman(): self
    {
        $threshold = 1000;
        if (function_exists('config')) {
            $configured = config('database.slow_query_ms');
            if (is_int($configured) && $configured > 0) {
                $threshold = $configured;
            } elseif (is_string($configured) && preg_match('/^\d+$/', $configured) === 1 && (int) $configured > 0) {
                $threshold = (int) $configured;
            }
        }
        $logger = null;
        try {
            if (class_exists(\support\Log::class) && function_exists('config') && is_array(config('log.default'))) {
                $logger = \support\Log::channel('default');
            }
        } catch (\Throwable) {
            $logger = null;
        }

        return new self($logger instanceof LoggerInterface ? $logger : null, $threshold);
    }

    public function record(SqlEvent $event): void
    {
        $isSlow = $event->durationMs >= (float) $this->slowThresholdMs;
        if ($event->outcome === SqlOutcome::Success && !$isSlow) {
            return;
        }
        $context = [
            'connection' => $event->connectionName,
            'operation' => $event->operation,
            'sql_fingerprint' => $event->fingerprint,
            'duration_ms' => round($event->durationMs, 3),
            'result' => $event->outcome->value,
        ];
        if ($event->requestId !== null) {
            $context['request_id'] = $event->requestId;
        }
        if ($event->taskId !== null) {
            $context['task_id'] = $event->taskId;
        }
        if ($event->attempt !== null) {
            $context['attempt'] = $event->attempt;
        }
        if ($event->outcome === SqlOutcome::Error) {
            if ($this->logger instanceof LoggerInterface) {
                $this->logger->error('sql.error', $context);
            } else {
                error_log('sql.error ' . self::encode($context));
            }

            return;
        }
        if ($this->logger instanceof LoggerInterface) {
            $this->logger->warning('sql.slow', $context);
        } else {
            error_log('sql.slow ' . self::encode($context));
        }
    }

    /** @param array<string, mixed> $context */
    private static function encode(array $context): string
    {
        $json = json_encode($context, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return is_string($json) ? $json : '{}';
    }
}
