<?php

declare(strict_types=1);

/**
 * Copyright (c) 2026 青岛沙盒创意网络科技有限公司
 * SPDX-License-Identifier: MIT
 */

namespace Sandadmin\Schedule;

use Sandadmin\Infra\Db\ProcessDatabase;
use Sandadmin\Infra\Runtime\ResidentMemoryGuard;
use Sandadmin\Task\SystemClock;

/** 调度子系统运行时装配：存储、执行引擎、处理器与默认定义清单。 */
final readonly class ScheduleRuntime
{
    public function __construct(
        public ScheduleStore $store,
        public ScheduleEngine $engine,
        public ScheduleConfig $config,
    ) {
    }

    public static function fromWebman(): ?self
    {
        $database = ProcessDatabase::fromWebman();
        if ($database === null) {
            return null;
        }
        $raw = function_exists('config') ? config('schedule') : null;

        try {
            return self::fromPdo(
                $database->pdo(),
                is_array($raw) ? $raw : [],
                self::ownerId(),
                ScheduleCatalog::hostDefinitions(),
                ScheduleCatalog::hostHandlers(),
            );
        } catch (\Throwable $exception) {
            error_log('schedule 运行时初始化失败 ' . $exception::class . ': ' . $exception->getMessage());

            return null;
        }
    }

    /**
     * @param array<array-key, mixed> $scheduleConfig
     * @param array<string, ScheduleSpec> $definitions
     * @param array<string, ScheduleHandler> $handlers
     */
    public static function fromPdo(
        \PDO $pdo,
        array $scheduleConfig,
        string $ownerId,
        array $definitions = [],
        array $handlers = [],
    ): self {
        $config = ScheduleConfig::fromArray($scheduleConfig);
        $store = new PdoScheduleStore($pdo, new MappedScheduleSource($definitions));
        $store->ensureSchedules(array_keys($definitions));
        $engine = new ScheduleEngine(
            $store,
            new MappedScheduleHandlerFactory($handlers),
            new RedisScheduleLock(),
            new SystemClock(),
            $config,
            $ownerId,
            new ResidentMemoryGuard(),
            self::logger(),
        );

        return new self($store, $engine, $config);
    }

    private static function ownerId(): string
    {
        $host = gethostname();

        return ($host === false ? 'localhost' : $host) . '-' . getmypid();
    }

    private static function logger(): ?\Psr\Log\LoggerInterface
    {
        try {
            $log = function_exists('config') ? config('log') : null;
            if (!is_array($log) || !isset($log['default']) || !is_array($log['default'])) {
                return null;
            }

            return \support\Log::channel('default');
        } catch (\Throwable) {
            return null;
        }
    }
}
