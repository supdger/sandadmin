<?php

declare(strict_types=1);

namespace Sandadmin\Bootstrap;

use InvalidArgumentException;
use Sandadmin\Domain\Stream\StreamTicker;
use Sandadmin\Infra\Db\ConnectionBudget;
use Sandadmin\Infra\Db\ConnectionBudgetException;
use Sandadmin\Infra\Db\DatabaseConfig;
use Sandadmin\Infra\Db\DatabaseControl;
use Sandadmin\Infra\Db\DatabaseFailure;
use Sandadmin\Infra\Db\ProcessDatabase;
use Sandadmin\Infra\Runtime\DatabaseStartupCheck;
use Sandadmin\Infra\Runtime\ProcessRecycle;
use Sandadmin\Infra\Stream\WorkermanTicker;
use Sandadmin\Infra\Runtime\StartupConfigValidator;
use Webman\Bootstrap;

/**
 * 常驻进程配置启动自检与回收装配（3i §5 / M-12/M-13）：
 * 1. StartupConfigValidator 过一遍 runtime/stream/server/task/process
 *    的关键键，非法即拒绝启动，错误写 STDERR 可定位到 config/文件.键；
 * 2. 为每个常驻 worker 挂内存水位定时器——真实内存占用到
 *    runtime.memory_watermark_bytes（缺省=进程内存上限 80%，无上限
 *    按 256MiB 兜底）即向本进程发 SIGUSR2 触发 workerman graceful reload。
 * 请求数上限回收由 RuntimeGuardMiddleware 按请求计数承担，
 * 这里只管不经过 HTTP 中间件的 worker（task 等）的水位检查。
 */
final class RuntimeConfigGuard implements Bootstrap
{
    /** 内存水位检查周期（秒）。 */
    private const MEMORY_CHECK_SECONDS = 10.0;

    /**
     * @param array<mixed>|null $config 测试注入；空取五组运行配置
     * @param StreamTicker|null $ticker 测试注入；空走 Workerman\Timer（仅 worker 内可用）
     * @param null|callable(object): void $halt 测试注入；空让主进程停止，避免 worker 重启风暴
     * @param null|\Closure(mixed, int): void $databaseHandshake 测试注入；空走真实握手核验
     */
    public static function start(
        mixed $worker,
        ?array $config = null,
        ?StreamTicker $ticker = null,
        ?callable $halt = null,
        ?\Closure $databaseHandshake = null,
    ): void {
        $runtimeConfig = $config ?? self::runtimeConfig();
        try {
            StartupConfigValidator::assertValid($runtimeConfig);
        } catch (InvalidArgumentException $error) {
            \Sandadmin\Bootstrap\Stderr::write('[sandadmin] 启动配置校验失败: ' . $error->getMessage() . PHP_EOL);
            if (is_object($worker)) {
                ($halt ?? ProductionDebugGuard::haltMaster(...))($worker);
            }
            throw $error;
        }

        if (is_object($worker)) {
            try {
                ($databaseHandshake ?? self::assertDatabaseHandshake(...))(
                    $runtimeConfig['database'] ?? null,
                    self::configuredProcessCount($runtimeConfig),
                );
            } catch (ConnectionBudgetException $error) {
                // 预算不足是确定性配置失败：重拉 worker 永远治不好，
                // 与启动配置非法同路——写清诊断后停主进程整体拒启。
                \Sandadmin\Bootstrap\Stderr::write('[sandadmin] 数据库连接预算核验失败，拒绝启动: ' . $error->getMessage() . PHP_EOL);
                ($halt ?? ProductionDebugGuard::haltMaster(...))($worker);
                throw $error;
            }
            register_shutdown_function(static function (): void {
                try {
                    ProcessDatabase::fromWebman()?->close();
                } catch (\Throwable) {
                    // 进程退出收尾只尽力释放物理会话，不掩盖先有退出原因。
                }
            });
        }

        if ($worker !== null) {
            $recycle = ProcessRecycle::fromConfig();
            ($ticker ?? new WorkermanTicker())->every(self::MEMORY_CHECK_SECONDS, static function () use ($recycle): void {
                $recycle->checkMemory();
            });
        }
    }


    /**
     * worker fork 后的首个启动检查：完整数据库配置必须完成真实 TLS/角色握手。
     * 握手连接立即释放，业务连接仍按进程内懒建账本重新建立并复核。
     *
     * @param mixed $database
     */
    private static function assertDatabaseHandshake(mixed $database, int $processes): void
    {
        if (!is_array($database)) {
            return;
        }
        $connections = $database['connections'] ?? null;
        if (!is_array($connections)) {
            return;
        }
        $default = $database['default'] ?? null;
        $connection = is_string($default) && $default !== '' ? ($connections[$default] ?? null) : null;
        if (!is_array($connection)) {
            $connection = $connections['pgsql'] ?? null;
        }
        if (!is_array($connection) || !DatabaseConfig::isComplete($connection)) {
            return;
        }

        $pdo = null;
        try {
            $pdo = DatabaseStartupCheck::connect($connection);
            self::assertConnectionBudget($pdo, $processes);
        } catch (\Throwable $error) {
            if (!DatabaseFailure::isConnectionFailure($error)) {
                throw $error;
            }
            // 数据库断电/未启动时进程必须留在那里：/health/live 仍报活，
            // /health/ready 与业务接口各自按依赖失败应答，不由 master 反复重启。
            \Sandadmin\Bootstrap\Stderr::write('[sandadmin] 数据库暂不可达，进程继续启动并按未就绪处理：' . $error->getMessage() . PHP_EOL);
        }
        unset($pdo);
    }

    /** 启动期把契约连接预算与数据库 max_connections 复算接入正式入口；超 70% 红线直接拒启。 */
    private static function assertConnectionBudget(\PDO $pdo, int $processes): void
    {
        $driver = $pdo->getAttribute(\PDO::ATTR_DRIVER_NAME);
        $sql = $driver === 'mysql' ? 'SELECT @@max_connections' : 'SHOW max_connections';
        $statement = DatabaseControl::query($pdo, $sql);
        $maxConnections = $statement instanceof \PDOStatement ? $statement->fetchColumn() : null;
        if (!is_numeric($maxConnections) || (int) $maxConnections < 1) {
            throw new ConnectionBudgetException('数据库 max_connections 读取失败，无法核验连接预算');
        }
        $budgetFile = base_path() . '/plugin/sandadmin/config/connection-budget.generated.json';
        try {
            $report = ConnectionBudget::evaluateFile($budgetFile, max(1, $processes), (int) $maxConnections);
        } catch (\RuntimeException $error) {
            throw new ConnectionBudgetException('数据库连接预算产物不可用：' . $error->getMessage(), 0, $error);
        }
        if (!$report['ok']) {
            throw new ConnectionBudgetException(sprintf(
                '数据库连接预算超红线：需要 %d，安全上限 %d（max_connections=%d），请减少 worker 或提高数据库连接上限',
                $report['required'],
                $report['limit'],
                $report['max_connections'],
            ));
        }
    }

    /** @param array<mixed> $runtimeConfig */
    private static function configuredProcessCount(array $runtimeConfig): int
    {
        $total = 0;
        $pluginProcess = function_exists('config') ? config('plugin.sandadmin.process', []) : [];
        foreach (['process' => $runtimeConfig['process'] ?? [], 'plugin_process' => $pluginProcess] as $group) {
            if (!is_array($group)) {
                continue;
            }
            foreach ($group as $process) {
                if (!is_array($process) || !isset($process['handler'])) {
                    continue;
                }
                $count = $process['count'] ?? 1;
                $total += is_int($count) && $count > 0 ? $count : 1;
            }
        }

        return max(1, $total);
    }

    /** @return array<mixed> */
    private static function runtimeConfig(): array
    {
        return [
            'runtime' => config('plugin.sandadmin.runtime', []),
            'stream' => config('plugin.sandadmin.stream', []),
            'server' => config('server', []),
            'task' => config('plugin.sandadmin.task', []),
            'process' => config('process', []),
            'database' => config('database', []),
            'think-orm' => config('think-orm', []),
            'observability' => config('plugin.sandadmin.observability', []),
        ];
    }
}
