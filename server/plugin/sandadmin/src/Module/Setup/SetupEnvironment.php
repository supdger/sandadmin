<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Setup;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Dotenv\Loader\Loader;
use Dotenv\Parser\Parser;
use Dotenv\Repository\Adapter\ArrayAdapter;
use Dotenv\Repository\Adapter\EnvConstAdapter;
use Dotenv\Repository\Adapter\PutenvAdapter;
use Dotenv\Repository\Adapter\ServerConstAdapter;
use Dotenv\Repository\RepositoryBuilder;
use PDO;
use Sandadmin\Application\Error\ErrorText;
use Sandadmin\Application\Security\CsrfConfig;
use Sandadmin\Infra\Db\DatabaseTransport;
use Sandadmin\Infra\Db\DatabaseUrlParser;

/** 网页向导与命令行安装器共用的安装期环境读写、密钥生成与数据库连接判定。 */
final class SetupEnvironment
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
    ];

    public static function serverRoot(): string
    {
        return dirname(__DIR__, 5);
    }

    public static function envPath(): string
    {
        return SetupLayout::fromServerRoot(self::serverRoot())->envFile;
    }

    public static function runtimePath(string $suffix = ''): string
    {
        return SetupLayout::fromServerRoot(self::serverRoot())->runtimePath($suffix);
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
            throw new \RuntimeException(ErrorText::detail('setup_env_read_failed'));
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
            if (preg_match('/^"((?:\\\\.|[^"\\\\])*)"\s*(?:#.*)?$/s', $value, $quoted) === 1) {
                $value = stripcslashes($quoted[1]);
            } elseif (preg_match("/^'([^']*)'\s*(?:#.*)?$/s", $value, $quoted) === 1) {
                $value = $quoted[1];
            } else {
                $comment = strpos($value, '#');
                if ($comment !== false) {
                    $value = rtrim(substr($value, 0, $comment));
                }
            }
            $values[$match[1]] = $value;
        }

        return $values;
    }

    /**
     * 按项目运行期一致的 Dotenv 语义读取 .env 文件（展开 ${VAR} 引用，不污染当前进程环境）。
     *
     * @return array<string, string>
     */
    public static function parseDotenvFile(string $file): array
    {
        return self::parseDotenvState($file)['values'];
    }

    /**
     * 同时保留 Dotenv 展开后的值与展开前文本：重配置必须识别「引用展开为空」，
     * 不能把原本存在的密钥引用当成首次缺失而静默换钥。
     *
     * @return array{values: array<string, string>, raw: array<string, string>}
     */
    public static function parseDotenvState(string $file): array
    {
        if (!is_file($file)) {
            return ['values' => [], 'raw' => []];
        }
        $content = file_get_contents($file);
        if (!is_string($content)) {
            throw new \RuntimeException(ErrorText::detail('setup_env_read_failed'));
        }
        $repository = RepositoryBuilder::createWithNoAdapters()
            ->addReader(ServerConstAdapter::class)
            ->addReader(EnvConstAdapter::class)
            ->addReader(PutenvAdapter::class)
            ->addAdapter(ArrayAdapter::class)
            ->make();
        $entries = (new Parser())->parse($content);
        $raw = [];
        foreach ($entries as $entry) {
            $parsed = $entry->getValue();
            if ($parsed->isDefined()) {
                $raw[$entry->getName()] = $parsed->get()->getChars();
            }
        }
        $loaded = (new Loader())->load($repository, $entries);
        $values = [];
        foreach ($loaded as $key => $value) {
            if (is_string($value)) {
                $values[$key] = $value;
            }
        }

        return ['values' => $values, 'raw' => $raw];
    }

    /**
     * 新安装只写部署差异项；重配置时保留既有部署键与合法密钥，数据库键以本次输入为准。
     *
     * @param array<string, string> $database
     * @param array<string, string> $existing 已有的部署设置；数据库键仍以本次输入为准
     * @param array<string, string> $rawExisting Dotenv 展开前文本；仅在 $resolvedEnv 为 true 时用于识别空引用
     * @return array<string, string>
     */
    public static function defaultEnv(
        #[\SensitiveParameter] array $database,
        #[\SensitiveParameter] array $existing = [],
        ?string $siteOrigin = null,
        bool $resolvedEnv = false,
        #[\SensitiveParameter] array $rawExisting = [],
    ): array {
        $port = trim($existing['SANDADMIN_SERVER_PORT'] ?? '') !== '' ? trim($existing['SANDADMIN_SERVER_PORT']) : (string) self::DEFAULT_PORT;
        $type = self::normalizeDbType($database['DB_TYPE'] ?? 'pgsql');
        $values = [
            'APP_ENV' => trim($existing['APP_ENV'] ?? '') !== '' ? trim($existing['APP_ENV']) : 'local',
            'APP_DEBUG' => trim($existing['APP_DEBUG'] ?? '') !== '' ? trim($existing['APP_DEBUG']) : 'false',
            'DB_TYPE' => $type,
            'DB_HOST' => $database['DB_HOST'] ?? '127.0.0.1',
            'DB_PORT' => $database['DB_PORT'] ?? ($type === 'mysql' ? '3306' : '5432'),
            'DB_NAME' => $database['DB_NAME'] ?? 'sandadmin',
            'DB_USER' => $database['DB_USER'] ?? 'sandadmin',
            'DB_PASSWORD' => $database['DB_PASSWORD'] ?? '',
        ];
        foreach (['DB_TLS_MODE', 'DB_TLS_CA', 'DB_TLS_CERT', 'DB_TLS_KEY'] as $key) {
            $value = $database[$key] ?? '';
            if ($value !== '') {
                $values[$key] = $value;
            }
        }
        $values['SANDADMIN_SERVER_PORT'] = $port;
        $values['SANDADMIN_INSTANCES'] = trim($existing['SANDADMIN_INSTANCES'] ?? '') !== '' ? trim($existing['SANDADMIN_INSTANCES']) : '1';
        $values['SAND_IDGEN_ALLOCATION_MODE'] = trim($existing['SAND_IDGEN_ALLOCATION_MODE'] ?? '') !== '' ? trim($existing['SAND_IDGEN_ALLOCATION_MODE']) : 'standalone';
        $values['SAND_SITE_ORIGIN'] = 'http://127.0.0.1:' . $port;
        $values['DB_CURSOR_HMAC_KEY'] = '';
        $values['SAND_CRYPTO_KEY'] = '';

        $managed = [
            'APP_ENV' => true,
            'APP_DEBUG' => true,
            'DB_TYPE' => true,
            'DB_HOST' => true,
            'DB_PORT' => true,
            'DB_NAME' => true,
            'DB_USER' => true,
            'DB_PASSWORD' => true,
            'DB_TLS_MODE' => true,
            'DB_TLS_CA' => true,
            'DB_TLS_CERT' => true,
            'DB_TLS_KEY' => true,
            'DB_URL' => true,
            'SANDADMIN_SERVER_PORT' => true,
            'SANDADMIN_INSTANCES' => true,
            'SAND_IDGEN_ALLOCATION_MODE' => true,
            'SAND_SITE_ORIGIN' => true,
            'DB_CURSOR_HMAC_KEY' => true,
            'SAND_CRYPTO_KEY' => true,
        ];
        foreach ($existing as $key => $value) {
            if (isset($managed[$key])) {
                continue;
            }
            $values[$key] = $value;
        }

        // 保留既有合法密钥（按 Dotenv 语义展开引用后校验）；既有值非空但无法确认为合法密钥时
        // 必须中止重配置并报错，严禁静默生成新密钥覆盖导致原库密文或游标失效。
        $values['SAND_CRYPTO_KEY'] = self::resolveExistingSecret(
            'SAND_CRYPTO_KEY',
            $existing,
            !$resolvedEnv,
            $rawExisting,
        );
        $values['DB_CURSOR_HMAC_KEY'] = self::resolveExistingSecret(
            'DB_CURSOR_HMAC_KEY',
            $existing,
            !$resolvedEnv,
            $rawExisting,
        );

        $parsedInputOrigin = $siteOrigin !== null ? CsrfConfig::parseStrictOrigin($siteOrigin) : null;
        if ($parsedInputOrigin !== null) {
            $values['SAND_SITE_ORIGIN'] = $parsedInputOrigin;
        } else {
            $existingOrigin = trim($existing['SAND_SITE_ORIGIN'] ?? '');
            if ($existingOrigin !== '') {
                $existingOrigin = self::expandReferences($existingOrigin, $existing);
            }
            $parsedExisting = $existingOrigin === '' ? null : CsrfConfig::parseStrictOrigin($existingOrigin);
            if ($parsedExisting !== null) {
                $values['SAND_SITE_ORIGIN'] = $parsedExisting;
            }
        }

        return $values;
    }

    private static function isValidCryptoKey(string $value): bool
    {
        if (preg_match('/\Av[0-9A-Za-z._-]{1,15}=([A-Za-z0-9+\/]+=*)\z/', $value, $match) !== 1) {
            return false;
        }
        $decoded = base64_decode($match[1], true);

        return is_string($decoded) && strlen($decoded) === 32;
    }

    private static function isValidHmacKey(string $value): bool
    {
        if ($value === '') {
            return false;
        }
        $decoded = base64_decode($value, true);

        return is_string($decoded) && strlen($decoded) === 32;
    }

    /**
     * 校验既有密钥：缺失或空值允许首次生成；已有非空值按 Dotenv `${VAR}` 语义展开后校验，
     * 引用未定义/解析失败/格式非法一律抛异常中止重配置，绝不静默换钥。
     *
     * @param array<string, string> $existing
     * @param array<string, string> $rawExisting
     */
    private static function resolveExistingSecret(
        string $key,
        #[\SensitiveParameter] array $existing,
        bool $expandReferences = true,
        #[\SensitiveParameter] array $rawExisting = [],
    ): string {
        $raw = trim($rawExisting[$key] ?? $existing[$key] ?? '');
        if ($raw === '') {
            return match ($key) {
                'SAND_CRYPTO_KEY' => 'v1=' . base64_encode(random_bytes(32)),
                'DB_CURSOR_HMAC_KEY' => base64_encode(random_bytes(32)),
                default => throw new \LogicException('Unsupported setup secret key'),
            };
        }
        $resolved = $expandReferences ? trim(self::expandDotenvReferences($raw, $existing)) : trim($existing[$key] ?? '');
        $valid = match ($key) {
            'SAND_CRYPTO_KEY' => self::isValidCryptoKey($resolved),
            'DB_CURSOR_HMAC_KEY' => self::isValidHmacKey($resolved),
            default => throw new \LogicException('Unsupported setup secret key'),
        };
        if (!$valid) {
            throw new \RuntimeException(ErrorText::detail('setup_env_existing_secret_invalid', ['key' => $key]));
        }

        return $resolved;
    }

    /**
     * 按 Dotenv v5 `${VAR}` 语义展开变量引用（支持链式引用，限定最大深度防循环引用）。
     *
     * @param array<string, string> $values
     */
    private static function expandDotenvReferences(string $value, #[\SensitiveParameter] array $values): string
    {
        $current = $value;
        for ($depth = 0; $depth < 8; $depth++) {
            $changed = false;
            $expanded = preg_replace_callback(
                '/\$\{([A-Za-z0-9_.]+)\}/',
                static function (array $match) use ($values, &$changed): string {
                    $name = $match[1];
                    if (array_key_exists($name, $values)) {
                        $changed = true;

                        return $values[$name];
                    }
                    $environment = $_ENV[$name] ?? $_SERVER[$name] ?? getenv($name);
                    if (is_string($environment)) {
                        $changed = true;

                        return $environment;
                    }

                    return $match[0];
                },
                $current,
            );
            if (!is_string($expanded)) {
                return $current;
            }
            $current = $expanded;
            if (!$changed) {
                break;
            }
        }

        return $current;
    }

    /**
     * Dotenv 允许引用既有变量；重写精简 .env 前先把引用落成具体值。
     *
     * @param array<string, string> $values
     */
    private static function expandReferences(string $value, array $values): string
    {
        $expanded = preg_replace_callback(
            '/\$\{([A-Za-z_][A-Za-z0-9_]*)\}|\$([A-Za-z_][A-Za-z0-9_]*)/',
            static function (array $match) use ($values): string {
                $name = $match[1] !== '' ? $match[1] : $match[2];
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

    /**
     * 只补空缺的本地密钥；已有值即使非法也原样留给 envProblems 报告，绝不覆盖。
     *
     * @param array<string, string> $values
     * @return array<string, string>
     */
    public static function fillMissingSecrets(array $values): array
    {
        if (!array_key_exists('DB_CURSOR_HMAC_KEY', $values) || trim($values['DB_CURSOR_HMAC_KEY']) === '') {
            $values['DB_CURSOR_HMAC_KEY'] = base64_encode(random_bytes(32));
        }
        if (!array_key_exists('SAND_CRYPTO_KEY', $values) || trim($values['SAND_CRYPTO_KEY']) === '') {
            $values['SAND_CRYPTO_KEY'] = 'v1=' . base64_encode(random_bytes(32));
        }

        return $values;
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
     * 先写同目录临时文件再原子替换：其他本机用户在任何时刻都读不到新建密钥文件。
     * 重配置时保留原属主，避免安装者和服务账号不同导致 0600 配置反而不可读。
     *
     * @param array<string, string> $values
     */
    public static function writeEnvFile(array $values): void
    {
        self::writePrivateFile(self::envPath(), self::renderEnv($values), 0600, false);
    }

    /**
     * 只替换或追加安装器生成的密钥行，其余内容逐字节保留；
     * 已有 .env 走这个入口，避免把变量引用或安装器不识别的行重写掉。
     *
     * @param array<string, string> $secrets
     */
    public static function writeSecretValues(string $file, array $secrets): void
    {
        if ($secrets === []) {
            return;
        }
        if (!is_file($file)) {
            throw new \RuntimeException(ErrorText::detail('setup_env_missing_secret_patch'));
        }
        $lines = file($file);
        if ($lines === false) {
            throw new \RuntimeException(ErrorText::detail('setup_env_read_failed'));
        }

        foreach ($secrets as $key => $value) {
            $assignment = '/^(\s*(?:export\s+)?' . preg_quote($key, '/') . '\s*=\s*)/';
            $target = null;
            foreach ($lines as $index => $line) {
                $body = $line;
                if (str_ends_with($body, "\n")) {
                    $body = substr($body, 0, -1);
                    if (str_ends_with($body, "\r")) {
                        $body = substr($body, 0, -1);
                    }
                }
                if (preg_match($assignment, $body) === 1) {
                    $target = $index;
                }
            }

            if ($target === null) {
                $last = count($lines) - 1;
                if ($last >= 0 && !str_ends_with($lines[$last], "\n")) {
                    $lines[$last] .= "\n";
                }
                $lines[] = $key . '=' . self::quoteValue($value) . "\n";
                continue;
            }

            $line = $lines[$target];
            $ending = '';
            if (str_ends_with($line, "\r\n")) {
                $ending = "\r\n";
                $body = substr($line, 0, -2);
            } elseif (str_ends_with($line, "\n")) {
                $ending = "\n";
                $body = substr($line, 0, -1);
            } else {
                $body = $line;
            }
            if (preg_match($assignment, $body, $match) !== 1) {
                throw new \RuntimeException(ErrorText::detail('setup_env_secret_line_missing'));
            }
            $lines[$target] = $match[1] . self::quoteValue($value) . $ending;
        }

        $permissions = fileperms($file);
        if ($permissions === false) {
            throw new \RuntimeException(ErrorText::detail('setup_env_permission_read_failed'));
        }
        $mode = 0600;
        if (($permissions & 0040) !== 0) {
            $mode |= 0040;
        }
        self::writePrivateFile($file, implode('', $lines), $mode, ($mode & 0040) !== 0);
    }

    /**
     * 先写同目录临时文件再原子替换：其他本机用户在任何时刻都读不到新建密钥文件。
     * 重配置时保留原属主；原地补密钥时保留组读和属组、去掉其他人权限，避免服务账号失去读权限。
     */
    public static function writePrivateFile(string $path, string $content, int $mode = 0600, bool $preserveGroup = false): void
    {
        $directory = dirname($path);
        if (!is_dir($directory) && !@mkdir($directory, 0775, true) && !is_dir($directory)) {
            throw new \RuntimeException(ErrorText::detail('setup_directory_create_failed', ['directory' => basename($directory)]));
        }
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
                $written = file_put_contents($temporary, $content, LOCK_EX);
            } finally {
                umask($oldUmask);
            }
            if ($written === false) {
                throw new \RuntimeException(ErrorText::detail('setup_temp_write_failed'));
            }
            if (!chmod($temporary, 0600)) {
                throw new \RuntimeException(ErrorText::detail('setup_temp_chmod_failed'));
            }
            if ($existingOwner !== null && function_exists('posix_geteuid')) {
                $operator = posix_geteuid();
                if ($operator !== $existingOwner) {
                    if ($operator !== 0) {
                        throw new \RuntimeException(ErrorText::detail('setup_env_owner_mismatch', ['uid' => (string) $existingOwner]));
                    }
                    if (!@chown($temporary, $existingOwner)) {
                        throw new \RuntimeException(ErrorText::detail('setup_env_owner_preserve_failed'));
                    }
                    if ($existingGroup !== null && !@chgrp($temporary, $existingGroup)) {
                        throw new \RuntimeException(ErrorText::detail('setup_env_group_preserve_failed'));
                    }
                }
            }
            if ($preserveGroup && $existingGroup !== null && filegroup($temporary) !== $existingGroup && !@chgrp($temporary, $existingGroup)) {
                throw new \RuntimeException(ErrorText::detail('setup_env_group_preserve_failed'));
            }
            if (!chmod($temporary, $mode)) {
                throw new \RuntimeException(ErrorText::detail('setup_temp_mode_failed'));
            }
            if (!rename($temporary, $path)) {
                throw new \RuntimeException(ErrorText::detail('setup_file_replace_failed'));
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
     * 检查传入的 .env 键值表是否混入固定框架配置项（违反「.env 只放环境差异项」铁律）。
     * 返回不该出现在 .env 中的非法键名列表。
     *
     * @param array<string, string> $values
     * @return list<string>
     */
    public static function forbiddenEnvKeys(array $values): array
    {
        $forbidden = [];
        foreach (array_keys($values) as $key) {
            if (in_array($key, [
                'SAND_ADMIN_TOTP_REQUIRED',
                'SAND_SECURITY_LOG_RETENTION_DAYS',
                'SAND_SKIP_SIGNATURE_VERIFY',
                'SAND_ALLOW_UNSIGNED_PLUGIN',
            ], true)) {
                $forbidden[] = $key;
            }
        }

        return $forbidden;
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
                $problems[] = ErrorText::detail('setup_env_missing_key', ['key' => $key]);
            }
        }
        foreach (['DB_HOST', 'DB_PORT', 'DB_NAME', 'DB_USER'] as $key) {
            if (($values[$key] ?? '') !== '' && in_array(strtolower($values[$key]), ['change-me', 'changeme', 'password'], true)) {
                $problems[] = ErrorText::detail('setup_env_placeholder_value', ['key' => $key]);
            }
        }
        if (isset($values['DB_PORT']) && preg_match('/^[1-9][0-9]{0,4}$/', $values['DB_PORT']) !== 1) {
            $problems[] = ErrorText::detail('setup_env_db_port_invalid');
        }
        if (isset($values['SANDADMIN_SERVER_PORT']) && preg_match('/^[1-9][0-9]{0,4}$/', $values['SANDADMIN_SERVER_PORT']) !== 1) {
            $problems[] = ErrorText::detail('setup_env_server_port_invalid');
        }
        if (($values['DB_TYPE'] ?? '') !== '' && !in_array(self::normalizeDbType($values['DB_TYPE']), ['pgsql', 'mysql'], true)) {
            $problems[] = ErrorText::detail('setup_env_db_type_invalid');
        }
        $hmac = $values['DB_CURSOR_HMAC_KEY'] ?? '';
        if ($hmac !== '' && !self::isValidHmacKey($hmac)) {
            $problems[] = ErrorText::detail('setup_env_secret_invalid', ['key' => 'DB_CURSOR_HMAC_KEY']);
        }
        $crypto = $values['SAND_CRYPTO_KEY'] ?? '';
        if ($crypto !== '') {
            if (preg_match('/\Av[0-9A-Za-z._-]{1,15}=(.*)\z/s', $crypto, $match) !== 1) {
                $problems[] = ErrorText::detail('setup_env_crypto_prefix_invalid');
            } elseif (!self::isValidCryptoKey($crypto)) {
                $problems[] = ErrorText::detail('setup_env_secret_invalid', ['key' => 'SAND_CRYPTO_KEY']);
            }
        }

        return array_values(array_unique($problems));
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
    public static function connectDatabase(#[\SensitiveParameter] array $values): PDO
    {
        $transport = self::databaseTransport($values);
        $config = $transport->config();

        return new PDO($transport->dsn(), $config['user'], $config['password'], $transport->pdoOptions());
    }

    /**
     * 创建 Doctrine DBAL 连接，供安装流程复用内核管理员初始化。
     *
     * @param array<string, string> $values
     */
    public static function connectDbal(#[\SensitiveParameter] array $values): Connection
    {
        $params = DatabaseUrlParser::parse(self::databaseUrl($values));
        // Doctrine 的 pdo_mysql DSN 只保留 host/port/dbname/charset；TLS 参数必须作为
        // PDO driverOptions 传入，否则初始管理员链路会退成明文并被 require_secure_transport 拒绝。
        $params['driverOptions'] = self::databaseTransport($values)->pdoOptions();

        return DriverManager::getConnection($params);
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
     * 安装期连接与迁移 URL 共用同一份 DatabaseTransport 判定，避免预检通、启动失败。
     *
     * @param array<string, string> $values
     */
    private static function databaseTransport(array $values): DatabaseTransport
    {
        $values = self::databaseValues($values);
        $type = self::normalizeDbType($values['DB_TYPE'] ?? 'pgsql');
        if (!in_array($type, ['pgsql', 'mysql'], true)) {
            throw new \InvalidArgumentException(ErrorText::detail('setup_env_db_type_invalid'));
        }
        if ($type === 'mysql' && !extension_loaded('pdo_mysql')) {
            throw new \RuntimeException(ErrorText::detail('setup_pdo_mysql_missing'));
        }
        if ($type === 'pgsql' && !extension_loaded('pdo_pgsql')) {
            throw new \RuntimeException(ErrorText::detail('setup_pdo_pgsql_missing'));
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

    public static function generatePassword(): string
    {
        $letters = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz';
        $digits = '23456789';
        $alphabet = $letters . $digits;
        $characters = [
            $letters[random_int(0, strlen($letters) - 1)],
            $digits[random_int(0, strlen($digits) - 1)],
        ];
        for ($i = 0; $i < 16; $i++) {
            $characters[] = $alphabet[random_int(0, strlen($alphabet) - 1)];
        }
        for ($i = count($characters) - 1; $i > 0; $i--) {
            $swap = random_int(0, $i);
            [$characters[$i], $characters[$swap]] = [$characters[$swap], $characters[$i]];
        }

        return implode('', $characters);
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
