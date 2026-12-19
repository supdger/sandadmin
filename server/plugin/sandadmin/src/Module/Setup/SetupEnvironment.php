<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Setup;

use PDO;
use Sandadmin\Application\Error\ErrorText;
use Sandadmin\Application\Security\CsrfConfig;
use Sandadmin\Infra\Db\DatabaseTransport;
use Sandadmin\Infra\Db\DatabaseUrlParser;

/**
 * 安装期环境读写与数据库连接。内核不能反向依赖命令行装配层；
 * 这里与 sand:install 保持同一批键名和连接判定，但不改变命令行实现。
 */
final class SetupEnvironment
{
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
            throw new \RuntimeException('setup_env_unreadable');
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
     * @param array<string, string> $existing 已有的部署设置；数据库键仍以向导输入为准
     * @return array<string, string>
     */
    public static function defaultEnv(array $database, array $existing = [], ?string $siteOrigin = null): array
    {
        $port = '8791';
        $type = self::normalizeDbType($database['DB_TYPE'] ?? 'pgsql');

        $values = [
            'APP_ENV' => 'local',
            'APP_DEBUG' => 'false',
            'SANDADMIN_SERVER_PORT' => $port,
            // 不写 SANDADMIN_WEB_WORKERS：首次启动用宿主机默认进程数，优雅重载时突然缩容会让新 worker 序号超出发号槽位。
            'SANDADMIN_TASK_WORKERS' => '1',
            'SANDADMIN_CACHE_MAINTENANCE_WORKERS' => '1',
            'SANDADMIN_INSTANCES' => '1',
            'SAND_SITE_ORIGIN' => 'http://127.0.0.1:' . $port,
            'SAND_CSRF_HEADER_NAME' => 'X-Requested-With',
            'SAND_CSRF_HEADER_VALUE' => 'XMLHttpRequest',
            'DB_TYPE' => $type,
            'DB_HOST' => $database['DB_HOST'] ?? '127.0.0.1',
            'DB_PORT' => $database['DB_PORT'] ?? ($type === 'mysql' ? '3306' : '5432'),
            'DB_CONNECT_TIMEOUT' => '3',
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
        ];
        foreach ([
            'APP_ENV',
            'APP_DEBUG',
            'SANDADMIN_SERVER_PORT',
            'SANDADMIN_WEB_WORKERS',
            'SANDADMIN_TASK_WORKERS',
            'SANDADMIN_CACHE_MAINTENANCE_WORKERS',
            'SANDADMIN_INSTANCES',
            'SAND_CSRF_HEADER_NAME',
            'CACHE_MODE',
            'SESSION_DRIVER',
            'SAND_RATE_LIMIT_DRIVER',
        ] as $key) {
            if (trim($existing[$key] ?? '') !== '') {
                $values[$key] = $existing[$key];
            }
        }
        // 空值是有意义的配置：表示只要求标记头存在、不校验具体值；不能因为空而回退成 XMLHttpRequest。
        if (array_key_exists('SAND_CSRF_HEADER_VALUE', $existing)) {
            $values['SAND_CSRF_HEADER_VALUE'] = $existing['SAND_CSRF_HEADER_VALUE'];
        }
        $existingOrigin = trim($existing['SAND_SITE_ORIGIN'] ?? '');
        if ($existingOrigin !== '') {
            $existingOrigin = self::expandReferences($existingOrigin, $existing);
        }
        $parsedOrigin = $existingOrigin === '' ? null : CsrfConfig::parseStrictOrigin($existingOrigin);
        if ($parsedOrigin !== null) {
            $values['SAND_SITE_ORIGIN'] = $parsedOrigin;
        } elseif ($siteOrigin !== null) {
            $values['SAND_SITE_ORIGIN'] = $siteOrigin;
        }

        return $values;
    }

    /**
     * Dotenv 允许引用前面或外部变量；重写精简 .env 前先把引用落成具体值，
     * 否则被引用的变量没有复制过来时会把字面占位符带进重启配置。
     *
     * @param array<string, string> $values
     */
    private static function expandReferences(string $value, array $values): string
    {
        $expanded = preg_replace_callback(
            '/\$\{([A-Za-z_][A-Za-z0-9_]*)\}|\$([A-Za-z_][A-Za-z0-9_]*)/',
            static function (array $match) use ($values): string {
                $name = $match[1];
                if ($name === '') {
                    $name = (string) ($match[2] ?? '');
                }
                if ($name === '') {
                    return $match[0];
                }
                if (array_key_exists($name, $values)) {
                    return $values[$name];
                }
                $environment = $_ENV[$name] ?? getenv($name);

                return is_string($environment) ? $environment : $match[0];
            },
            $value,
        );

        return is_string($expanded) ? $expanded : $value;
    }

    /** @param array<string, string> $values */
    public static function renderEnv(array $values): string
    {
        $lines = [
            '# ' . ErrorText::detail('setup_env_comment_secret'),
            '# ' . ErrorText::detail('setup_env_comment_edit'),
        ];
        foreach ($values as $key => $value) {
            $lines[] = $key . '=' . self::quoteValue($value);
        }

        return implode("\n", $lines) . "\n";
    }

    /**
     * 已有部署常只写 DB_URL；离散键优先，空字段再从 URL 补齐。
     *
     * @param array<string, string> $values
     * @return array<string, string>
     */
    public static function databaseValues(array $values): array
    {
        $url = trim($values['DB_URL'] ?? '');
        if ($url === '') {
            return $values;
        }
        /** @var array<string, mixed> $params Doctrine 的静态类型没有覆盖全部 URL 查询键 */
        $params = DatabaseUrlParser::parse($url);
        $normalized = $values;
        $parsedDriver = $params['driver'] ?? '';
        $driver = is_string($parsedDriver) && $parsedDriver === 'pdo_mysql' ? 'mysql' : 'pgsql';
        if (trim($normalized['DB_TYPE'] ?? '') === '') {
            $normalized['DB_TYPE'] = $driver;
        }
        foreach ([
            'host' => 'DB_HOST',
            'dbname' => 'DB_NAME',
            'user' => 'DB_USER',
            'password' => 'DB_PASSWORD',
        ] as $source => $target) {
            $value = $params[$source] ?? null;
            if (is_scalar($value) && trim($normalized[$target] ?? '') === '') {
                $normalized[$target] = (string) $value;
            }
        }
        $port = $params['port'] ?? null;
        if (is_int($port) && trim($normalized['DB_PORT'] ?? '') === '') {
            $normalized['DB_PORT'] = (string) $port;
        }
        if ($driver === 'pgsql') {
            foreach ([
                'sslmode' => 'DB_TLS_MODE',
                'sslrootcert' => 'DB_TLS_CA',
                'sslcert' => 'DB_TLS_CERT',
                'sslkey' => 'DB_TLS_KEY',
            ] as $source => $target) {
                $value = $params[$source] ?? null;
                if (is_string($value) && trim($normalized[$target] ?? '') === '') {
                    $normalized[$target] = $value;
                }
            }
        } else {
            if (trim($normalized['DB_TLS_MODE'] ?? '') === '' && array_key_exists('ssl_verify_server_cert', $params)) {
                $verify = filter_var($params['ssl_verify_server_cert'], FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE);
                $normalized['DB_TLS_MODE'] = $verify === true ? 'verify-full' : 'disable';
            }
            foreach ([
                'ssl_ca' => 'DB_TLS_CA',
                'ssl_cert' => 'DB_TLS_CERT',
                'ssl_key' => 'DB_TLS_KEY',
            ] as $source => $target) {
                $value = $params[$source] ?? null;
                if (is_string($value) && trim($normalized[$target] ?? '') === '') {
                    $normalized[$target] = $value;
                }
            }
        }

        return $normalized;
    }

    /**
     * @param array<string, string> $values
     */
    public static function connectDatabase(array $values): PDO
    {
        $transport = self::databaseTransport($values);
        $config = $transport->config();

        return new PDO($transport->dsn(), $config['user'], $config['password'], $transport->pdoOptions());
    }

    /**
     * 迁移执行器用的无明文输出 DSN 字符串；调用方不得打印它。
     *
     * @param array<string, string> $values
     */
    public static function databaseUrl(array $values): string
    {
        $values = self::databaseValues($values);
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
    private static function databaseTransport(array $values): DatabaseTransport
    {
        $values = self::databaseValues($values);
        $type = self::normalizeDbType($values['DB_TYPE'] ?? 'pgsql');
        if (!in_array($type, ['pgsql', 'mysql'], true)) {
            throw new \InvalidArgumentException('setup_db_type_invalid');
        }
        if ($type === 'mysql' && !extension_loaded('pdo_mysql')) {
            throw new \RuntimeException('setup_pdo_mysql_missing');
        }
        if ($type === 'pgsql' && !extension_loaded('pdo_pgsql')) {
            throw new \RuntimeException('setup_pdo_pgsql_missing');
        }
        $timeout = trim($values['DB_CONNECT_TIMEOUT'] ?? '3');
        $config = [
            'driver' => $type,
            'host' => $values['DB_HOST'] ?? '',
            'port' => (int) ($values['DB_PORT'] ?? 0),
            'database' => $values['DB_NAME'] ?? '',
            'username' => $values['DB_USER'] ?? '',
            'password' => $values['DB_PASSWORD'] ?? '',
            'charset' => $type === 'mysql' ? 'utf8mb4' : 'utf8',
            'connect_timeout' => preg_match('/^[1-5]$/', $timeout) === 1 ? (int) $timeout : 3,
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

    private static function quoteValue(string $value): string
    {
        return '"' . str_replace(['\\', '"', '$', "\n", "\r"], ['\\\\', '\\"', '\\$', '\\n', '\\r'], $value) . '"';
    }
}
