<?php

declare(strict_types=1);

/**
 * 数据库连接参数只来自环境变量；已安装却缺必需变量时抛错。
 * 未安装时返回空值让安装向导可打开，此时不会发起数据库连接。
 * 解析规则与抛出顺序固定，故按声明顺序逐变量展开，不用闭包（TypePHP 要求调用静态可确定）。
 */
$envFileExists = is_file(base_path() . DIRECTORY_SEPARATOR . '.env');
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

// connections.pgsql 是既有读取方使用的连接键；DB_TYPE=mysql 时它承载同一份
// mysql 活动连接，connections.mysql 供按驱动寻址的新读取方使用。
$connections = ['pgsql' => $connection];
if ($isMysql) {
    $connections['mysql'] = $connection;
}

return [
    'default' => $isMysql ? 'mysql' : 'pgsql',
    'connections' => $connections,
];
