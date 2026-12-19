<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace plugin\sandadmin\app\command;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PDO;
use Sandadmin\Infra\Db\DatabaseTransport;
use Sandadmin\Infra\Db\DatabaseUrlParser;
use Sandadmin\Module\Auth\AdminInitializer;

/** sand:install 与 sand:doctor 共用的安装期环境读写。 */
final class InstallEnvironment
{
    public const DEFAULT_PORT = 8791;

    /** @var list<string> */
    private const REQUIRED_ENV_KEYS = [
        'APP_ENV',
        'APP_DEBUG',
        'DB_TYPE',
        'DB_HOST',
        'DB_PORT',
        'DB_NAME',
        'DB_USER',
        'DB_CURSOR_HMAC_KEY',
        'SAND_CRYPTO_KEY',
        'SAND_SITE_ORIGIN',
        'SANDADMIN_SERVER_PORT',
        'SAND_IDGEN_ALLOCATION_MODE',
    ];

    public static function serverRoot(): string
    {
        return dirname(__DIR__, 4);
    }

    public static function envPath(): string
    {
        return self::serverRoot() . '/.env';
    }

    /**
     * 只解析安装器需要的 KEY=VALUE 形状；不支持多行值与 shell 展开。
     *
     * @return array<string, string>
     */
    public static function parseEnvFile(string $file): array
    {
        if (!is_file($file)) {
            return [];
        }
        $lines = file($file, FILE_IGNORE_NEW_LINES);
        if ($lines === false) {
            throw new \RuntimeException('无法读取 .env 文件');
        }
        $values = [];
        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }
            if (str_starts_with($line, 'export ')) {
                $line = trim(substr($line, 7));
            }
            if (preg_match('/^([A-Za-z_][A-Za-z0-9_]*)\s*=\s*(.*)$/', $line, $match) !== 1) {
                continue;
            }
            $value = trim($match[2]);
            if (preg_match('/^"((?:\\\\.|[^"\\\\])*)"\\s*(?:#.*)?$/s', $value, $quoted) === 1) {
                $value = stripcslashes($quoted[1]);
            } elseif (preg_match("/^'([^']*)'\\s*(?:#.*)?$/s", $value, $quoted) === 1) {
                $value = $quoted[1];
            } else {
                $comment = strpos($value, ' #');
                if ($comment !== false) {
                    $value = rtrim(substr($value, 0, $comment));
                }
            }
            $values[$match[1]] = $value;
        }

        return $values;
    }

    /**
     * @param array<string, string> $database
     * @return array<string, string>
     */
    public static function defaultEnv(array $database): array
    {
        $port = (string) self::DEFAULT_PORT;
        $type = self::normalizeDbType($database['DB_TYPE'] ?? 'pgsql');

        return [
            'APP_ENV' => 'local',
            'APP_DEBUG' => 'false',
            'SANDADMIN_SERVER_PORT' => $port,
            'SANDADMIN_WEB_WORKERS' => '1',
            'SANDADMIN_TASK_WORKERS' => '1',
            'SANDADMIN_CACHE_MAINTENANCE_WORKERS' => '1',
            'SANDADMIN_INSTANCES' => '1',
            'SAND_SITE_ORIGIN' => 'http://127.0.0.1:' . $port,
            'SAND_CSRF_HEADER_NAME' => 'X-Requested-With',
            'SAND_CSRF_HEADER_VALUE' => 'XMLHttpRequest',
            'DB_TYPE' => $type,
            'DB_HOST' => $database['DB_HOST'] ?? '127.0.0.1',
            'DB_PORT' => $database['DB_PORT'] ?? ($type === 'mysql' ? '3306' : '5432'),
            'DB_CONNECT_TIMEOUT' => '2',
            'DB_NAME' => $database['DB_NAME'] ?? 'sandadmin',
            'DB_USER' => $database['DB_USER'] ?? 'sandadmin',
            'DB_PASSWORD' => $database['DB_PASSWORD'] ?? '',
            'DB_TLS_MODE' => $database['DB_TLS_MODE'] ?? '',
            'DB_TLS_CA' => $database['DB_TLS_CA'] ?? '',
            'DB_TLS_CERT' => $database['DB_TLS_CERT'] ?? '',
            'DB_TLS_KEY' => $database['DB_TLS_KEY'] ?? '',
            'DB_PREFIX' => '',
            'DB_CONNECTION_MODE' => 'direct',
            'DB_ALLOW_INSECURE_TRANSPORT' => 'false',
            'DB_CURSOR_HMAC_KEY' => base64_encode(random_bytes(32)),
            'CACHE_MODE' => 'file',
            'SESSION_DRIVER' => 'file',
            'SAND_RATE_LIMIT_DRIVER' => 'db',
            'SAND_CRYPTO_KEY' => 'v1=' . base64_encode(random_bytes(32)),
            'SAND_IDGEN_ALLOCATION_MODE' => 'standalone',
        ];
    }

    /** @param array<string, string> $values */
    public static function renderEnv(array $values): string
    {
        $lines = [
            '# SandAdmin 单机最小安装配置；含密钥，勿提交、勿截图、勿发到群里。',
            '# 生成后可手工编辑；改完重新执行 php webman sand:doctor。',
        ];
        foreach ($values as $key => $value) {
            $lines[] = $key . '=' . self::quoteValue($value);
        }

        return implode("\n", $lines) . "\n";
    }

    /**
     * 先写同目录临时文件再原子替换：其他本机用户在任何时刻都读不到新建密钥文件。
     * 重配置时保留原属主，避免安装者和服务账号不同导致 0600 配置反而不可读。
     *
     * @param array<string, string> $values
     */
    public static function writeEnvFile(array $values): void
    {
        $path = self::envPath();
        $existingOwner = null;
        $existingGroup = null;
        if (is_file($path)) {
            $owner = fileowner($path);
            $group = filegroup($path);
            $existingOwner = $owner === false ? null : $owner;
            $existingGroup = $group === false ? null : $group;
        }
        $temporary = $path . '.tmp-' . bin2hex(random_bytes(8));
        try {
            $oldUmask = umask(0077);
            try {
                $written = file_put_contents($temporary, self::renderEnv($values), LOCK_EX);
            } finally {
                umask($oldUmask);
            }
            if ($written === false) {
                throw new \RuntimeException('写临时配置失败');
            }
            if (!chmod($temporary, 0600)) {
                throw new \RuntimeException('临时配置权限收紧失败');
            }
            if ($existingOwner !== null && function_exists('posix_geteuid')) {
                $operator = posix_geteuid();
                if ($operator !== $existingOwner) {
                    if ($operator !== 0) {
                        throw new \RuntimeException('现有 server/.env 属于 UID ' . $existingOwner . '；请用该服务账号或 root 重跑，避免服务读不到配置');
                    }
                    if (!@chown($temporary, $existingOwner)) {
                        throw new \RuntimeException('保留 server/.env 原属主失败');
                    }
                    if ($existingGroup !== null && !@chgrp($temporary, $existingGroup)) {
                        throw new \RuntimeException('保留 server/.env 原属组失败');
                    }
                }
            }
            if (!rename($temporary, $path)) {
                throw new \RuntimeException('替换 server/.env 失败');
            }
        } catch (\Throwable $error) {
            if (is_file($temporary)) {
                @unlink($temporary);
            }
            throw $error;
        }
    }

    /** @return list<string> */
    public static function requiredEnvKeys(): array
    {
        return self::REQUIRED_ENV_KEYS;
    }

    /**
     * @param array<string, string> $values
     * @return list<string>
     */
    public static function envProblems(array $values): array
    {
        $problems = [];
        foreach (self::REQUIRED_ENV_KEYS as $key) {
            if (!array_key_exists($key, $values) || trim($values[$key]) === '') {
                $problems[] = "缺少 {$key}";
            }
        }
        foreach (['DB_HOST', 'DB_PORT', 'DB_NAME', 'DB_USER'] as $key) {
            if (($values[$key] ?? '') !== '' && in_array(strtolower($values[$key]), ['change-me', 'changeme', 'password'], true)) {
                $problems[] = "{$key} 仍是占位值";
            }
        }
        if (isset($values['DB_PORT']) && preg_match('/^[1-9][0-9]{0,4}$/', $values['DB_PORT']) !== 1) {
            $problems[] = 'DB_PORT 不是合法端口';
        }
        if (isset($values['SANDADMIN_SERVER_PORT']) && preg_match('/^[1-9][0-9]{0,4}$/', $values['SANDADMIN_SERVER_PORT']) !== 1) {
            $problems[] = 'SANDADMIN_SERVER_PORT 不是合法端口';
        }
        if (($values['DB_TYPE'] ?? '') !== '' && !in_array(self::normalizeDbType($values['DB_TYPE']), ['pgsql', 'mysql'], true)) {
            $problems[] = 'DB_TYPE 只支持 pgsql 或 mysql';
        }
        foreach (['DB_CURSOR_HMAC_KEY', 'SAND_CRYPTO_KEY'] as $key) {
            $raw = $values[$key] ?? '';
            $secret = str_starts_with($raw, 'v1=') ? substr($raw, 3) : $raw;
            if ($raw !== '') {
                $decoded = base64_decode($secret, true);
                if ($decoded === false || strlen($decoded) !== 32) {
                    $problems[] = "{$key} 必须是 base64 编码的 32 字节随机值";
                }
            }
        }
        if (($values['SAND_CRYPTO_KEY'] ?? '') !== '' && !str_starts_with($values['SAND_CRYPTO_KEY'], 'v1=')) {
            $problems[] = 'SAND_CRYPTO_KEY 必须使用 v1= 前缀';
        }
        $problems = array_merge($problems, self::idgenProblems($values));

        return array_values(array_unique($problems));
    }

    /**
     * 与 IdGeneratorGuard 启动守卫保持同口径的发号配置校验。
     *
     * @param array<string, string> $values
     * @return list<string>
     */
    private static function idgenProblems(array $values): array
    {
        $problems = [];
        $mode = trim($values['SAND_IDGEN_ALLOCATION_MODE'] ?? '');
        if ($mode === '') {
            return $problems;
        }
        if (!in_array($mode, ['standalone', 'fixed', 'lease'], true)) {
            $problems[] = 'SAND_IDGEN_ALLOCATION_MODE 只支持 standalone、fixed 或 lease';

            return $problems;
        }
        $appEnv = strtolower(trim($values['APP_ENV'] ?? ''));
        $isProduction = in_array($appEnv, ['production', 'prod'], true);
        if ($mode === 'standalone') {
            if ($isProduction) {
                $problems[] = '生产环境禁止使用 SAND_IDGEN_ALLOCATION_MODE=standalone，请改配 fixed 或 lease 并接入独立见证';
            }
            if (trim($values['SANDADMIN_INSTANCES'] ?? '') !== '1') {
                $problems[] = 'SAND_IDGEN_ALLOCATION_MODE=standalone 要求 SANDADMIN_INSTANCES=1';
            }
            foreach ([
                'SAND_IDGEN_DOMAIN_KEY',
                'SAND_IDGEN_DEPLOYMENT_KEY',
                'SAND_IDGEN_NODE_RANGE',
                'SAND_IDGEN_NODE_ID',
                'SAND_IDGEN_REGISTRY_URL',
                'SAND_IDGEN_WITNESS_URL',
                'SAND_IDGEN_WITNESS_CA',
                'SAND_IDGEN_WITNESS_CERT',
                'SAND_IDGEN_WITNESS_KEY',
                'SAND_IDGEN_PRODUCTION_EVIDENCE',
            ] as $clusterKey) {
                if (trim($values[$clusterKey] ?? '') !== '') {
                    $problems[] = "SAND_IDGEN_ALLOCATION_MODE=standalone 禁止混配 {$clusterKey}";
                }
            }

            return $problems;
        }

        foreach ([
            'SAND_IDGEN_DOMAIN_KEY',
            'SAND_IDGEN_DEPLOYMENT_KEY',
            'SAND_IDGEN_NODE_RANGE',
            'SAND_IDGEN_MAX_CLOCK_BACKWARDS_MS',
            'SAND_IDGEN_REGISTRY_URL',
            'SAND_IDGEN_WITNESS_URL',
            'SAND_IDGEN_WITNESS_CA',
            'SAND_IDGEN_WITNESS_CERT',
            'SAND_IDGEN_WITNESS_KEY',
        ] as $required) {
            if (trim($values[$required] ?? '') === '') {
                $problems[] = "{$mode} 发号模式缺少 {$required}";
            }
        }
        if ($mode === 'fixed' && trim($values['SAND_IDGEN_NODE_ID'] ?? '') === '') {
            $problems[] = 'fixed 发号模式缺少 SAND_IDGEN_NODE_ID';
        }
        if ($mode === 'lease' && trim($values['SAND_IDGEN_NODE_ID'] ?? '') !== '') {
            $problems[] = 'lease 发号模式禁止填写 SAND_IDGEN_NODE_ID';
        }
        if ($isProduction && trim($values['SAND_IDGEN_PRODUCTION_EVIDENCE'] ?? '') === '') {
            $problems[] = '生产发号模式缺少 SAND_IDGEN_PRODUCTION_EVIDENCE';
        }

        return $problems;
    }

    public static function normalizeDbType(string $type): string
    {
        $normalized = str_replace('-', '_', strtolower(trim($type)));
        if (in_array($normalized, ['mysql', 'mysqli', 'pdo_mysql'], true)) {
            return 'mysql';
        }
        if (in_array($normalized, ['pgsql', 'postgres', 'postgresql', 'pdo_pgsql'], true)) {
            return 'pgsql';
        }

        return $normalized;
    }

    /**
     * @param array<string, string> $values
     */
    public static function connectDatabase(#[\SensitiveParameter] array $values): PDO
    {
        $transport = self::databaseTransport($values);
        $config = $transport->config();

        return new PDO($transport->dsn(), $config['user'], $config['password'], $transport->pdoOptions());
    }

    /**
     * 创建 Doctrine DBAL 连接，供 sand:install 复用内核领域服务（如 AdminInitializer）。
     *
     * @param array<string, string> $values
     */
    public static function connectDbal(#[\SensitiveParameter] array $values): Connection
    {
        return DriverManager::getConnection(DatabaseUrlParser::parse(self::databaseUrl($values)));
    }

    /**
     * 迁移执行器用的无明文输出 DSN 字符串；调用方不得打印它。
     *
     * @param array<string, string> $values
     */
    public static function databaseUrl(array $values): string
    {
        $type = self::normalizeDbType($values['DB_TYPE'] ?? 'pgsql');
        $host = $values['DB_HOST'] ?? '';
        if (str_contains($host, ':') && !str_starts_with($host, '[')) {
            $host = '[' . $host . ']';
        }
        $url = sprintf(
            '%s://%s:%s@%s:%d/%s',
            $type,
            rawurlencode($values['DB_USER'] ?? ''),
            rawurlencode($values['DB_PASSWORD'] ?? ''),
            $host,
            (int) ($values['DB_PORT'] ?? 0),
            rawurlencode($values['DB_NAME'] ?? ''),
        );

        $transport = self::databaseTransport($values);
        $tls = $transport->tls();
        $query = [];
        if ($type === 'pgsql') {
            $query['sslmode'] = $tls['mode'];
            $query['gssencmode'] = 'disable';
            if ($tls['mode'] === 'verify-full') {
                $query['sslrootcert'] = (string) $tls['ca'];
                if ($tls['cert'] !== null && $tls['key'] !== null) {
                    $query['sslcert'] = $tls['cert'];
                    $query['sslkey'] = $tls['key'];
                }
            }
        } elseif ($type === 'mysql') {
            $query['ssl_verify_server_cert'] = $tls['mode'] === 'verify-full' ? '1' : '0';
            if ($tls['mode'] === 'verify-full') {
                $query['ssl_ca'] = (string) $tls['ca'];
                if ($tls['cert'] !== null && $tls['key'] !== null) {
                    $query['ssl_cert'] = $tls['cert'];
                    $query['ssl_key'] = $tls['key'];
                }
            }
        }
        if ($query !== []) {
            // Doctrine DsnParser 先 rawurldecode 整个 query，parse_str 又解一次；
            // 这里先预编码一层，保证 TLS 路径里的 +、空格等字符 round-trip 后不变形。
            $encodedQuery = [];
            foreach ($query as $key => $value) {
                $encodedQuery[$key] = rawurlencode((string) $value);
            }
            $url .= '?' . http_build_query($encodedQuery, '', '&', PHP_QUERY_RFC3986);
        }

        return $url;
    }

    /**
     * 安装期连接与迁移 URL 共用同一份 DatabaseTransport 判定，避免预检通、启动失败。
     *
     * @param array<string, string> $values
     * @return DatabaseTransport
     */
    private static function databaseTransport(array $values): DatabaseTransport
    {
        $type = self::normalizeDbType($values['DB_TYPE'] ?? 'pgsql');
        if (!in_array($type, ['pgsql', 'mysql'], true)) {
            throw new \InvalidArgumentException('DB_TYPE 只支持 pgsql 或 mysql');
        }
        if ($type === 'mysql' && !extension_loaded('pdo_mysql')) {
            throw new \RuntimeException('当前 PHP 缺少 pdo_mysql 扩展');
        }
        if ($type === 'pgsql' && !extension_loaded('pdo_pgsql')) {
            throw new \RuntimeException('当前 PHP 缺少 pdo_pgsql 扩展');
        }
        $timeout = trim($values['DB_CONNECT_TIMEOUT'] ?? '2');
        $config = [
            'driver' => $type,
            'host' => $values['DB_HOST'] ?? '',
            'port' => (int) ($values['DB_PORT'] ?? 0),
            'database' => $values['DB_NAME'] ?? '',
            'username' => $values['DB_USER'] ?? '',
            'password' => $values['DB_PASSWORD'] ?? '',
            'charset' => $type === 'mysql' ? 'utf8mb4' : 'utf8',
            'connect_timeout' => preg_match('/^[1-5]$/', $timeout) === 1 ? (int) $timeout : 2,
            'app_env' => $values['APP_ENV'] ?? 'local',
            'connection_mode' => $values['DB_CONNECTION_MODE'] ?? 'direct',
            'allow_insecure_transport' => in_array(strtolower($values['DB_ALLOW_INSECURE_TRANSPORT'] ?? ''), ['1', 'true', 'yes', 'on'], true),
            'insecure_transport_ref' => $values['DB_INSECURE_TRANSPORT_REF'] ?? '',
            'tls' => [
                'mode' => $values['DB_TLS_MODE'] ?? '',
                'ca' => $values['DB_TLS_CA'] ?? '',
                'cert' => $values['DB_TLS_CERT'] ?? '',
                'key' => $values['DB_TLS_KEY'] ?? '',
            ],
        ];

        return DatabaseTransport::fromConfig($config, $values['APP_ENV'] ?? 'local');
    }

    public static function generatePassword(): string
    {
        return AdminInitializer::generatePassword();
    }

    public static function portAvailable(int $port): ?bool
    {
        if (!function_exists('socket_create')) {
            return null;
        }
        $socket = @socket_create(AF_INET, SOCK_STREAM, SOL_TCP);
        if ($socket === false) {
            return false;
        }
        @socket_set_option($socket, SOL_SOCKET, SO_REUSEADDR, 1);
        $available = @socket_bind($socket, '0.0.0.0', $port);
        socket_close($socket);

        return $available;
    }

    private static function quoteValue(string $value): string
    {
        return '"' . str_replace(['\\', '"', '$', "\n", "\r"], ['\\\\', '\\"', '\\$', '\\n', '\\r'], $value) . '"';
    }
}
