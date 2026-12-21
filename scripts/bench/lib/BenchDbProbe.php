<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace SandadminBench;

use PDO;

/** 压测夹具专用数据库探针：只读验证码坐标、计数与演练用断连动作，不改业务数据。 */
final class BenchDbProbe
{
    private readonly PDO $pdo;

    private readonly string $driver;

    public function __construct(string $url)
    {
        $parts = parse_url($url);
        if (!is_array($parts)) {
            throw new \InvalidArgumentException('数据库 URL 不可解析');
        }
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = (string) ($parts['host'] ?? '127.0.0.1');
        $database = trim((string) ($parts['path'] ?? ''), '/');
        $user = rawurldecode((string) ($parts['user'] ?? ''));
        $password = rawurldecode((string) ($parts['pass'] ?? ''));
        if ($database === '') {
            throw new \InvalidArgumentException('数据库 URL 缺少库名');
        }
        if (in_array($scheme, ['pgsql', 'postgres', 'postgresql'], true)) {
            $port = (int) ($parts['port'] ?? 5432);
            $this->driver = 'pgsql';
            $dsn = 'pgsql:host=' . $host . ';port=' . $port . ';dbname=' . $database;
        } elseif (in_array($scheme, ['mysql', 'mysqli'], true)) {
            $port = (int) ($parts['port'] ?? 3306);
            $this->driver = 'mysql';
            $dsn = 'mysql:host=' . $host . ';port=' . $port . ';dbname=' . $database . ';charset=utf8mb4';
        } else {
            throw new \InvalidArgumentException('数据库 URL 只支持 pgsql/mysql');
        }
        $this->pdo = new PDO($dsn, $user, $password, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_TIMEOUT => 3,
        ]);
    }

    public function driver(): string
    {
        return $this->driver;
    }

    /** @return list<int> */
    public function captchaPoints(string $captchaKey): array
    {
        $statement = $this->pdo->prepare('SELECT centers_json FROM sand_system_login_captcha WHERE captcha_key = ? ORDER BY id DESC LIMIT 1');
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

    public function tableCount(string $table): int
    {
        if (preg_match('/\A[a-z][a-z0-9_]*\z/', $table) !== 1) {
            throw new \InvalidArgumentException('表名非法');
        }

        return (int) $this->pdo->query('SELECT COUNT(*) FROM ' . $table)->fetchColumn();
    }

    /** @return array<string, int|null> */
    public function idEvidence(): array
    {
        $evidence = [];
        foreach (['sand_system_role' => 'role_max_id', 'sand_system_login_captcha' => 'captcha_max_id', 'sand_system_session' => 'session_max_id'] as $table => $key) {
            try {
                $value = $this->pdo->query('SELECT MAX(id) FROM ' . $table)->fetchColumn();
                $evidence[$key] = is_numeric($value) ? (int) $value : null;
            } catch (\Throwable) {
                $evidence[$key] = null;
            }
        }

        return $evidence;
    }

    /** 断连演练：切断除当前管理连接外、同库的全部客户端连接。 */
    public function terminateClientConnections(): int
    {
        if ($this->driver === 'pgsql') {
            $statement = $this->pdo->query(
                'SELECT COUNT(*) FROM ('
                . 'SELECT pg_terminate_backend(pid) AS terminated FROM pg_stat_activity '
                . 'WHERE pid <> pg_backend_pid() AND datname = current_database()'
                . ') AS terminated_connections WHERE terminated',
            );

            return (int) $statement->fetchColumn();
        }
        $ids = [];
        foreach ($this->pdo->query('SELECT id FROM information_schema.processlist WHERE db = DATABASE() AND id <> CONNECTION_ID()')->fetchAll(PDO::FETCH_COLUMN) as $id) {
            if (is_numeric($id)) {
                $ids[] = (int) $id;
            }
        }
        $killed = 0;
        foreach ($ids as $id) {
            try {
                $this->pdo->exec('KILL ' . $id);
                $killed++;
            } catch (\Throwable) {
                // 连接可能已自然退出；以最终 HTTP 恢复结果为准。
            }
        }

        return $killed;
    }

    /** @return array<string, int> */
    public function installationEvidence(): array
    {
        return [
            'users' => $this->tableCount('sand_system_user'),
            'roles' => $this->tableCount('sand_system_role'),
            'migrations' => $this->tableCount('sand_system_schema_migration'),
        ];
    }

    public function userCount(string $username): int
    {
        $statement = $this->pdo->prepare('SELECT COUNT(*) FROM sand_system_user WHERE username = ?');
        $statement->execute([$username]);

        return (int) $statement->fetchColumn();
    }

    /** @return array{rows:int,distinct_ids:int,max_id:int|null} */
    public function idShape(string $table): array
    {
        if (preg_match('/\A[a-z][a-z0-9_]*\z/', $table) !== 1) {
            throw new \InvalidArgumentException('表名非法');
        }
        $row = $this->pdo->query('SELECT COUNT(*) AS rows_count, COUNT(DISTINCT id) AS distinct_count, MAX(id) AS max_id FROM ' . $table)->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return ['rows' => 0, 'distinct_ids' => 0, 'max_id' => null];
        }

        return [
            'rows' => (int) $row['rows_count'],
            'distinct_ids' => (int) $row['distinct_count'],
            'max_id' => is_numeric($row['max_id']) ? (int) $row['max_id'] : null,
        ];
    }
}
