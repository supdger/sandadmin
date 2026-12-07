<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Db;

use Doctrine\DBAL\Connection;
use Sandadmin\Infra\Db\Connection\ConnectionLifecycleInterface;
use Sandadmin\Infra\Db\Exception\TransactionResidueException;
use Sandadmin\Infra\Db\Observation\ObservingDriver;
use Sandadmin\Infra\Db\Observation\ObservingPdo;
use Sandadmin\Infra\Db\Observation\SqlObserverInterface;
use Sandadmin\Infra\Log\RequestScope;

/**
 * 单进程数据库连接账本：DBAL 与旧 PDO 接缝共用同一个原生连接。
 * 对象本身可常驻 worker，但连接只在首次使用时在本进程内建立；父进程不会先
 * 建好连接再被 fork 继承。每个请求/任务周期开始调用 beginUse()，第一次取
 * 连接时探活；断线当前操作仍失败，下一次取连接时重建，不假装失败中的事务可继续。
 */
final class ProcessDatabase implements ConnectionLifecycleInterface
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

    /**
     * @param array<array-key, mixed> $databaseConfig 活动数据库连接配置形状
     * @param string $connectionName 观测日志里的有界逻辑连接键，不是 DSN 或凭据
     */
    public function __construct(
        array $databaseConfig,
        private readonly ?SqlObserverInterface $sqlObserver = null,
        private readonly string $connectionName = 'default',
    ) {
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

    /** 显式关闭短生命周期会话；运行期 registry 不调用，CLI 迁移结束必须调用。 */
    public function close(): void
    {
        $dbal = $this->dbal;
        if ($dbal instanceof Connection) {
            $dbal->close();
        }
        $this->dbal = null;
        $this->pdo = null;
        $this->verified = false;
        $this->broken = false;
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
            if ($this->sqlObserver instanceof SqlObserverInterface) {
                $driver = new ObservingDriver($driver, $this->sqlObserver, $this->connectionName, new RequestScope());
            }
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

    /** 注册表统一收尾口径；单连接旧接缝仍调用 assertNoTransaction。 */
    public function assertNoTransactions(): void
    {
        $this->assertNoTransaction();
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

    /** 记录底层异常；只有连接类故障才把连接标记为待重建。 */
    public function noteException(\PDOException $error): void
    {
        if (PdoError::isConnectionFailure($error)) {
            $this->broken = true;
        }
    }

    private function ensureConnected(): void
    {
        if (!$this->pdo instanceof \PDO || $this->broken) {
            $this->connect();
            $this->verified = true;

            return;
        }
        try {
            $statement = $this->pdo instanceof ObservingPdo
                ? $this->pdo->queryUnobserved('SELECT 1')
                : $this->pdo->query('SELECT 1');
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
        }
        $this->pdo = $this->sqlObserver instanceof SqlObserverInterface
            ? new ObservingPdo($dsn, $this->username, $this->password, $options, $this->sqlObserver, $this->connectionName, new RequestScope())
            : new \PDO($dsn, $this->username, $this->password, $options);
        if ($this->isPostgresql() && $this->charset !== '') {
            if (preg_match('/^[A-Za-z0-9_\-]+$/', $this->charset) !== 1) {
                throw new \RuntimeException('PostgreSQL 字符集配置非法');
            }
            $sql = 'SET NAMES ' . $this->pdo->quote($this->charset);
            if ($this->pdo instanceof ObservingPdo) {
                $this->pdo->execUnobserved($sql);
            } else {
                $this->pdo->exec($sql);
            }
        }
        $this->broken = false;
    }

    private function discard(): void
    {
        $this->pdo = null;
        // DBAL 包装经代理跟随当前 PDO，不能因重建物理连接就拆散对象关系；
        // 事务嵌套计数由 assertNoTransaction() 按 DBAL 自己的回滚语义清理。
        $this->broken = false;
    }
}
