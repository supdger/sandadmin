<?php

declare(strict_types=1);

/**
 * 数据库连接参数只来自环境变量；已安装却缺必需变量时抛错。
 * 未安装时返回空值让安装向导可打开，此时不会发起数据库连接。
 * DB_URL 与离散 DB_* 同时存在时，URL 提供目标与认证，离散项只保留兼容键；
 * 安全传输与冲突细检由安全连接装配层接续。
 */
$envFileExists = is_file(base_path() . DIRECTORY_SEPARATOR . '.env');
$dbUrl = env('DB_URL');
$hasUrl = is_string($dbUrl) && trim($dbUrl) !== '';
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
    if ($envFileExists && !$hasUrl) {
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
    'options' => [
        PDO::ATTR_EMULATE_PREPARES => false,
    ],
    'pool' => [
        'max_connections' => 5,
        'min_connections' => 1,
        'wait_timeout' => 3,
        'idle_timeout' => 60,
        'heartbeat_interval' => 50,
    ],
];
if ($hasUrl) {
    $connection['url'] = $dbUrl;
}

// connections.pgsql 是既有读取方使用的连接键；DB_TYPE=mysql 时它承载同一份
// mysql 活动连接，connections.mysql 供按驱动寻址的新读取方使用。
$connections = ['pgsql' => $connection];
if ($isMysql) {
    $connections['mysql'] = $connection;
}

$replicas = [];
$replicaUrl = env('DB_REPLICA_URL');
if (is_string($replicaUrl) && trim($replicaUrl) !== '') {
    $replica = ['url' => $replicaUrl];
    foreach (['MODE' => 'tls_mode', 'CA' => 'tls_ca', 'CERT' => 'tls_cert', 'KEY' => 'tls_key'] as $suffix => $key) {
        $value = env('DB_REPLICA_TLS_' . $suffix);
        if (is_string($value) && $value !== '') {
            $replica[$key] = $value;
        }
    }
    $replicas[] = $replica;
}

$plugins = [];
$pluginEnv = array_merge($_SERVER, $_ENV);
foreach ($pluginEnv as $key => $value) {
    if (!is_string($key) || !is_string($value) || str_ends_with($key, '_REPLICA_URL') || preg_match('/^DB_PLUGIN_([A-Z0-9_]+)_URL$/', $key, $matches) !== 1) {
        continue;
    }
    $name = strtolower($matches[1]);
    $prefix = 'DB_PLUGIN_' . $matches[1] . '_';
    $readPluginValue = static function (string $suffix) use ($prefix) {
        $value = env($prefix . $suffix);

        return is_string($value) && $value !== '' ? $value : null;
    };
    $replicaValue = $readPluginValue->__invoke('REPLICA_URL');
    $primaryTls = [];
    foreach (['MODE' => 'tls_mode', 'CA' => 'tls_ca', 'CERT' => 'tls_cert', 'KEY' => 'tls_key'] as $suffix => $key) {
        $value = $readPluginValue->__invoke('TLS_' . $suffix);
        if (is_string($value) && $value !== '') {
            $primaryTls[$key] = $value;
        }
    }
    $replicaTls = [];
    foreach (['MODE' => 'tls_mode', 'CA' => 'tls_ca', 'CERT' => 'tls_cert', 'KEY' => 'tls_key'] as $suffix => $key) {
        $value = $readPluginValue->__invoke('REPLICA_TLS_' . $suffix);
        if (is_string($value) && $value !== '') {
            $replicaTls[$key] = $value;
        }
    }
    $plugin = [
        'owner' => $readPluginValue->__invoke('OWNER') ?? 'sand-' . strtolower((string) preg_replace('/_+/', '-', $name)),
        'target_key' => $readPluginValue->__invoke('TARGET_KEY') ?? $name,
        'connections_per_process' => (int) ($readPluginValue->__invoke('CONNECTIONS_PER_PROCESS') ?? 1),
        'outbox' => 'none',
        'audit_sink' => 'none',
        'epoch' => $readPluginValue->__invoke('EPOCH') ?? env('DB_TOPOLOGY_EPOCH'),
        'table_prefix' => $readPluginValue->__invoke('TABLE_PREFIX') ?? 'sand_' . $name . '_',
        'primary' => array_merge(['url' => $value], $primaryTls),
    ];
    if (is_string($replicaValue) && $replicaValue !== '') {
        $plugin['replica'] = array_merge(['url' => $replicaValue], $replicaTls);
    }
    $plugins[$name] = $plugin;
}

$maxLag = env('DB_REPLICA_MAX_LAG_SECONDS', 10);
$sticky = env('DB_STICKY_SECONDS', 15);
if (!is_numeric($maxLag) || (int) $maxLag != $maxLag) {
    throw new \RuntimeException('DB_REPLICA_MAX_LAG_SECONDS 必须是整数秒数');
}
if (!is_numeric($sticky) || (int) $sticky != $sticky) {
    throw new \RuntimeException('DB_STICKY_SECONDS 必须是整数秒数');
}

$databaseConfig = [
    'default' => $isMysql ? 'mysql' : 'pgsql',
    'connections' => $connections,
    'topology' => [
        'primary' => $connection,
        'replicas' => $replicas,
        'epoch' => env('DB_TOPOLOGY_EPOCH'),
    ],
    'deployment_domain' => env('DB_DEPLOYMENT_DOMAIN', 'local'),
    'routing' => [
        'max_lag_seconds' => is_numeric($maxLag) ? (int) $maxLag : 10,
        'sticky_seconds' => is_numeric($sticky) ? (int) $sticky : 15,
    ],
    'plugins' => $plugins,
];
// 拓扑一旦声明副本或插件连接，启动期必须完成形状/代次/预算/重复目标校验；
// 未声明时保留安装向导的空库形状，不在配置装载期强制连接数据库。
if ($replicas !== [] || $plugins !== []) {
    Sandadmin\Infra\Db\ConnectionRegistry::fromConfig($databaseConfig);
}

return $databaseConfig;
