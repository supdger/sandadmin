<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Db;

use Doctrine\DBAL\Connection;
use Sandadmin\Infra\Db\Exception\TransactionResidueException;
use Sandadmin\Infra\Observability\MetricsRegistry;
use support\Container;

/**
 * 单进程数据库连接账本：DBAL 与旧 PDO 接缝共用同一个原生连接。
 * 对象本身可常驻 worker，但连接只在首次使用时在本进程内建立；父进程不会先
 * 建好连接再被 fork 继承。每个请求/任务周期开始调用 beginUse()，第一次取
 * 连接时探活；断线当前操作仍失败，下一次取连接时重建，不假装失败中的事务可继续。
 */
final class ProcessDatabase
{
    /** @var 'pdo_mysql'|'pdo_pgsql' */
    private readonly string $driver;

    private readonly string $host;

    private readonly int $port;

    private readonly string $database;

    private readonly string $username;

    private readonly string $password;

    private readonly string $charset;

    /** @var array<string, mixed> */
    private readonly array $urlOptions;

    private readonly int $connectTimeout;

    private ?\PDO $pdo = null;

    private ?Connection $dbal = null;

    private bool $broken = false;

    private bool $verified = false;

    /** @param array<array-key, mixed> $databaseConfig 活动数据库连接配置形状 */
    public function __construct(array $databaseConfig, private readonly ?MetricsRegistry $metrics = null)
    {
        try {
            $normalized = DatabaseConfig::normalize($databaseConfig);
        } catch (\InvalidArgumentException $exception) {
            throw new \RuntimeException($exception->getMessage(), 0, $exception);
        }
        $this->driver = $normalized['driver'];
        $this->host = $normalized['host'];
        $this->port = $normalized['port'];
        $this->database = $normalized['dbname'];
        $this->username = $normalized['user'];
        $this->password = $normalized['password'];
        $this->charset = $normalized['charset'];
        $this->urlOptions = $normalized['options'];
        $this->connectTimeout = self::readConnectTimeout($databaseConfig, $normalized['options']);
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

    /**
     * @param array<array-key, mixed> $databaseConfig
     * @param array<string, mixed> $urlOptions
     */
    private static function readConnectTimeout(array $databaseConfig, array $urlOptions): int
    {
        $value = $databaseConfig['connect_timeout'] ?? $urlOptions['connect_timeout'] ?? 2;
        if (is_int($value) && $value > 0) {
            return $value;
        }
        if (is_string($value) && preg_match('/^\d+$/', $value) === 1 && (int) $value > 0) {
            return (int) $value;
        }

        return 2;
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

    /** DBAL 包装是稳定对象；底层原生连接由 ProcessPdoConnection 每次代理到当前 PDO。 */
    public function dbal(): Connection
    {
        if (!$this->dbal instanceof Connection) {
            $driver = match ($this->driver) {
                'pdo_mysql' => new ProcessMysqlDriver($this),
                'pdo_pgsql' => new ProcessPgsqlDriver($this),
            };
            $this->dbal = new Connection([
                'driver' => $this->driver,
                'host' => $this->host,
                'port' => $this->port,
                'dbname' => $this->database,
                'user' => $this->username,
                'password' => $this->password,
                'charset' => $this->charset,
            ], $driver);
        }

        return $this->dbal;
    }

    /** 执行单元收尾断言；发现残留事务先尽力回滚，再让当前请求/任务失败。 */
    public function assertNoTransaction(): void
    {
        $pdo = $this->pdo;
        if (!$pdo instanceof \PDO) {
            return;
        }
        $dbalWasActive = $this->rollbackDbal();
        $active = false;
        try {
            $active = $pdo->inTransaction();
        } catch (\PDOException $error) {
            $this->noteException($error);
        }
        if ($active) {
            try {
                if (!$this->broken) {
                    $pdo->rollBack();
                }
            } catch (\PDOException $error) {
                $this->noteException($error);
            }
        }
        if (!$dbalWasActive && !$active) {
            return;
        }
        if ($this->broken) {
            $this->discard();
        }

        throw new TransactionResidueException('请求结束存在未提交事务，已回滚并拒绝复用该执行结果');
    }

    /** DBAL 嵌套计数必须按自己的回滚路径清零；直接物理回滚会让下一层误用保存点。 */
    private function rollbackDbal(): bool
    {
        $dbal = $this->dbal;
        if (!$dbal instanceof Connection || !$dbal->isTransactionActive()) {
            return false;
        }
        $levels = max(1, $dbal->getTransactionNestingLevel());
        for ($index = 0; $index < $levels && $dbal->isTransactionActive(); $index++) {
            try {
                $dbal->rollBack();
            } catch (\Throwable) {
                break;
            }
        }
        if ($dbal->isTransactionActive()) {
            $dbal->close();
            if ($this->dbal === $dbal) {
                $this->dbal = null;
            }
        }

        return true;
    }

    /** DB 查询只按驱动计数与计时；SQL 文本、参数、租户和用户永不进指标。 */
    public function noteQuery(float $seconds): void
    {
        if (!$this->metrics instanceof MetricsRegistry) {
            return;
        }
        $labels = ['driver' => $this->driver, 'worker_pid' => MetricsRegistry::resolveWorkerPid()];
        $this->metrics->increment('sandadmin_db_queries_total', $labels);
        $this->metrics->observe('sandadmin_db_query_duration_seconds', max(0.0, $seconds), [0.005, 0.01, 0.025, 0.05, 0.1, 0.25, 0.5, 1.0], $labels);
        $thresholdMs = function_exists('config') ? config('observability.slow_query_ms', 200) : 200;
        $threshold = is_int($thresholdMs) && $thresholdMs > 0 ? $thresholdMs / 1000 : 0.2;
        if ($seconds >= $threshold) {
            $this->metrics->increment('sandadmin_db_slow_queries_total', $labels);
        }
    }

    /** 排空收尾释放物理连接；DBAL 代理仍会在下次使用时重建连接。 */
    public function close(): void
    {
        $this->discard();
        $this->verified = false;
    }

    /** 记录底层异常；只有连接类故障才把连接标记为待重建。 */
    public function noteException(\PDOException $error): void
    {
        if (PdoError::isConnectionFailure($error)) {
            $this->broken = true;
        }
        $this->metrics?->increment('sandadmin_db_errors_total', ['driver' => $this->driver, 'worker_pid' => MetricsRegistry::resolveWorkerPid()]);
    }

    private function ensureConnected(): void
    {
        if (!$this->pdo instanceof \PDO || $this->broken) {
            $this->connect();
            $this->verified = true;

            return;
        }
        try {
            $statement = $this->pdo->query('SELECT 1');
            if ($statement === false) {
                throw new \PDOException('数据库探活失败');
            }
        } catch (\PDOException $error) {
            $this->noteException($error);
            if (!$this->broken) {
                throw $error;
            }
            $this->connect();
        }
        $this->verified = true;
    }

    private function connect(): void
    {
        $this->discard();
        $options = [
            \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
            \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
            \PDO::ATTR_EMULATE_PREPARES => false,
        ];
        $config = [
            'driver' => $this->driver,
            'host' => $this->host,
            'port' => $this->port,
            'dbname' => $this->database,
            'user' => $this->username,
            'password' => $this->password,
            'charset' => $this->charset,
            'options' => [],
        ];
        $dsn = DatabaseConfig::buildPdoDsn($config);
        if ($this->isPostgresql()) {
            foreach (['application_name', 'gssencmode', 'sslmode', 'sslrootcert', 'sslcert', 'sslkey', 'sslcrl'] as $key) {
                $value = $this->urlOptions[$key] ?? null;
                if (is_string($value) && $value !== '') {
                    $dsn .= ';' . $key . '=' . $value;
                }
            }
            $dsn .= ';connect_timeout=' . $this->connectTimeout;
            // PHP 最低版本已是 8.4，使用按驱动拆分的 PDO 子类常量。
            $options[\Pdo\Pgsql::ATTR_DISABLE_PREPARES] = true;
        } else {
            $options[\PDO::ATTR_TIMEOUT] = $this->connectTimeout;
            $sslCa = $this->urlOptions['ssl_ca'] ?? $this->urlOptions['sslca'] ?? $this->urlOptions['ssl_root_cert'] ?? null;
            if (is_string($sslCa) && $sslCa !== '') {
                $options[\Pdo\Mysql::ATTR_SSL_CA] = $sslCa;
            }
            foreach (['ssl_cert' => \Pdo\Mysql::ATTR_SSL_CERT, 'ssl_key' => \Pdo\Mysql::ATTR_SSL_KEY] as $key => $constant) {
                $path = $this->urlOptions[$key] ?? null;
                if (is_string($path) && $path !== '') {
                    $options[$constant] = $path;
                }
            }
            $verify = $this->urlOptions['ssl_verify_server_cert'] ?? null;
            if (is_string($verify) && in_array(strtolower($verify), ['1', 'true', 'yes', 'on'], true)) {
                $options[\Pdo\Mysql::ATTR_SSL_VERIFY_SERVER_CERT] = true;
            }
        }
        $this->pdo = new \PDO(
            $dsn,
            $this->username,
            $this->password,
            $options,
        );
        $this->metrics?->increment('sandadmin_db_connects_total', ['driver' => $this->driver]);
        $this->metrics?->setGauge('sandadmin_db_connection_open', ['driver' => $this->driver, 'worker_pid' => MetricsRegistry::resolveWorkerPid()], 1.0);
        if ($this->isPostgresql() && $this->charset !== '') {
            if (preg_match('/^[A-Za-z0-9_\-]+$/', $this->charset) !== 1) {
                throw new \RuntimeException('PostgreSQL 字符集配置非法');
            }
            $this->pdo->exec('SET NAMES ' . $this->pdo->quote($this->charset));
        }
        $this->broken = false;
    }

    private function discard(): void
    {
        if ($this->pdo instanceof \PDO) {
            $this->metrics?->increment('sandadmin_db_disconnects_total', ['driver' => $this->driver]);
        }
        $this->metrics?->setGauge('sandadmin_db_connection_open', ['driver' => $this->driver, 'worker_pid' => MetricsRegistry::resolveWorkerPid()], 0.0);
        $this->pdo = null;
        // DBAL 包装经代理跟随当前 PDO，不能因重建物理连接就拆散对象关系；
        // 事务嵌套计数由 assertNoTransaction() 按 DBAL 自己的回滚语义清理。
        $this->broken = false;
    }
}
