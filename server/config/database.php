<?php

declare(strict_types=1);

/**
 * 数据库连接参数只来自环境变量；已安装却缺必需变量时抛错。
 * 未安装时返回空值让安装向导可打开，此时不会发起数据库连接。
 * 解析规则与抛出顺序固定，故按声明顺序逐变量展开，不用闭包（TypePHP 要求调用静态可确定）。
 */
$setupLayout = \Sandadmin\Module\Setup\SetupLayout::fromServerRoot(base_path(false));
$envFileExists = is_file($setupLayout->envFile);
// 值 true 表示允许空字符串（仅 DB_PASSWORD）。
$requiredEnvKeys = [
    'DB_HOST' => false,
    'DB_PORT' => false,
    'DB_NAME' => false,
    'DB_USER' => false,
    'DB_PASSWORD' => true,
];
$databaseUrl = env('DB_URL', '');
$databaseUrl = is_string($databaseUrl) ? trim($databaseUrl) : '';
$hasDatabaseUrl = $databaseUrl !== '';
$envValues = [];
foreach ($requiredEnvKeys as $name => $allowEmpty) {
    $value = env($name);
    if (is_string($value) && ($allowEmpty || $value !== '')) {
        $envValues[$name] = $value;
        continue;
    }
    if ($envFileExists && !$hasDatabaseUrl) {
        throw new \RuntimeException("缺少必需的环境变量 {$name}：请在宿主根目录 .env 中设置，不存在默认值。");
    }
    $envValues[$name] = '';
}

$dbType = env('DB_TYPE');
if ((!is_string($dbType) || trim($dbType) === '') && $hasDatabaseUrl && preg_match('/^([A-Za-z][A-Za-z0-9+.-]*):\/\//', $databaseUrl, $databaseUrlMatches) === 1) {
    $dbType = strtolower($databaseUrlMatches[1]);
}
$dbType = is_string($dbType) && trim($dbType) !== '' ? $dbType : 'pgsql';
$normalizedType = str_replace('-', '_', strtolower($dbType));
$isMysql = in_array($normalizedType, ['mysql', 'mysqli', 'pdo_mysql'], true);
$isPgsql = in_array($normalizedType, ['pgsql', 'postgres', 'postgresql', 'pdo_pgsql'], true);
$driver = $isMysql ? 'mysql' : ($isPgsql ? 'pgsql' : $dbType);
$pdoDriver = $isMysql ? 'pdo_mysql' : 'pdo_pgsql';
$charset = $isMysql ? 'utf8mb4' : 'utf8';
$collation = $isMysql ? 'utf8mb4_unicode_ci' : 'utf8';
$dbCharset = env('DB_CHARSET');
$dbCharset = is_string($dbCharset) && trim($dbCharset) !== '' ? $dbCharset : ($hasDatabaseUrl ? '' : $charset);
$dbCollation = env('DB_COLLATION');
$dbCollation = is_string($dbCollation) && trim($dbCollation) !== '' ? $dbCollation : $collation;

$appEnvironment = env('APP_ENV', 'dev');
$appEnvironment = is_string($appEnvironment) ? $appEnvironment : 'dev';
$connectionMode = env('DB_CONNECTION_MODE', 'direct');
$connectionMode = is_string($connectionMode) ? $connectionMode : 'direct';
$allowInsecureTransport = env('DB_ALLOW_INSECURE_TRANSPORT', 'false');
$allowInsecureTransport = in_array(strtolower((string) $allowInsecureTransport), ['1', 'true', 'yes', 'on'], true);
$insecureTransportRef = env('DB_INSECURE_TRANSPORT_REF', '');
$insecureTransportRef = is_string($insecureTransportRef) ? $insecureTransportRef : '';
$tls = [
    'mode' => env('DB_TLS_MODE', ''),
    'ca' => env('DB_TLS_CA', ''),
    'cert' => env('DB_TLS_CERT', ''),
    'key' => env('DB_TLS_KEY', ''),
];
foreach ($tls as $tlsKey => $tlsValue) {
    $tls[$tlsKey] = is_string($tlsValue) ? trim($tlsValue) : '';
}

$dbPort = trim($envValues['DB_PORT']);

$connection = [
    'driver' => $driver,
    'url' => $databaseUrl,
    'app_env' => $appEnvironment,
    'connection_mode' => $connectionMode,
    'allow_insecure_transport' => $allowInsecureTransport,
    'insecure_transport_ref' => $insecureTransportRef,
    'tls' => $tls,
    'host' => $envValues['DB_HOST'],
    'port' => $dbPort !== '' ? $dbPort : null,
    'database' => $envValues['DB_NAME'],
    'username' => $envValues['DB_USER'],
    'password' => $envValues['DB_PASSWORD'],
    'connect_timeout' => (int) env('DB_CONNECT_TIMEOUT', 2),
    'charset' => $dbCharset,
    'collation' => $dbCollation,
    'prefix' => env('DB_PREFIX', ''),
    'strict' => true,
    'engine' => null,
    // libpq GSSAPI 协商默认由 PGGSSENCMODE 环境变量控制（见 support/gssencmode.php）。
    // illuminate/database 的 PostgresConnector 只按白名单拼 DSN，不支持自定义
    // 'dsn' 或任意连接参数，故本路径不提供 gssencmode 配置键，由环境变量统一生效。
    'options' => [
        PDO::ATTR_EMULATE_PREPARES => false, // Must be false for Swoole and Swow drivers.
    ],
    'pool' => [
        'max_connections' => 5,
        'min_connections' => 1,
        'wait_timeout' => 3,
        'idle_timeout' => 60,
        'heartbeat_interval' => 50,
    ],
];

// 副本与独立迁移账号按分项目标连接，不能继承主库 URL；URL 里的端口、字符集和 TLS 参数在分项缺省时沿用。
$primary = $hasDatabaseUrl && \Sandadmin\Infra\Db\DatabaseConfig::isComplete($connection)
    ? \Sandadmin\Infra\Db\DatabaseConfig::normalize($connection)
    : null;
$splitBase = $connection;
$splitBase['url'] = '';
if ($primary !== null) {
    $splitBase['charset'] = $primary['charset'];
    $urlValues = \Sandadmin\Module\Setup\SetupEnvironment::databaseValues(['DB_URL' => $databaseUrl]);
    foreach (['mode' => 'DB_TLS_MODE', 'ca' => 'DB_TLS_CA', 'cert' => 'DB_TLS_CERT', 'key' => 'DB_TLS_KEY'] as $tlsKey => $envName) {
        if ($tls[$tlsKey] === '') {
            $splitBase['tls'][$tlsKey] = $urlValues[$envName] ?? '';
        }
    }
}
$primaryPort = $primary !== null ? $primary['port'] : (int) $envValues['DB_PORT'];

// 只读副本只有显式登记才存在；任一 DB_READ_* 形状残缺即拒绝启动，禁止静默回主库。
$readHost = env('DB_READ_HOST');
$readHost = is_string($readHost) ? trim($readHost) : '';
$readPort = env('DB_READ_PORT');
if (is_string($readPort) && trim($readPort) !== '' && preg_match('/^\d+$/', trim($readPort)) !== 1) {
    throw new \RuntimeException('DB_READ_PORT 必须是正整数端口，残缺或非法的只读副本配置不得静默回落。');
}
$readPort = is_string($readPort) && preg_match('/^\d+$/', trim($readPort)) === 1 ? (int) trim($readPort) : $primaryPort;
$readDatabase = env('DB_READ_NAME');
$readDatabase = is_string($readDatabase) ? trim($readDatabase) : '';
$readUser = env('DB_READ_USER');
$readUser = is_string($readUser) ? trim($readUser) : '';
$readPassword = env('DB_READ_PASSWORD');
$readPassword = is_string($readPassword) ? $readPassword : '';
$readConnection = null;
if ($readHost !== '' || $readDatabase !== '' || $readUser !== '' || $readPassword !== '' || (is_string(env('DB_READ_PORT')) && trim((string) env('DB_READ_PORT')) !== '')) {
    if ($readHost === '' || $readDatabase === '' || $readUser === '') {
        throw new \RuntimeException('DB_READ_HOST、DB_READ_NAME、DB_READ_USER 必须同时配置；未登记只读副本时不得静默回落主库。');
    }
    $readConnection = $splitBase;
    $readConnection['host'] = $readHost;
    $readConnection['port'] = $readPort;
    $readConnection['database'] = $readDatabase;
    $readConnection['username'] = $readUser;
    $readConnection['password'] = $readPassword;
}

// 迁移连接引用独立配置。没有 DB_MIGRATION_URL/DB_MIGRATION_USER 时只登记定义、
// 不生成可用凭据；CLI --connection 此时明确失败，不会偷用运行账号获取 DDL 权限。
$migrationUrl = env('DB_MIGRATION_URL');
$migrationUrl = is_string($migrationUrl) ? trim($migrationUrl) : '';
$migrationHost = env('DB_MIGRATION_HOST');
$migrationHost = is_string($migrationHost) ? trim($migrationHost) : '';
$migrationPort = env('DB_MIGRATION_PORT');
if (is_string($migrationPort) && trim($migrationPort) !== '' && preg_match('/^\d+$/', trim($migrationPort)) !== 1) {
    throw new \RuntimeException('DB_MIGRATION_PORT 必须是正整数端口，残缺或非法的迁移配置不得静默回落。');
}
$migrationPort = is_string($migrationPort) && preg_match('/^\d+$/', trim($migrationPort)) === 1 ? (int) trim($migrationPort) : $primaryPort;
$migrationDatabase = env('DB_MIGRATION_NAME');
$migrationDatabase = is_string($migrationDatabase) ? trim($migrationDatabase) : '';
$migrationUser = env('DB_MIGRATION_USER');
$migrationUser = is_string($migrationUser) ? trim($migrationUser) : '';
$migrationPassword = env('DB_MIGRATION_PASSWORD');
$migrationPassword = is_string($migrationPassword) ? $migrationPassword : '';
$migrationServerId = env('DB_MIGRATION_SERVER_ID');
$migrationServerId = is_string($migrationServerId) ? trim($migrationServerId) : '';
$migrationConnection = null;
$migrationPartsProvided = $migrationHost !== '' || $migrationDatabase !== '' || $migrationUser !== '' || $migrationPassword !== ''
    || (is_string(env('DB_MIGRATION_PORT')) && trim((string) env('DB_MIGRATION_PORT')) !== '');
if ($migrationUrl !== '' && $migrationPartsProvided) {
    throw new \RuntimeException('DB_MIGRATION_URL 与 DB_MIGRATION_HOST/PORT/NAME/USER/PASSWORD 分项只能二选一，禁止混用。');
}
if ($migrationUrl !== '') {
    $migrationConnection = [
        'url' => $migrationUrl,
        'connect_timeout' => (int) env('DB_CONNECT_TIMEOUT', 2),
    ];
} elseif ($migrationUser !== '') {
    $migrationConnection = $splitBase;
    if ($migrationHost === '' || $migrationDatabase === '') {
        throw new \RuntimeException('DB_MIGRATION_HOST、DB_MIGRATION_NAME、DB_MIGRATION_USER 必须同时配置，禁止借用运行连接目标。');
    }
    $migrationConnection['host'] = $migrationHost;
    $migrationConnection['port'] = $migrationPort;
    $migrationConnection['database'] = $migrationDatabase;
    $migrationConnection['username'] = $migrationUser;
    $migrationConnection['password'] = $migrationPassword;
} elseif ($migrationPartsProvided) {
    throw new \RuntimeException('DB_MIGRATION_HOST/DB_MIGRATION_NAME/DB_MIGRATION_PASSWORD 必须与 DB_MIGRATION_USER 一起配置，禁止回退运行账号。');
}

$schema = env('DB_SCHEMA', 'public');
if (!is_string($schema) || preg_match('/^[A-Za-z0-9_]+$/', $schema) !== 1) {
    throw new \RuntimeException('DB_SCHEMA 只能包含字母、数字、下划线，非法值不得静默回退 public。');
}
$targetScheme = $isMysql ? 'mysql' : 'pgsql';
$runtimeTargetKey = $targetScheme . '://' . ($primary['host'] ?? $connection['host']) . ':' . ($primary['port'] ?? $connection['port'])
    . '/' . ($primary['dbname'] ?? $connection['database']) . ($isMysql ? '' : '/' . $schema);
$readTargetKey = is_array($readConnection)
    ? $targetScheme . '://' . $readConnection['host'] . ':' . $readConnection['port'] . '/' . $readConnection['database']
        . ($isMysql ? '' : '/' . $schema)
    : '';
$migrationTargetKey = $runtimeTargetKey;
if (is_array($migrationConnection) && ($migrationConnection['url'] ?? '') === '') {
    $migrationTargetKey = $targetScheme . '://' . $migrationConnection['host'] . ':' . $migrationConnection['port']
        . '/' . $migrationConnection['database'] . ($isMysql ? '' : '/' . $schema);
}
if (is_array($migrationConnection) && is_string($migrationConnection['url'] ?? null) && $migrationConnection['url'] !== '') {
    $urlParts = parse_url($migrationConnection['url']);
    $urlScheme = is_array($urlParts) && is_string($urlParts['scheme'] ?? null) ? strtolower($urlParts['scheme']) : '';
    $urlDialect = str_contains($urlScheme, 'mysql') ? 'mysql' : (str_contains($urlScheme, 'pgsql') || str_contains($urlScheme, 'postgres') ? 'pgsql' : '');
    $urlHost = is_array($urlParts) && is_string($urlParts['host'] ?? null) ? $urlParts['host'] : '';
    $urlDatabase = is_array($urlParts) && is_string($urlParts['path'] ?? null) ? trim($urlParts['path'], '/') : '';
    $urlPort = is_array($urlParts) && is_int($urlParts['port'] ?? null) ? $urlParts['port'] : ($urlDialect === 'mysql' ? 3306 : 5432);
    if ($urlDialect === '' || $urlDialect !== $targetScheme || $urlHost === '' || $urlDatabase === '') {
        throw new \RuntimeException('DB_MIGRATION_URL 必须与 DB_TYPE 使用同一数据库方言，并能生成无凭据目标摘要');
    }
    $migrationTargetKey = $targetScheme . '://' . $urlHost . ':' . $urlPort . '/' . $urlDatabase . ($isMysql ? '' : '/' . $schema);
}

$connections = ['pgsql' => $connection];
if ($isMysql) {
    $connections['mysql'] = $connection;
}
$connections['default'] = ['write' => $connection];
if (is_array($readConnection)) {
    $connections['default']['read'] = $readConnection;
}
$migrationConnections = [];
if (is_array($migrationConnection)) {
    $migrationConnections['default'] = $migrationConnection;
}

$connectionDefinitions = [
    [
        'name' => 'default',
        'owner' => 'host',
        'owner_plugin' => null,
        'driver' => $pdoDriver,
        'usage' => 'runtime_write',
        'runtime_config_key' => 'database.connections.default.write',
        'migration_config_key' => null,
        'migration_target_key' => $runtimeTargetKey,
        'connections_per_process' => 1,
    ],
    [
        'name' => 'default',
        'owner' => 'host',
        'owner_plugin' => null,
        'driver' => $pdoDriver,
        'usage' => 'migration',
        'runtime_config_key' => null,
        'migration_config_key' => 'database.migration_connections.default',
        'migration_target_key' => $migrationTargetKey,
        'connections_per_process' => 1,
        'server_id' => $migrationServerId !== '' ? $migrationServerId : null,
    ],
];
if (is_array($readConnection)) {
    $connectionDefinitions[] = [
        'name' => 'default',
        'owner' => 'host',
        'owner_plugin' => null,
        'driver' => $pdoDriver,
        'usage' => 'runtime_read',
        'runtime_config_key' => 'database.connections.default.read',
        'migration_config_key' => null,
        'migration_target_key' => $readTargetKey,
        'connections_per_process' => 1,
    ];
}

return [
    // connections.pgsql 是既有读取方使用的连接键；DB_TYPE=mysql 时它承载同一份
    // mysql 活动连接。命名注册表使用下方显式 connection_definitions，不靠该兼容键猜名。
    'default' => $isMysql ? 'mysql' : 'pgsql',
    'connections' => $connections,
    'migration_connections' => $migrationConnections,
    'connection_definitions' => $connectionDefinitions,
    'slow_query_ms' => (int) env('DB_SLOW_QUERY_MS', 1000),
];
