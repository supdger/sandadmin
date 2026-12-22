<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace SandadminPerf;

use PDO;

/** 压测数据库探针：只读取验证码坐标和执行受控断连，不改业务数据。PDO  lazy 建立，避免 fork 后共享连接。 */
final class DbProbe
{
    private ?PDO $pdo = null;

    private readonly string $driver;

    private readonly string $dsn;

    private readonly string $user;

    private readonly string $password;

    private readonly string $host;

    private readonly int $port;

    private readonly string $database;

    public function __construct(string $url)
    {
        $parts = parse_url($url);
        if (!is_array($parts)) {
            throw new \InvalidArgumentException('数据库 URL 不可解析');
        }
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $this->host = strtolower(trim((string) ($parts['host'] ?? '127.0.0.1'), "[] \t\n\r\0\x0B"));
        $this->database = trim((string) ($parts['path'] ?? ''), '/');
        $this->user = rawurldecode((string) ($parts['user'] ?? ''));
        $this->password = rawurldecode((string) ($parts['pass'] ?? ''));
        if ($this->database === '') {
            throw new \InvalidArgumentException('数据库 URL 缺少库名');
        }
        if (in_array($scheme, ['pgsql', 'postgres', 'postgresql'], true)) {
            $this->port = (int) ($parts['port'] ?? 5432);
            $this->driver = 'pgsql';
            $this->dsn = 'pgsql:host=' . $this->host . ';port=' . $this->port . ';dbname=' . $this->database;
        } elseif (in_array($scheme, ['mysql', 'mysql84', 'mysqli'], true)) {
            $this->port = (int) ($parts['port'] ?? 3306);
            $this->driver = 'mysql';
            $this->dsn = 'mysql:host=' . $this->host . ';port=' . $this->port . ';dbname=' . $this->database . ';charset=utf8mb4';
        } else {
            throw new \InvalidArgumentException('数据库 URL 只支持 pgsql/mysql');
        }
    }

    public function driver(): string
    {
        return $this->driver;
    }

    /** @return array{driver:string,host:string,port:int,database:string} */
    public function endpoint(): array
    {
        return ['driver' => $this->driver, 'host' => $this->host, 'port' => $this->port, 'database' => $this->database];
    }

    /** 建连核验隔离库可达；只在正式实测门禁中调用。 */
    public function ping(): void
    {
        $this->connection()->query('SELECT 1');
    }

    /** @return list<int> */
    public function captchaPoints(string $captchaKey): array
    {
        $statement = $this->connection()->prepare('SELECT centers_json FROM sand_system_login_captcha WHERE captcha_key = ? ORDER BY id DESC LIMIT 1');
        $statement->execute([$captchaKey]);
        $raw = $statement->fetchColumn();
        $decoded = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($decoded)) {
            throw new \RuntimeException('验证码服务端坐标不可读');
        }
        $points = [];
        foreach ($decoded as $value) {
            if (!is_numeric($value)) {
                throw new \RuntimeException('验证码服务端坐标形状非法');
            }
            $points[] = (int) $value;
        }

        return $points;
    }

    /** 断连演练：切断除当前管理连接外、同库的全部客户端连接。 */
    public function terminateClientConnections(): int
    {
        if ($this->driver === 'pgsql') {
            $statement = $this->connection()->query(
                'SELECT COUNT(*) FROM ('
                . 'SELECT pg_terminate_backend(pid) AS terminated FROM pg_stat_activity '
                . 'WHERE pid <> pg_backend_pid() AND datname = current_database()'
                . ') AS terminated_connections WHERE terminated',
            );

            return (int) $statement->fetchColumn();
        }
        $ids = [];
        foreach ($this->connection()->query('SELECT id FROM information_schema.processlist WHERE db = DATABASE() AND id <> CONNECTION_ID()')->fetchAll(PDO::FETCH_COLUMN) as $id) {
            if (is_numeric($id)) {
                $ids[] = (int) $id;
            }
        }
        $killed = 0;
        foreach ($ids as $id) {
            try {
                $this->connection()->exec('KILL ' . $id);
                $killed++;
            } catch (\Throwable) {
                // 连接可能已自然退出；以最终 HTTP 恢复结果为准。
            }
        }

        return $killed;
    }

    private function connection(): PDO
    {
        if (!$this->pdo instanceof PDO) {
            $this->pdo = new PDO($this->dsn, $this->user, $this->password, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_TIMEOUT => 3,
            ]);
        }

        return $this->pdo;
    }
}
