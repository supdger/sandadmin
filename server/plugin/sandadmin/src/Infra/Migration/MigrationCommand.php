<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Migration;

use Sandadmin\Infra\Db\Connection\NamedMigrationConnectionProvider;
use Sandadmin\Infra\Db\DatabaseUrlParser;
use Sandadmin\Infra\Migration\Exception\MigrationBusyException;
use Sandadmin\Infra\Migration\Exception\MigrationConsistencyException;
use Sandadmin\Infra\Migration\Exception\MigrationDownDeniedException;
use Sandadmin\Infra\Migration\Exception\MigrationException;
use Sandadmin\Infra\Migration\Exception\MigrationFailedException;

/**
 * 迁移执行器 CLI（plugin/sandadmin/bin/migrate.php）：迁移只走 CLI，不开 HTTP。
 * 参数严格使用 --key=value；status/diagnose 只读，up/down/reconcile 受意图协议约束。
 * 退出码：0 成功或一致；1 基础设施；2 用法；3 锁占用；4 不一致/开放意图/结果未知；
 * 5 已知执行失败且开放意图保留；6 down 门禁拒绝。
 */
final class MigrationCommand
{
    /** @param list<string> $argv */
    public static function main(array $argv, string $serverRoot): int
    {
        return self::execute($argv, $serverRoot);
    }

    /**
     * 测试可注入连接工厂、环境数组和内存 down 白名单；生产入口 main 不传这些参数。
     *
     * @param list<string> $argv
     * @param array<string, string|false>|null $environment
     */
    public static function execute(
        array $argv,
        string $serverRoot,
        ?MigrationConnectionProvider $connectionProvider = null,
        ?array $environment = null,
        ?MigrationDownPolicy $downPolicy = null,
    ): int {
        $command = $argv[1] ?? '';
        if (!in_array($command, ['up', 'down', 'status', 'diagnose', 'reconcile'], true)) {
            self::usage();

            return 2;
        }
        try {
            $options = self::parseOptions(array_slice($argv, 2), $command);
            $policy = $downPolicy ?? MigrationDownPolicy::production();
            if ($command === 'down') {
                // 建连前门：环境不合法、显式 --dsn 或缺少 SAND_TEST_DB_URL 都不得创建连接。
                $policy->assertEnvironment(self::downEnvironment($environment));
                if (isset($options['dsn'])) {
                    throw new MigrationDownDeniedException();
                }
                if (self::envValue($environment, 'SAND_TEST_DB_URL') === null) {
                    throw new MigrationDownDeniedException();
                }
            }

            $namespace = $options['namespace'] ?? 'host';
            if ($command === 'reconcile' && isset($options['adopt-legacy-baseline']) && $namespace !== 'host') {
                throw new \InvalidArgumentException('adopt-legacy-baseline 只允许用于 host 命名空间');
            }
            if ($namespace !== 'host' && !isset($options['connection'])) {
                throw new \InvalidArgumentException('插件迁移必须使用已登记的独立插件迁移连接，禁止 --dsn 或宿主环境凭据回落');
            }
            $namedProvider = null;
            $provider = null;
            $expectedServerId = null;
            $expectedRole = null;
            if (isset($options['connection'])) {
                $databaseConfig = require dirname(__DIR__, 5) . '/config/database.php';
                if (!is_array($databaseConfig)) {
                    throw new \InvalidArgumentException('database 配置不是数组');
                }
                $namedProvider = NamedMigrationConnectionProvider::fromDatabaseConfig($databaseConfig);
                $conn = $namedProvider->forMigration($options['connection'], $namespace);
                $expectedServerId = $namedProvider->migrationServerId($options['connection']);
                $expectedRole = $namedProvider->migrationRole($options['connection']);
            } else {
                $dsn = self::dsn($options, $command, $environment);
                if ($dsn === null) {
                    fwrite(STDERR, "缺少连接参数：传 --dsn 或设 SAND_TEST_DB_URL / DB_URL / DB_* 环境变量\n");

                    return 2;
                }
                $provider = $connectionProvider ?? new DbalMigrationConnectionProvider();
                $conn = $provider->connect($dsn);
            }
            try {
                $baseDir = $options['migrations'] ?? self::defaultMigrationsDir($serverRoot, $namespace);
                $dialect = MigrationDialect::fromConnection($conn);
                $schemaName = $options['schema'] ?? null;
                if ($namedProvider instanceof NamedMigrationConnectionProvider) {
                    self::assertNamedTarget(
                        $conn,
                        $dialect,
                        $namedProvider->migrationTargetKey($options['connection']),
                        $namedProvider->migrationServerId($options['connection']),
                        $namedProvider->migrationRole($options['connection']),
                    );
                    if ($schemaName === null) {
                        $schemaName = $namedProvider->migrationSchemaName($options['connection']);
                    }
                }
                $probedTarget = MigrationDownPolicy::probeTarget($conn, $dialect);
                if ($schemaName === null) {
                    $schemaName = $probedTarget['schema'];
                }
                $targetIdentity = $probedTarget['server_id'] . '/' . $probedTarget['database'];
                if ($dialect === MigrationDialect::Postgres && !MigrationTarget::isValidPgSchema($schemaName)) {
                    throw new \InvalidArgumentException("PostgreSQL schema 非法：{$schemaName}");
                }
                $dir = self::resolveMigrationsDir($baseDir, $dialect, $namespace);
                $retiredRangeMap = [];
                if ($namespace === 'host' && RetiredMigrationManifest::directoryNeedsManifest($dir)) {
                    $retiredRangeMap['host'] = RetiredMigrationManifest::loadForDirectory($dir, $dialect)->ranges();
                }
                $catalog = MigrationCatalog::load([$namespace => $dir], $retiredRangeMap);
                $actor = self::actor($environment);
                $connectionName = $options['connection'] ?? 'dsn';
                $target = $namespace === 'host'
                    ? MigrationTarget::forHost($connectionName, $dialect, $targetIdentity, $dir, $schemaName, null, $expectedServerId, $expectedRole)
                    : MigrationTarget::forPlugin($connectionName, $dialect, $targetIdentity, $namespace, $dir, $schemaName, null, null, $expectedServerId, $expectedRole);
                $runner = MigrationRunner::forTarget(
                    $conn,
                    $target,
                    $catalog,
                    new ManualRecoveryPoint($options['recovery-point'] ?? ''),
                    $actor,
                    null,
                    $policy,
                );

                if ($command === 'status') {
                    return self::status($runner);
                }
                if ($command === 'diagnose') {
                    return self::diagnose($runner, $options['attempt'] ?? null);
                }
                if ($command === 'reconcile') {
                    if (isset($options['adopt-legacy-baseline'])) {
                        if ($namespace !== 'host') {
                            throw new \InvalidArgumentException('adopt-legacy-baseline 只允许用于 host 命名空间');
                        }
                        $runner->adoptLegacyBaseline($options['recovery-point'] ?? '', $options['evidence'] ?? '');
                        echo "基线接管结案完成\n";

                        return 0;
                    }
                    $resolve = ($options['resolve'] ?? '') === 'abort' ? 'abort' : 'finalize';
                    $attemptId = $options['attempt'] ?? '';
                    if ($dialect === MigrationDialect::Postgres) {
                        // 方向预检必须读目标 schema 的同一份意图账；否则插件 schema 内的 down 意图会被漏判。
                        $conn->executeStatement('SET search_path TO ' . $schemaName);
                    }
                    $attempt = (new MigrationJournal($conn))->find($attemptId);
                    if ($attempt instanceof MigrationAttempt && $attempt->direction === 'down') {
                        // reconcile 只有连上后才能只读识别方向；一旦识别为 down，写路径必须改用
                        // SAND_TEST_DB_URL 目标并满足同一环境门禁，显式 --dsn 直接拒绝。
                        $policy->assertEnvironment(self::downEnvironment($environment));
                        if (isset($options['dsn']) || self::envValue($environment, 'SAND_TEST_DB_URL') === null) {
                            throw new MigrationDownDeniedException();
                        }
                    }
                    $runner->reconcile($attemptId, $resolve, $options['evidence'] ?? '');
                    echo "迁移意图结案完成\n";

                    return 0;
                }
                if ($command === 'up') {
                    $report = $runner->upgrade($options['to'] ?? null, $namespace);
                    self::printReport('升级', $report);

                    return 0;
                }
                $report = $runner->downgrade($namespace, $options['to'] ?? '');
                self::printReport('回退', $report);

                return 0;
            } finally {
                try {
                    if ($namedProvider instanceof NamedMigrationConnectionProvider) {
                        $namedProvider->closeConnection($conn);
                    } elseif ($provider instanceof DbalMigrationConnectionProvider) {
                        $provider->closeConnection($conn);
                    } else {
                        $conn->close();
                    }
                } catch (\Throwable $closeError) {
                    // CLI 进程随即退出；收尾关闭失败不得覆盖迁移本身的诊断退出码。
                    error_log('迁移会话关闭失败：' . $closeError::class);
                }
            }
        } catch (\InvalidArgumentException $error) {
            fwrite(STDERR, self::sanitize($error->getMessage()) . "\n");

            return 2;
        } catch (MigrationDownDeniedException $error) {
            fwrite(STDERR, MigrationDownDeniedException::MESSAGE . "\n");

            return 6;
        } catch (MigrationBusyException $error) {
            fwrite(STDERR, self::sanitize($error->getMessage()) . "\n");

            return 3;
        } catch (MigrationConsistencyException $error) {
            fwrite(STDERR, self::sanitize($error->getMessage()) . "\n");

            return 4;
        } catch (MigrationFailedException $error) {
            fwrite(STDERR, self::sanitize($error->getMessage()) . "\n");

            return 5;
        } catch (\Throwable $error) {
            fwrite(STDERR, '迁移执行失败：' . self::sanitize($error->getMessage()) . "\n");

            return 1;
        }
    }

    /**
     * @param list<string> $args
     * @return array<string, string>
     */
    private static function parseOptions(array $args, string $command): array
    {
        $allowed = [
            'up' => ['dsn', 'migrations', 'recovery-point', 'to', 'namespace', 'schema', 'connection'],
            'down' => ['dsn', 'migrations', 'recovery-point', 'to', 'namespace', 'schema', 'connection'],
            'status' => ['dsn', 'migrations', 'namespace', 'schema', 'connection'],
            'diagnose' => ['dsn', 'migrations', 'attempt', 'namespace', 'schema', 'connection'],
            'reconcile' => [
                'dsn', 'migrations', 'attempt', 'resolve', 'evidence', 'namespace', 'schema', 'connection',
                'adopt-legacy-baseline', 'recovery-point',
            ],
        ][$command];
        $options = [];
        foreach ($args as $arg) {
            if (!str_starts_with($arg, '--')) {
                throw new \InvalidArgumentException("裸位置参数非法：{$arg}");
            }
            if ($arg === '--adopt-legacy-baseline') {
                if (!in_array('adopt-legacy-baseline', $allowed, true) || isset($options['adopt-legacy-baseline'])) {
                    throw new \InvalidArgumentException('adopt-legacy-baseline 参数非法或重复');
                }
                $options['adopt-legacy-baseline'] = '1';
                continue;
            }
            if (preg_match('/^--([a-z0-9\-]+)=(.*)$/', $arg, $match) !== 1) {
                throw new \InvalidArgumentException("参数必须使用 --key=value：{$arg}");
            }
            [, $key, $value] = $match;
            if ($key === 'adopt-legacy-baseline') {
                throw new \InvalidArgumentException('adopt-legacy-baseline 是唯一布尔开关，不允许带值');
            }
            if (!in_array($key, $allowed, true)) {
                throw new \InvalidArgumentException("未知或互斥参数：{$key}");
            }
            if (array_key_exists($key, $options)) {
                throw new \InvalidArgumentException("重复参数：{$key}");
            }
            if ($value === '') {
                throw new \InvalidArgumentException("空参数值：{$key}");
            }
            $options[$key] = $value;
        }

        if (isset($options['to']) && preg_match('/^\d{4}$/', $options['to']) !== 1) {
            throw new \InvalidArgumentException('目标版本必须是四位数字');
        }
        if (isset($options['namespace']) && preg_match('/^[a-z0-9][a-z0-9\-]*$/', $options['namespace']) !== 1) {
            throw new \InvalidArgumentException('namespace 非法');
        }
        if (isset($options['schema']) && !MigrationTarget::isValidSchemaName($options['schema'])) {
            throw new \InvalidArgumentException('schema 非法');
        }
        if (isset($options['recovery-point']) && !ManualRecoveryPoint::validReference($options['recovery-point'])) {
            throw new \InvalidArgumentException('恢复点引用格式非法');
        }
        if (isset($options['evidence']) && !ManualRecoveryPoint::validReference($options['evidence'])) {
            throw new \InvalidArgumentException('结案证据引用格式非法');
        }
        if (isset($options['attempt']) && preg_match('/\A[0-9a-f]{32}\z/', $options['attempt']) !== 1) {
            throw new \InvalidArgumentException('attempt 必须是 32 位小写十六进制');
        }
        if (isset($options['resolve']) && !in_array($options['resolve'], ['abort', 'finalize'], true)) {
            throw new \InvalidArgumentException('resolve 只接受 abort 或 finalize');
        }

        if ($command === 'up' && !isset($options['recovery-point'])) {
            throw new \InvalidArgumentException('up 必须带 --recovery-point');
        }
        if ($command === 'down' && (!isset($options['recovery-point']) || !isset($options['to']))) {
            throw new \InvalidArgumentException('down 必须带 --recovery-point 与 --to');
        }
        if (isset($options['connection'], $options['dsn'])) {
            throw new \InvalidArgumentException('dsn 与 connection 只能二选一');
        }
        if (isset($options['connection'], $options['schema'])) {
            throw new \InvalidArgumentException('登记迁移连接的 schema 以登记目标为唯一权威，禁止 --schema 覆写');
        }
        if (isset($options['connection'], $options['migrations'])) {
            throw new \InvalidArgumentException('登记迁移连接的迁移目录以命名空间登记路径为唯一权威，禁止 --migrations 覆写');
        }
        if (($options['namespace'] ?? 'host') !== 'host' && !isset($options['connection'])) {
            throw new \InvalidArgumentException('插件迁移必须使用已登记的独立插件迁移连接，禁止宿主凭据回落');
        }
        if (isset($options['connection']) && preg_match('/^[a-z][a-z0-9_]{0,63}$/', $options['connection']) !== 1) {
            throw new \InvalidArgumentException('connection 必须是已登记的小写蛇形连接名');
        }
        if ($command === 'reconcile') {
            $adopt = isset($options['adopt-legacy-baseline']);
            if ($adopt) {
                if (isset($options['attempt']) || isset($options['resolve'])
                    || !isset($options['recovery-point'], $options['evidence'])) {
                    throw new \InvalidArgumentException('adopt-legacy-baseline 必须单独搭配 recovery-point 与 evidence');
                }
            } elseif (!isset($options['attempt'], $options['resolve'], $options['evidence'])
                || isset($options['recovery-point'])) {
                throw new \InvalidArgumentException('reconcile 必须使用 attempt+resolve+evidence，或使用 adopt-legacy-baseline 形态');
            }
        }

        return $options;
    }

    /**
     * @param array<string, string> $options
     * @param array<string, string|false>|null $environment
     */
    private static function dsn(array $options, string $command, ?array $environment): ?string
    {
        if ($command === 'down') {
            return self::envValue($environment, 'SAND_TEST_DB_URL');
        }
        if (isset($options['dsn'])) {
            return $options['dsn'];
        }
        $appEnv = self::envValue($environment, 'APP_ENV');
        if ($appEnv !== null && MigrationDownPolicy::normalizeEnvironment($appEnv) === 'test') {
            $testUrl = self::envValue($environment, 'SAND_TEST_DB_URL');
            if ($testUrl !== null) {
                return $testUrl;
            }
        }
        $dbUrl = self::envValue($environment, 'DB_URL');
        if ($dbUrl !== null) {
            return $dbUrl;
        }
        $host = self::envValue($environment, 'DB_HOST');
        $port = self::envValue($environment, 'DB_PORT');
        $database = self::envValue($environment, 'DB_NAME');
        $user = self::envValue($environment, 'DB_USER');
        if ($host === null || $port === null || $database === null || $user === null) {
            return null;
        }
        $password = self::envValue($environment, 'DB_PASSWORD') ?? '';
        $type = self::envValue($environment, 'DB_TYPE');
        $driver = 'pdo_pgsql';
        if ($type !== null && $type !== '') {
            $driver = DatabaseUrlParser::normalizeDriver($type);
        }
        $scheme = $driver === 'pdo_mysql' ? 'mysql' : 'pgsql';

        $url = sprintf(
            '%s://%s:%s@%s:%d/%s',
            $scheme,
            $user,
            rawurlencode($password),
            $host,
            (int) $port,
            $database,
        );
        $query = self::tlsQueryParams($driver, $environment);

        if ($query === []) {
            return $url;
        }
        // Doctrine DsnParser 会先 rawurldecode 整个 query，parse_str 再解一次；
        // 与 InstallEnvironment::databaseUrl 保持同一口径，先预编码一层保证路径 round-trip。
        $encodedQuery = [];
        foreach ($query as $name => $value) {
            $encodedQuery[$name] = rawurlencode($value);
        }

        return $url . '?' . http_build_query($encodedQuery, '', '&', PHP_QUERY_RFC3986);
    }

    /**
     * 结构化 DB_TLS_* 配置必须与常驻进程走同一连接语义；迁移 CLI 只接受 URL，
     * 因此在拼 URL 时显式转成 DatabaseConfig 允许的查询选项。
     *
     * @param array<string, string|false>|null $environment
     * @return array<string, string>
     */
    private static function tlsQueryParams(string $driver, ?array $environment): array
    {
        $mode = strtolower(trim(self::envValue($environment, 'DB_TLS_MODE') ?? ''));
        $ca = trim(self::envValue($environment, 'DB_TLS_CA') ?? '');
        $cert = trim(self::envValue($environment, 'DB_TLS_CERT') ?? '');
        $key = trim(self::envValue($environment, 'DB_TLS_KEY') ?? '');
        $query = [];
        if ($driver === 'pdo_pgsql') {
            if ($mode !== '') {
                $query['sslmode'] = $mode;
            }
            if ($ca !== '') {
                $query['sslrootcert'] = $ca;
            }
            if ($cert !== '') {
                $query['sslcert'] = $cert;
            }
            if ($key !== '') {
                $query['sslkey'] = $key;
            }

            return $query;
        }
        if ($mode !== '') {
            $query['ssl_verify_server_cert'] = $mode === 'disable' ? 'false' : 'true';
        }
        if ($ca !== '') {
            $query['ssl_ca'] = $ca;
        }
        if ($cert !== '') {
            $query['ssl_cert'] = $cert;
        }
        if ($key !== '') {
            $query['ssl_key'] = $key;
        }

        return $query;
    }

    /** @param array<string, string|false>|null $environment */
    private static function envValue(?array $environment, string $name): ?string
    {
        if ($environment !== null) {
            $value = $environment[$name] ?? null;

            return is_string($value) && $value !== '' ? $value : null;
        }
        $value = getenv($name);

        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * @param array<string, string|false>|null $environment
     * @return array{getenv: string|false|null, env: string|null}
     */
    private static function downEnvironment(?array $environment): array
    {
        if ($environment !== null) {
            $envValue = $environment['APP_ENV_ENV'] ?? null;

            return [
                'getenv' => $environment['APP_ENV'] ?? null,
                'env' => is_string($envValue) ? $envValue : null,
            ];
        }
        $envValue = $_ENV['APP_ENV'] ?? null;

        return ['getenv' => getenv('APP_ENV'), 'env' => is_string($envValue) ? $envValue : null];
    }

    /** @param array<string, string|false>|null $environment */
    private static function actor(?array $environment): string
    {
        $configured = self::envValue($environment, 'SAND_MIGRATION_ACTOR');
        if ($configured !== null && self::validActor($configured)) {
            return $configured;
        }
        $system = get_current_user();

        return self::validActor($system) ? $system : 'cli';
    }

    private static function validActor(string $actor): bool
    {
        return strlen($actor) >= 1 && strlen($actor) <= 64
            && preg_match('/\A[A-Za-z0-9][A-Za-z0-9._:\/-]*\z/', $actor) === 1;
    }

    /**
     * 建连后核对真实写主角色、实测服务端物理身份（PG system_identifier / MySQL server_uuid）
     * 与物理库/schema，防止同名库落到另一台写主或只读副本。
     */
    public static function assertNamedTarget(
        \Doctrine\DBAL\Connection $conn,
        MigrationDialect $dialect,
        string $targetKey,
        ?string $expectedServerId = null,
        ?string $expectedRole = null,
    ): void {
        $observed = MigrationDownPolicy::probeTarget($conn, $dialect);
        $parts = parse_url($targetKey);
        $pathParts = is_array($parts) ? explode('/', trim((string) ($parts['path'] ?? ''), '/')) : [];
        $expectedDatabase = $pathParts[0] ?? '';
        $expectedSchema = $dialect === MigrationDialect::Postgres ? ($pathParts[1] ?? '') : $expectedDatabase;
        if ($expectedServerId === null || trim($expectedServerId) === '') {
            throw new MigrationConsistencyException('命名迁移连接缺少登记的服务端物理身份（server_id），禁止执行');
        }
        if ($expectedRole === null || trim($expectedRole) === '') {
            throw new MigrationConsistencyException('命名迁移连接缺少预期迁移账号，禁止执行');
        }
        if ($expectedServerId !== $observed['server_id']
            || $expectedDatabase !== $observed['database']
            || $expectedSchema !== $observed['schema']
            || !self::roleMatches($dialect, $observed['role'], trim($expectedRole))
        ) {
            throw new MigrationConsistencyException('命名迁移连接的实测服务端物理身份、迁移账号、写主角色、库名或 schema 与登记值不一致');
        }
    }

    private static function roleMatches(MigrationDialect $dialect, string $observedRole, string $expectedRole): bool
    {
        if ($dialect === MigrationDialect::Postgres) {
            return hash_equals($expectedRole, $observedRole);
        }
        if (hash_equals($expectedRole, $observedRole)) {
            return true;
        }
        $at = strrpos($observedRole, '@');

        return $at !== false && $at > 0 && hash_equals($expectedRole, substr($observedRole, 0, $at));
    }

    public static function defaultMigrationsDir(string $serverRoot, string $namespace): string
    {
        if ($namespace === 'host') {
            return rtrim($serverRoot, '/') . '/plugin/sandadmin/database/migrations';
        }

        return rtrim($serverRoot, '/') . '/plugin/' . $namespace . '/database/migrations';
    }

    /**
     * 按平台选迁移目录。宿主沿用「PG 根部、MySQL mysql/」；插件按 D02 包布局
     * 优先采用 manifest.json 的 migrations.directories 声明，缺省时采用 database/migrations/<driver>。
     */
    public static function resolveMigrationsDir(string $baseDir, MigrationDialect $dialect, string $namespace = 'host'): string
    {
        if ($namespace !== 'host') {
            $driverKey = $dialect === MigrationDialect::Mysql ? 'mysql' : 'pgsql';
            $packageRoot = dirname(rtrim($baseDir, '/'), 2);
            $declared = self::declaredPluginMigrationDir($packageRoot, $namespace, $driverKey);
            $dir = $declared ?? rtrim($baseDir, '/') . '/' . $driverKey;
            if (!is_dir($dir)) {
                throw new MigrationException("插件 {$namespace} 的 {$driverKey} 迁移目录不存在：{$dir}");
            }

            return $dir;
        }
        if ($dialect === MigrationDialect::Postgres) {
            return $baseDir;
        }
        $mysqlDir = rtrim($baseDir, '/') . '/mysql';
        if (!is_dir($mysqlDir)) {
            throw new MigrationException(
                "MySQL 迁移目录不存在：{$mysqlDir}"
                . '（MySQL 对等迁移文件须放在迁移目录的 mysql/ 子目录）'
            );
        }

        return $mysqlDir;
    }

    /**
     * 读取插件包清单声明的方言迁移目录；只接受包内相对路径，拒绝借路径穿越换目录。
     */
    private static function declaredPluginMigrationDir(string $packageRoot, string $namespace, string $driverKey): ?string
    {
        $manifestPath = rtrim($packageRoot, '/') . '/manifest.json';
        if (!is_file($manifestPath)) {
            return null;
        }
        $raw = file_get_contents($manifestPath);
        if (!is_string($raw)) {
            throw new MigrationException("插件 {$namespace} 的 manifest.json 不可读");
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            throw new MigrationException("插件 {$namespace} 的 manifest.json 不是合法 JSON");
        }
        $migrations = $decoded['migrations'] ?? null;
        if (!is_array($migrations)) {
            return null;
        }
        $declaredNamespace = $migrations['namespace'] ?? null;
        if (is_string($declaredNamespace) && $declaredNamespace !== $namespace) {
            throw new MigrationException(
                "插件 {$namespace} 的迁移清单命名空间 {$declaredNamespace} 与目标命名空间不一致"
            );
        }
        $directories = $migrations['directories'] ?? null;
        if (!is_array($directories)) {
            return null;
        }
        $relative = $directories[$driverKey] ?? null;
        if ($relative === null) {
            return null;
        }
        if (!is_string($relative) || !self::validPackageRelativePath($relative)) {
            throw new MigrationException("插件 {$namespace} 声明的 {$driverKey} 迁移目录非法");
        }

        return rtrim($packageRoot, '/') . '/' . $relative;
    }

    private static function validPackageRelativePath(string $path): bool
    {
        if ($path === '' || strlen($path) > 240 || str_starts_with($path, '/') || str_contains($path, "\0")) {
            return false;
        }
        foreach (explode('/', $path) as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..' || preg_match('/^[A-Za-z0-9_.-]+$/', $segment) !== 1) {
                return false;
            }
        }

        return true;
    }

    private static function status(MigrationRunner $runner): int
    {
        $status = $runner->status();
        echo '账本形状：' . $status['ledger_shape'] . "\n";
        if (is_array($status['target'])) {
            $target = $status['target'];
            if (is_string($target['dialect'] ?? null) && is_string($target['database'] ?? null) && is_string($target['schema'] ?? null)) {
                echo '物理目标：' . $target['dialect'] . '/' . $target['database']
                    . '/' . $target['schema'] . "\n";
            }
        }
        if ($status['namespace'] !== null) {
            echo '目标命名空间：' . $status['namespace'] . "\n";
        }
        if ($status['unknown_namespaces'] !== []) {
            echo '未知命名空间：' . implode(', ', $status['unknown_namespaces']) . "\n";
        }
        if ($status['rows'] === []) {
            echo "账本为空\n";
        }
        foreach ($status['rows'] as $row) {
            echo implode(' ', [
                $row->namespace,
                $row->version,
                $row->direction,
                $row->status,
                $row->filename,
                'release=' . ($row->releaseVersion ?? 'null'),
                "by={$row->appliedBy}",
                "{$row->executionMs}ms",
            ]) . "\n";
        }
        if ($status['pending'] !== []) {
            echo '待执行：' . implode(', ', array_map(
                static fn (MigrationFile $file): string => $file->namespace . '/' . $file->version,
                $status['pending'],
            )) . "\n";
        }
        foreach ($status['open_attempts'] as $attempt) {
            echo '开放意图：' . $attempt->id . ' ' . $attempt->namespace . '/' . $attempt->version
                . ' ' . $attempt->direction . ' ' . $attempt->state
                . ' steps=' . $attempt->completedSteps . '/' . $attempt->stepCount . "\n";
        }

        return $status['open_attempts'] === [] ? 0 : 4;
    }

    private static function diagnose(MigrationRunner $runner, ?string $attemptId): int
    {
        $diagnosis = $runner->diagnose($attemptId);
        $shape = is_string($diagnosis['ledger_shape'] ?? null) ? $diagnosis['ledger_shape'] : 'unknown';
        echo '账本形状：' . $shape . "\n";
        $schemaProblems = $diagnosis['schema_problems'] ?? [];
        if (!is_array($schemaProblems)) {
            $schemaProblems = [];
        }
        foreach ($schemaProblems as $problem) {
            if (is_string($problem)) {
                echo '结构清单：' . self::sanitize($problem) . "\n";
            }
        }
        $openAttempts = $diagnosis['open_attempts'] ?? [];
        if (!is_array($openAttempts)) {
            $openAttempts = [];
        }
        foreach ($openAttempts as $attempt) {
            if (!$attempt instanceof MigrationAttempt) {
                continue;
            }
            echo '开放意图：' . $attempt->id . ' batch=' . $attempt->batchId
                . ' ' . $attempt->namespace . '/' . $attempt->version
                . ' ' . $attempt->direction . ' ' . $attempt->state
                . ' steps=' . $attempt->completedSteps . '/' . $attempt->stepCount
                . ' error=' . ($attempt->errorCode ?? 'none') . "\n";
        }
        if (($diagnosis['attempt'] ?? null) instanceof MigrationAttempt) {
            $attempt = $diagnosis['attempt'];
            echo '指定意图：' . $attempt->id . ' state=' . $attempt->state
                . ' plan=' . $attempt->planHash . "\n";
        }
        $unknownNamespaces = $diagnosis['unknown_namespaces'] ?? [];
        if (is_array($unknownNamespaces) && $unknownNamespaces !== []) {
            $names = array_values(array_filter($unknownNamespaces, 'is_string'));
            if ($names !== []) {
                echo '未知命名空间：' . implode(', ', $names) . "\n";
            }
        }
        $retiredDiagnostics = $diagnosis['retired_diagnostics'] ?? [];
        if (is_array($retiredDiagnostics)) {
            foreach ($retiredDiagnostics as $item) {
                if (is_string($item)) {
                    echo '退役区间诊断：' . self::sanitize($item) . "\n";
                }
            }
        }
        $classification = $diagnosis['failure_classification'] ?? null;
        if (is_array($classification) && is_string($classification['scenario'] ?? null) && is_string($classification['summary'] ?? null)) {
            echo '失败分类：' . $classification['scenario'] . ' — ' . self::sanitize($classification['summary']) . "\n";
        }
        $actions = $diagnosis['available_actions'] ?? [];
        if (!is_array($actions)) {
            $actions = [];
        }
        foreach ($actions as $action) {
            if (is_string($action)) {
                echo '可用结案动作：' . $action . "\n";
            }
        }

        return ($openAttempts === [] && $schemaProblems === []) ? 0 : 4;
    }

    /**
     * @param array{recovery_point: string, executed: list<array{namespace: string, version: string, execution_ms: int}>} $report
     */
    private static function printReport(string $label, array $report): void
    {
        if ($report['executed'] === []) {
            echo "无待执行迁移\n";

            return;
        }
        echo "恢复点引用已登记，执行器未验证备份可恢复：{$report['recovery_point']}\n";
        foreach ($report['executed'] as $item) {
            echo "{$label} {$item['namespace']}/{$item['version']} 完成 {$item['execution_ms']}ms\n";
        }
    }

    private static function sanitize(string $message): string
    {
        $message = preg_replace(
            '~([a-z][a-z0-9+.-]*://[^:/\s]+:)[^@\s]+@~i',
            '$1[REDACTED]@',
            $message,
        ) ?? $message;
        $message = preg_replace(
            '~(?i)(password|passwd|pwd|secret|token)=([^\s;&]+)~',
            '$1=[REDACTED]',
            $message,
        ) ?? $message;

        return $message;
    }

    private static function usage(): void
    {
        fwrite(STDERR, <<<'TXT'
            用法：php plugin/sandadmin/bin/migrate.php <命令> [选项]
              status [--namespace=host]                         只读打印物理目标、账本、pending、未知命名空间与开放意图
              diagnose [--attempt=<id>] [--namespace=host]       只读打印结构清单问题、失败分类、开放意图与可结案动作
              up --recovery-point=<ref> [--to=0007] [--namespace=host]
              down --recovery-point=<ref> --to=0003 [--namespace=host]
              reconcile --attempt=<id> --resolve=abort|finalize --evidence=<ref> [--namespace=host]
              reconcile --adopt-legacy-baseline --recovery-point=<ref> --evidence=<ref>
            选项：
              --dsn=<scheme://u:p@host:port/db>  常规连接串；down 禁止显式传入
              --connection=<name>                已登记的宿主或插件命名迁移连接（与 --dsn 二选一）
              --namespace=<ns>                   目标迁移命名空间，默认 host
              --schema=<name>                    目标 schema（PostgreSQL 可选，默认 public）
              --migrations=<dir>                 迁移目录，默认宿主或对应插件的 database/migrations
            退出码：0 成功/一致；1 基础设施；2 用法；3 锁占用；4 不一致/开放意图/结果未知；
                    5 已知执行失败且开放意图保留；6 down 门禁拒绝
            TXT);
    }
}
