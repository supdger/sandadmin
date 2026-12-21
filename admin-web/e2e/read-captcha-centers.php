<?php

declare(strict_types=1);

// 生产冒烟专用：按本机 server/.env 读取一次性点选验证码坐标。
// 只用于隔离测试库；不打印任何连接密钥。

$captchaId = $argv[1] ?? '';
if (!is_string($captchaId) || preg_match('/\A[0-9a-f]{64}\z/', $captchaId) !== 1) {
    fwrite(STDERR, "captcha id invalid\n");
    exit(2);
}

$envFile = dirname(__DIR__, 2) . '/server/.env';
if (!is_file($envFile)) {
    fwrite(STDERR, "server/.env missing\n");
    exit(2);
}
$env = parse_ini_file($envFile, false, INI_SCANNER_TYPED);
if (!is_array($env)) {
    fwrite(STDERR, "server/.env unreadable\n");
    exit(2);
}

$value = static function (string $key, string $default = '') use ($env): string {
    $raw = $env[$key] ?? $default;
    return is_scalar($raw) ? trim((string) $raw) : $default;
};

$type = strtolower($value('DB_TYPE', 'pgsql'));
$host = $value('DB_HOST', '127.0.0.1');
$name = $value('DB_NAME');
$user = $value('DB_USER');
$password = $value('DB_PASSWORD');
if ($name === '' || $user === '') {
    fwrite(STDERR, "database env incomplete\n");
    exit(2);
}

if ($type === 'mysql') {
    $port = $value('DB_PORT', '3306');
    $dsn = 'mysql:host=' . $host . ';port=' . $port . ';dbname=' . $name . ';charset=utf8mb4';
} else {
    $port = $value('DB_PORT', '5432');
    $tlsMode = strtolower($value('DB_TLS_MODE', 'disable'));
    $ssl = $tlsMode === 'verify-full' ? 'verify-full' : 'disable';
    $dsn = 'pgsql:host=' . $host . ';port=' . $port . ';dbname=' . $name . ';sslmode=' . $ssl . ';connect_timeout=3';
    if ($ssl === 'verify-full' && $value('DB_TLS_CA') !== '') {
        $dsn .= ';sslrootcert=' . $value('DB_TLS_CA');
    }
}

try {
    $pdo = new PDO($dsn, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $statement = $pdo->prepare('SELECT centers_json FROM sand_system_login_captcha WHERE captcha_key = :key ORDER BY create_time DESC LIMIT 1');
    $statement->execute(['key' => $captchaId]);
    $raw = $statement->fetchColumn();
    $centers = is_string($raw) ? json_decode($raw, true) : null;
    if (!is_array($centers)) {
        throw new RuntimeException('centers missing');
    }
    echo json_encode(array_map('intval', array_values($centers)), JSON_THROW_ON_ERROR), "\n";
} catch (Throwable $error) {
    fwrite(STDERR, "captcha lookup failed\n");
    exit(1);
}
