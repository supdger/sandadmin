<?php

declare(strict_types=1);

/**
 * 数据库连接参数只来自环境变量；已安装却缺必需变量时抛错。
 * 未安装时返回空值让安装向导可打开，此时不会发起数据库连接。
 */
$resolve = static function (string $name, mixed $value, bool $allowEmpty = false): string {
    if (is_string($value) && ($allowEmpty || $value !== '')) {
        return $value;
    }
    if (is_file(base_path() . DIRECTORY_SEPARATOR . '.env')) {
        throw new \RuntimeException("缺少必需的环境变量 {$name}：请在宿主根目录 .env 中设置，不存在默认值。");
    }

    return '';
};

$dbType = env('DB_TYPE', 'pgsql');
$dbType = is_string($dbType) ? $dbType : 'pgsql';
$normalizedType = str_replace('-', '_', strtolower($dbType));
$isMysql = in_array($normalizedType, ['mysql', 'mysqli', 'pdo_mysql'], true);
$isPgsql = in_array($normalizedType, ['pgsql', 'postgres', 'postgresql', 'pdo_pgsql'], true);
$driver = $isMysql ? 'mysql' : ($isPgsql ? 'pgsql' : $dbType);
$charset = $isMysql ? 'utf8mb4' : 'utf8';
$collation = $isMysql ? 'utf8mb4_unicode_ci' : 'utf8';

$connection = [
    'driver' => $driver,
    'host' => $resolve('DB_HOST', env('DB_HOST')),
    'port' => (int) $resolve('DB_PORT', env('DB_PORT')),
    'database' => $resolve('DB_NAME', env('DB_NAME')),
    'username' => $resolve('DB_USER', env('DB_USER')),
    'password' => $resolve('DB_PASSWORD', env('DB_PASSWORD'), true),
    'charset' => env('DB_CHARSET', $charset),
    'collation' => env('DB_COLLATION', $collation),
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
