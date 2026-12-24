<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Db;

use Doctrine\DBAL\Connection;
use Sandadmin\Infra\Db\Connection\ConnectionLifecycleInterface;
use Sandadmin\Infra\Db\Exception\TransactionResidueException;
use Sandadmin\Infra\Db\Observation\ObservingDriver;
use Sandadmin\Infra\Db\Observation\SqlObserverInterface;
use Sandadmin\Infra\Log\RequestScope;
use Sandadmin\Infra\Observability\MetricsRegistry;
use Sandadmin\Infra\Runtime\DatabaseStartupCheck;
use support\Container;

/**
 * 单进程数据库连接账本：DBAL 与旧 PDO 接缝共用同一个原生连接。
 * 对象本身可常驻 worker，但连接只在首次使用时在本进程内建立；父进程不会先
 * 建好连接再被 fork 继承。每个请求/任务周期开始调用 beginUse()，第一次取
 * 连接时探活；断线当前操作仍失败，下一次取连接时重建，不假装失败中的事务可继续。
 */
final class ProcessDatabase implements ConnectionLifecycleInterface, DatabaseSessionGeneration
{
    /** @var 'pdo_mysql'|'pdo_pgsql' */
    private readonly string $driver;

    private readonly string $host;

    private readonly int $port;

    private readonly string $database;

    private readonly string $username;

    private readonly string $password;

    private readonly string $charset;

    /** @var array<array-key, mixed> */
    private readonly array $databaseConfig;

    private readonly string $purpose;

    private int $generation = 0;

    private ?\PDO $pdo = null;

    private ?Connection $dbal = null;

    private ?ProcessNativePdo $nativeFacade = null;

    private int $nativeFacadeGeneration = -1;

    private bool $broken = false;

    private bool $verified = false;

    private bool $hasConnected = false;

    private bool $budgetAcquired = false;

    /**
     * 当前代物理会话存活语句/结果的弱引用清单。弱引用保证语句正常释放后
     * 不在账本里堆积；丢弃会话时整代作废，外部已持有对象随之失效。
     *
     * @var list<\WeakReference<PdoStatementLease>>
     */
    private array $statementLeases = [];

    /** @var null|\Closure(array<array-key, mixed>, string, DatabaseSessionGeneration, ?SqlObserverInterface, string, bool): \PDO */
    private readonly ?\Closure $connector;

    private readonly bool $requireWritable;

    /**
     * @param array<array-key, mixed> $databaseConfig 活动数据库连接配置形状
     * @param string $purpose 连接用途：runtime、migration 或 replica
     * @param string $connectionName 观测日志里的有界逻辑连接键，不是 DSN 或凭据
     * @param null|\Closure(array<array-key, mixed>, string, DatabaseSessionGeneration, ?SqlObserverInterface, string, bool): \PDO $connector 连接建立器，测试注入
     */
    public function __construct(
        array $databaseConfig,
        string $purpose = DatabaseSession::PURPOSE_RUNTIME,
        private readonly ?SqlObserverInterface $sqlObserver = null,
        private readonly string $connectionName = 'default',
        private readonly ?MetricsRegistry $metrics = null,
        ?\Closure $connector = null,
        ?bool $requireWritable = null,
        private readonly ?ConnectionBudget $budget = null,
    ) {
        try {
            $normalized = DatabaseConfig::normalize($databaseConfig);
        } catch (\InvalidArgumentException $exception) {
            throw new \RuntimeException($exception->getMessage(), 0, $exception);
        }
        try {
            DatabaseTransport::fromConfig($databaseConfig);
        } catch (\InvalidArgumentException $exception) {
            throw new \RuntimeException($exception->getMessage(), 0, $exception);
        }
        if (!in_array($purpose, DatabaseSession::purposes(), true)) {
            throw new \RuntimeException('数据库会话用途非法');
        }
        $this->databaseConfig = $databaseConfig;
        $this->purpose = $purpose;
        $this->connector = $connector;
        $this->requireWritable = $requireWritable ?? ($purpose !== DatabaseSession::PURPOSE_REPLICA);
        $this->driver = $normalized['driver'];
        $this->host = $normalized['host'];
        $this->port = $normalized['port'];
        $this->database = $normalized['dbname'];
        $this->username = $normalized['user'];
        $this->password = $normalized['password'];
        $this->charset = $normalized['charset'];
    }

    /**
     * webman worker 内经容器取同一份进程连接；裸 CLI/单元测试没有容器定义时
     * 退回本对象自建连接（一次性进程，不引入第二套常驻状态）。
     *
     * @param array<array-key, mixed> $databaseConfig
     */
    public static function fromConfig(array $databaseConfig): self
    {
        if (class_exists(Container::class)) {
            try {
                $container = Container::instance();
                $candidate = $container instanceof \Psr\Container\ContainerInterface ? $container->get(self::class) : null;
                if ($candidate instanceof self) {
                    return $candidate;
                }
            } catch (\Throwable) {
                // CLI/测试没有容器定义：按一次性进程对象处理。
            }
        }

        return new self($databaseConfig);
    }

    public static function fromWebman(): ?self
    {
        if (!function_exists('config')) {
            return null;
        }
        $database = self::activeWebmanConfig();
        if ($database === null) {
            return null;
        }

        return self::fromConfig($database);
    }

    /** @return array<array-key, mixed>|null */
    private static function activeWebmanConfig(): ?array
    {
        $database = null;
        $default = config('database.default');
        if (is_string($default) && $default !== '') {
            $candidate = config('database.connections.' . $default);
            if (is_array($candidate)) {
                $database = $candidate;
            }
        }
        if (!is_array($database)) {
            // connections.pgsql 兼容键在双库配置里始终承载活动连接。
            $database = config('database.connections.pgsql');
        }
        if (!is_array($database) || !self::configComplete($database)) {
            return null;
        }

        return $database;
    }

    /**
     * 未安装/安装向导阶段允许配置缺位；健康探针与 RuntimeGuard 不得因此失败。
     *
     * @param array<array-key, mixed> $database
     */
    private static function configComplete(array $database): bool
    {
        try {
            DatabaseConfig::normalize($database);

            return true;
        } catch (\InvalidArgumentException) {
            return false;
        }
    }

    /** @return 'pdo_mysql'|'pdo_pgsql' */
    public function driver(): string
    {
        return $this->driver;
    }

    public function isMysql(): bool
    {
        return $this->driver === 'pdo_mysql';
    }

    public function isPostgresql(): bool
    {
        return $this->driver === 'pdo_pgsql';
    }

    /** 新请求/新任务周期开始：只重置探活标记，不触发连接，/health/live 因此不依赖数据库。 */
    public function beginUse(): void
    {
        $this->verified = false;
    }

    /** 物理连接代次：每次丢弃或重建都会变化，预编译语句据此作废旧代次。 */
    public function generation(): int
    {
        return $this->generation;
    }

    /**
     * 把一条裸 PDOStatement 挂进当前代租约账本；DBAL 语句与结果只许持有
     * 返回的租约，丢弃物理会话时整代作废，裸连接因此能被真正释放。
     */
    public function leaseStatement(\PDOStatement $statement): PdoStatementLease
    {
        if (count($this->statementLeases) >= 256) {
            $this->statementLeases = array_values(array_filter(
                $this->statementLeases,
                static fn (\WeakReference $reference): bool => $reference->get() instanceof PdoStatementLease,
            ));
        }
        $lease = new PdoStatementLease($statement);
        $this->statementLeases[] = \WeakReference::create($lease);

        return $lease;
    }

    public function isBroken(): bool
    {
        return $this->broken;
    }

    public function isConnected(): bool
    {
        return $this->pdo instanceof \PDO && !$this->broken;
    }

    public function requiresWritable(): bool
    {
        return $this->requireWritable;
    }

    /** 执行单元或进程收尾时显式关闭物理连接；DBAL 外壳仍是稳定代理对象。 */
    public function close(): void
    {
        $this->rollbackResidue();
        // 清理失败路径已销毁会话并保留 broken，再次丢弃会让迁移连接重新可连。
        if ($this->pdo instanceof \PDO) {
            $this->discard();
        }
        $this->verified = false;
    }

    /** 当前执行单元第一次取连接时探活；断线即重建，健康时复用同一 PDO 对象。 */
    public function pdo(): \PDO
    {
        if (!$this->verified) {
            $this->ensureConnected();
        }
        if (!$this->pdo instanceof \PDO) {
            throw new \RuntimeException('数据库连接未建立');
        }

        return $this->pdo;
    }

    /**
     * 原生 PDO 接缝按物理代次缓存同一门面：门面只转发、不持有底层 PDO，
     * DBAL 逻辑连接关闭重建代理时也不改变同一代健康会话的原生身份。
     */
    public function nativePdo(): \PDO
    {
        $this->pdo();
        $generation = $this->generation();
        if (!$this->nativeFacade instanceof ProcessNativePdo || $this->nativeFacadeGeneration !== $generation) {
            $this->nativeFacade = new ProcessNativePdo($this, $generation);
            $this->nativeFacadeGeneration = $generation;
        }

        return $this->nativeFacade;
    }

    /** DBAL 包装是稳定对象；底层原生连接由 ProcessPdoConnection 每次代理到当前 PDO。 */
    public function dbal(): Connection
    {
        if (!$this->dbal instanceof Connection) {
            $driver = match ($this->driver) {
                'pdo_mysql' => new ProcessMysqlDriver($this),
                'pdo_pgsql' => new ProcessPgsqlDriver($this),
            };
            if ($this->sqlObserver instanceof SqlObserverInterface) {
                $driver = new ObservingDriver($driver, $this->sqlObserver, $this->connectionName, new RequestScope());
            }
            $this->dbal = new GuardedConnection([
                'driver' => $this->driver,
                'host' => $this->host,
                'port' => $this->port,
                'dbname' => $this->database,
                'user' => $this->username,
                'password' => $this->password,
                'charset' => $this->charset,
            ], $driver, null, $this, $this->metrics);
        }

        return $this->dbal;
    }

    /** 注册表统一收尾口径；单连接旧接缝仍调用 assertNoTransaction。 */
    public function assertNoTransactions(): void
    {
        $this->assertNoTransaction();
    }

    /** 事务回滚清理失败后隔离物理会话，禁止这个连接再进入复用。 */
    public function isolateAfterCleanupFailure(): void
    {
        $this->broken = true;
        $dbal = $this->dbal;
        if ($dbal instanceof Connection && ($dbal->isTransactionActive() || $dbal->getTransactionNestingLevel() > 0)) {
            try {
                $dbal->close();
            } catch (\Throwable) {
                // 下面仍会丢弃物理会话。
            }
        }
        $this->discard();
        $this->broken = true;
        $this->verified = false;
    }

    /** 执行单元收尾断言；发现残留事务先尽力回滚，再让当前请求/任务失败。 */
    public function assertNoTransaction(): void
    {
        if (!$this->pdo instanceof \PDO || !$this->rollbackResidue()) {
            return;
        }
        throw new TransactionResidueException('请求结束存在未提交事务，已回滚并拒绝复用该执行结果');
    }

    /**
     * DBAL 嵌套计数必须按自己的回滚路径清零；直接物理回滚会让下一层误用保存点。
     * 任何回滚异常（不限连接类）都说明会话状态不可信，计数后销毁。返回是否发现残留。
     */
    private function rollbackResidue(): bool
    {
        $pdo = $this->pdo;
        $dbal = $this->dbal;
        $found = false;
        try {
            while ($dbal instanceof Connection && $dbal->isTransactionActive()) {
                $found = true;
                $dbal->rollBack();
            }
            if ($pdo instanceof \PDO && $pdo->inTransaction()) {
                $found = true;
                if ($this->broken) {
                    $this->isolateAfterCleanupFailure();
                } else {
                    $pdo->rollBack();
                }
            }
        } catch (\Throwable $error) {
            if ($error instanceof \PDOException) {
                $this->noteException($error);
            }
            $this->metrics?->increment('sandadmin_db_transaction_cleanup_failures_total', [
                'worker_pid' => MetricsRegistry::resolveWorkerPid(),
            ]);
            $this->isolateAfterCleanupFailure();

            return true;
        }

        return $found;
    }

    /** DB 查询只按驱动计数与计时；SQL 文本、参数、租户和用户永不进指标。 */
    public function noteQuery(float $seconds): void
    {
        if (!$this->metrics instanceof MetricsRegistry) {
            return;
        }
        $labels = ['driver' => $this->driver, 'connection' => $this->connectionName, 'worker_pid' => MetricsRegistry::resolveWorkerPid()];
        $this->metrics->increment('sandadmin_db_queries_total', $labels);
        $this->metrics->observe('sandadmin_db_query_duration_seconds', max(0.0, $seconds), [0.005, 0.01, 0.025, 0.05, 0.1, 0.25, 0.5, 1.0], $labels);
        $thresholdMs = function_exists('config') ? config('plugin.sandadmin.observability.slow_query_ms', 200) : 200;
        $threshold = is_int($thresholdMs) && $thresholdMs > 0 ? $thresholdMs / 1000 : 0.2;
        if ($seconds >= $threshold) {
            $this->metrics->increment('sandadmin_db_slow_queries_total', $labels);
        }
    }

    /** 记录底层异常；连接故障或写连接主备降级只读时将连接标记为待重建。 */
    public function noteException(\PDOException $error): void
    {
        if (PdoError::isConnectionFailure($error) || ($this->requireWritable && PdoError::isReadOnlyFailover($error))) {
            $this->broken = true;
        }
        $this->metrics?->increment('sandadmin_db_errors_total', ['driver' => $this->driver, 'connection' => $this->connectionName, 'worker_pid' => MetricsRegistry::resolveWorkerPid()]);
    }

    private function ensureConnected(): void
    {
        if ($this->purpose === DatabaseSession::PURPOSE_MIGRATION && $this->broken) {
            throw new \RuntimeException('迁移物理连接已中断，禁止自动重连');
        }
        if (!$this->pdo instanceof \PDO || $this->broken) {
            $this->connect();
            $this->verified = true;

            return;
        }
        try {
            $statement = DatabaseControl::query($this->pdo, 'SELECT 1');
            if ($statement === false) {
                throw new \PDOException('数据库探活失败');
            }
        } catch (\PDOException $error) {
            $this->noteException($error);
            if ($this->purpose === DatabaseSession::PURPOSE_MIGRATION) {
                throw new \RuntimeException('迁移物理连接探活失败，禁止自动重连', 0, $error);
            }
            if (!$this->broken) {
                throw $error;
            }
            $this->connect();
        }
        $this->verified = true;
    }

    private function connect(): void
    {
        $isReconnect = $this->hasConnected;
        $startedAt = microtime(true);
        $this->discard();
        $this->budget?->acquire();
        $acquired = $this->budget instanceof ConnectionBudget;
        try {
            $this->pdo = $this->connector instanceof \Closure
                ? ($this->connector)(
                    $this->databaseConfig,
                    $this->purpose,
                    $this,
                    $this->sqlObserver,
                    $this->connectionName,
                    $this->requireWritable,
                )
                : DatabaseStartupCheck::connect(
                    $this->databaseConfig,
                    $this->purpose,
                    $this,
                    $this->sqlObserver,
                    $this->connectionName,
                    $this->requireWritable,
                );
        } catch (\Throwable $error) {
            if ($acquired) {
                $this->budget->release();
            }
            throw $error;
        }
        $this->budgetAcquired = $acquired;
        $this->hasConnected = true;
        $this->metrics?->increment('sandadmin_db_connects_total', ['driver' => $this->driver, 'connection' => $this->connectionName]);
        if ($isReconnect) {
            $elapsed = max(0.0, microtime(true) - $startedAt);
            $this->metrics?->increment('sandadmin_db_reconnects_total', ['driver' => $this->driver, 'connection' => $this->connectionName]);
            $this->metrics?->observe(
                'sandadmin_db_reconnect_duration_seconds',
                $elapsed,
                [0.01, 0.05, 0.1, 0.25, 0.5, 1.0, 3.0, 5.0],
                ['driver' => $this->driver, 'connection' => $this->connectionName],
            );
        }
        $this->metrics?->setGauge('sandadmin_db_connection_open', ['driver' => $this->driver, 'connection' => $this->connectionName, 'worker_pid' => MetricsRegistry::resolveWorkerPid()], 1.0);
        $this->generation++;
        $this->broken = false;
    }

    private function discard(): void
    {
        // 先作废整代语句/结果租约再放下 PDO：外部已持有对象立即失效，
        // 预算释放时点才与物理会话真正被受控释放的时点一致。
        foreach ($this->statementLeases as $reference) {
            $reference->get()?->invalidate();
        }
        $this->statementLeases = [];
        $hadPhysicalSession = $this->pdo instanceof \PDO;
        if ($hadPhysicalSession) {
            $this->metrics?->increment('sandadmin_db_disconnects_total', ['driver' => $this->driver, 'connection' => $this->connectionName]);
        }
        if ($this->budgetAcquired) {
            $this->budget?->release();
            $this->budgetAcquired = false;
        }
        $this->metrics?->setGauge('sandadmin_db_connection_open', ['driver' => $this->driver, 'connection' => $this->connectionName, 'worker_pid' => MetricsRegistry::resolveWorkerPid()], 0.0);
        $this->pdo = null;
        if ($hadPhysicalSession) {
            $this->generation++;
        }
        // DBAL 包装经代理跟随当前 PDO，不能因重建物理连接就拆散对象关系；
        // 事务嵌套计数由 assertNoTransaction() 按 DBAL 自己的回滚语义清理。
        $this->broken = false;
    }
}
