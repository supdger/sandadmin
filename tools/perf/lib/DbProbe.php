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

    /**
     * 断连演练：只切断已核验 Webman worker 当前持有的数据库 TCP 会话。
     * 连接标记是 worker /proc fd → socket inode → 客户端地址 + ephemeral port 的精确绑定；
     * 同库其他客户端即使同用户、同主机，也不会被误杀。
     *
     * @param list<int> $workerPids
     */
    public function terminateClientConnections(array $workerPids): int
    {
        $clientEndpoints = self::workerClientEndpoints($workerPids, $this->port, $this->host);
        if ($clientEndpoints === []) {
            return 0;
        }
        $clientKeys = array_map(
            static fn (array $endpoint): string => $endpoint['host'] . '|' . $endpoint['port'],
            $clientEndpoints,
        );
        if ($this->driver === 'pgsql') {
            $placeholders = implode(',', array_fill(0, count($clientKeys), '?'));
            $statement = $this->connection()->prepare(
                'SELECT COUNT(*) FROM ('
                . 'SELECT pg_terminate_backend(pid) AS terminated FROM pg_stat_activity '
                . 'WHERE pid <> pg_backend_pid() AND datname = current_database() '
                . 'AND host(client_addr) || \'|\' || client_port::text IN (' . $placeholders . ')'
                . ') AS terminated_connections WHERE terminated',
            );
            $statement->execute(array_values($clientKeys));

            return (int) $statement->fetchColumn();
        }
        $rows = $this->connection()->query('SELECT id, HOST FROM information_schema.processlist WHERE db = DATABASE() AND id <> CONNECTION_ID()')->fetchAll(PDO::FETCH_ASSOC);
        $killed = 0;
        foreach (self::mysqlWorkerProcessIds($rows, $clientKeys) as $id) {
            try {
                $this->connection()->exec('KILL ' . $id);
                $killed++;
            } catch (\Throwable) {
                // 连接可能已自然退出；以最终 HTTP 恢复结果为准。
            }
        }

        return $killed;
    }

    /**
     * @internal 拆出纯过滤逻辑，便于单测验证同库无关客户端不会被误选。
     * @param array<int,mixed> $rows
     * @param list<string> $clientKeys 客户端标记，格式为 host|port
     * @return list<int>
     */
    public static function mysqlWorkerProcessIds(array $rows, array $clientKeys): array
    {
        $ids = [];
        $keysByPort = [];
        foreach ($clientKeys as $clientKey) {
            $separator = strrpos((string) $clientKey, '|');
            if ($separator === false) {
                continue;
            }
            $keyHost = substr((string) $clientKey, 0, $separator);
            $keyPort = (int) substr((string) $clientKey, $separator + 1);
            if (in_array($keyHost, ['127.0.0.1', '::1'], true) && $keyPort > 0) {
                $keysByPort[$keyPort][(string) $clientKey] = true;
            }
        }
        $ambiguousRows = [];
        foreach ($rows as $row) {
            if (!is_array($row) || !is_numeric($row['id'] ?? null) || !is_string($row['HOST'] ?? null)) {
                continue;
            }
            $separator = strrpos($row['HOST'], ':');
            if ($separator === false) {
                continue;
            }
            $clientHost = strtolower(trim(substr($row['HOST'], 0, $separator), "[] \t\n\r\0\x0B"));
            $clientPort = (int) substr($row['HOST'], $separator + 1);
            if (in_array($clientHost, ['localhost', 'localhost.localdomain'], true)) {
                $ambiguousRows[$clientPort][] = (int) $row['id'];
                continue;
            }
            foreach (self::clientHostAliases($clientHost) as $hostAlias) {
                if (in_array($hostAlias . '|' . $clientPort, $clientKeys, true)) {
                    $ids[] = (int) $row['id'];
                    break;
                }
            }
        }
        foreach ($ambiguousRows as $clientPort => $rowIds) {
            $keyCount = count($keysByPort[$clientPort] ?? []);
            if (count($rowIds) === 1 && $keyCount === 1) {
                $ids[] = $rowIds[0];
            }
        }

        return array_values(array_unique($ids));
    }

    /** @return list<string> */
    private static function clientHostAliases(string $host): array
    {
        if (in_array($host, ['localhost', 'localhost.localdomain'], true)) {
            return ['127.0.0.1', '::1'];
        }
        $packed = @inet_pton($host);
        if (is_string($packed)) {
            $canonical = @inet_ntop($packed);
            if (is_string($canonical)) {
                return [strtolower($canonical)];
            }
        }

        return [$host];
    }

    /**
     * 反查一组本机进程当前持有的、连向指定远端地址/端口的 TCP 客户端本地地址和端口。
     * 只读 /proc，不杀进程；无法确认的进程静默跳过，调用侧以 0 次切断 fail-closed。
     *
     * @param list<int> $workerPids
     * @param string $remoteHost 传入时同时校验远端地址，避免同端口其他服务造成误配
     * @return list<array{host:string,port:int}>
     */
    public static function workerClientEndpoints(array $workerPids, int $remotePort, string $remoteHost = ''): array
    {
        if ($remotePort < 1 || $remotePort > 65535) {
            return [];
        }
        $remoteHosts = self::remoteAddressCandidates($remoteHost);
        if ($remoteHost !== '' && $remoteHosts === []) {
            return [];
        }
        $socketInodes = [];
        foreach (array_unique($workerPids) as $pid) {
            $pid = (int) $pid;
            if ($pid < 1) {
                continue;
            }
            $fdDir = '/proc/' . $pid . '/fd';
            $fds = is_dir($fdDir) ? scandir($fdDir) : false;
            if (!is_array($fds)) {
                continue;
            }
            foreach ($fds as $fd) {
                if ($fd === '.' || $fd === '..') {
                    continue;
                }
                $link = @readlink($fdDir . '/' . $fd);
                if (is_string($link) && preg_match('/\Asocket:\[(\d+)\]\z/', $link, $matches) === 1) {
                    $socketInodes[(int) $matches[1]] = true;
                }
            }
        }
        if ($socketInodes === []) {
            return [];
        }
        $endpoints = [];
        foreach (['/proc/net/tcp', '/proc/net/tcp6'] as $table) {
            $lines = is_file($table) ? file($table, FILE_IGNORE_NEW_LINES) : false;
            if (!is_array($lines)) {
                continue;
            }
            foreach (array_slice($lines, 1) as $line) {
                $fields = preg_split('/\s+/', trim((string) $line));
                if (!is_array($fields) || count($fields) < 10 || !is_numeric($fields[9])) {
                    continue;
                }
                $inode = (int) $fields[9];
                if (!isset($socketInodes[$inode])) {
                    continue;
                }
                $remote = explode(':', (string) $fields[2]);
                $local = explode(':', (string) $fields[1]);
                if (count($remote) !== 2 || count($local) !== 2 || (int) hexdec($remote[1]) !== $remotePort) {
                    continue;
                }
                if ($remoteHosts !== []) {
                    $remoteAddress = self::procAddressToIp($remote[0]);
                    if ($remoteAddress === null || !in_array($remoteAddress, $remoteHosts, true)) {
                        continue;
                    }
                }
                $localAddress = self::procAddressToIp($local[0]);
                $clientPort = (int) hexdec($local[1]);
                if ($localAddress !== null && $clientPort > 0) {
                    $key = $localAddress . '|' . $clientPort;
                    $endpoints[$key] = ['host' => $localAddress, 'port' => $clientPort];
                }
            }
        }

        return array_values($endpoints);
    }

    /**
     * @param list<int> $workerPids
     * @return list<int>
     */
    public static function workerClientPorts(array $workerPids, int $remotePort, string $remoteHost = ''): array
    {
        $ports = [];
        foreach (self::workerClientEndpoints($workerPids, $remotePort, $remoteHost) as $endpoint) {
            $ports[$endpoint['port']] = $endpoint['port'];
        }

        return array_values($ports);
    }

    /** @return list<string> */
    private static function remoteAddressCandidates(string $host): array
    {
        $host = strtolower(trim($host, "[] \t\n\r\0\x0B"));
        if ($host === '') {
            return [];
        }
        if (in_array($host, ['localhost', 'localhost.localdomain'], true)) {
            return ['127.0.0.1', '::1'];
        }
        $packed = @inet_pton($host);
        if (is_string($packed)) {
            $canonical = @inet_ntop($packed);
            return is_string($canonical) ? [strtolower($canonical)] : [];
        }
        $ipv4 = gethostbyname($host);
        if ($ipv4 !== $host && filter_var($ipv4, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            return [strtolower($ipv4)];
        }

        return [];
    }

    private static function procAddressToIp(string $hexAddress): ?string
    {
        if (preg_match('/\A[0-9A-Fa-f]{8}\z/', $hexAddress) === 1) {
            $bytes = array_reverse(str_split($hexAddress, 2));

            return implode('.', array_map(static fn (string $byte): int => (int) hexdec($byte), $bytes));
        }
        if (preg_match('/\A[0-9A-Fa-f]{32}\z/', $hexAddress) !== 1) {
            return null;
        }
        $converted = '';
        foreach (str_split($hexAddress, 8) as $word) {
            $bytes = array_reverse(str_split($word, 2));
            $converted .= implode('', $bytes);
        }
        $packed = hex2bin($converted);
        if (!is_string($packed)) {
            return null;
        }
        $ip = @inet_ntop($packed);

        return is_string($ip) ? strtolower($ip) : null;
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
