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
$envValues = [];
foreach ($requiredEnvKeys as $name => $allowEmpty) {
    $value = env($name);
    if (is_string($value) && ($allowEmpty || $value !== '')) {
        $envValues[$name] = $value;
        continue;
    }
    if ($envFileExists) {
        throw new \RuntimeException("缺少必需的环境变量 {$name}：请在宿主根目录 .env 中设置，不存在默认值。");
    }
    $envValues[$name] = '';
}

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
    'host' => $envValues['DB_HOST'],
    'port' => (int) $envValues['DB_PORT'],
    'database' => $envValues['DB_NAME'],
    'username' => $envValues['DB_USER'],
    'password' => $envValues['DB_PASSWORD'],
    'connect_timeout' => (int) env('DB_CONNECT_TIMEOUT', 2),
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
// 消息游标密钥与部门版本开关只在启动时读取，不热更新；已安装配置非法即拒绝启动。
if ($envFileExists) {
    $cursorKey = env('DB_CURSOR_HMAC_KEY', '');
    $cursorKey = is_string($cursorKey) ? trim($cursorKey) : '';
    $decodedCursorKey = $cursorKey === '' ? false : base64_decode($cursorKey, true);
    if (!is_string($decodedCursorKey) || strlen($decodedCursorKey) !== 32) {
        throw new \RuntimeException('环境变量 DB_CURSOR_HMAC_KEY 必须是 base64 编码的 32 字节随机密钥。');
    }
    $requireDeptVersion = env('DB_REQUIRE_DEPT_VERSION', 'false');
    $requireDeptVersion = is_string($requireDeptVersion) ? strtolower(trim($requireDeptVersion)) : 'false';
    if (!in_array($requireDeptVersion, ['1', '0', 'true', 'false', 'yes', 'no', 'on', 'off'], true)) {
        throw new \RuntimeException('环境变量 DB_REQUIRE_DEPT_VERSION 只能是 true 或 false。');
    }
}

$connections = ['pgsql' => $connection];
if ($isMysql) {
    $connections['mysql'] = $connection;
}

return [
    'default' => $isMysql ? 'mysql' : 'pgsql',
    'connections' => $connections,
];
