<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Setup;

use Closure;
use PDO;
use Sandadmin\Application\Error\ErrorText;
use Sandadmin\Contract\Generated\ErrorCodeRegistry;
use Sandadmin\Infra\Migration\MigrationCommand;

/**
 * 网页首次安装。安装前宿主配置和数据库都不可用，因此这里只使用安装期 PDO；
 * 请求结束不写进程级状态，安装完成后的运行配置靠 worker 优雅重载接管。
 */
final class SetupService
{
    /** @var Closure(array<string, string>): PDO */
    private readonly Closure $connectDatabase;

    /** @var Closure(array<string, string>, string): int */
    private readonly Closure $runMigration;

    /** @var Closure(string): bool */
    private readonly Closure $signalReload;

    /**
     * @param null|Closure(array<string, string>): PDO $connectDatabase 测试注入
     * @param null|Closure(array<string, string>, string): int $runMigration 测试注入
     * @param null|Closure(string): bool $signalReload 测试注入
     */
    public function __construct(
        private readonly string $serverRoot,
        ?Closure $connectDatabase = null,
        ?Closure $runMigration = null,
        ?Closure $signalReload = null,
    ) {
        if (trim($serverRoot) === '') {
            throw new \InvalidArgumentException(ErrorText::detail('setup_server_root_required'));
        }
        $this->connectDatabase = $connectDatabase ?? self::connectRuntimeDatabase(...);
        $this->runMigration = $runMigration ?? self::runRuntimeMigration(...);
        $this->signalReload = $signalReload ?? self::signalRuntimeReload(...);
    }

    /** @param array<string, string> $values */
    private static function connectRuntimeDatabase(array $values): PDO
    {
        return SetupEnvironment::connectDatabase($values);
    }

    /** @param array<string, string> $env */
    private static function runRuntimeMigration(array $env, string $root): int
    {
        return MigrationCommand::execute(
            [
                'migrate.php',
                'up',
                '--dsn=' . SetupEnvironment::databaseUrl($env),
                '--recovery-point=' . 'initial-install-' . gmdate('Ymd-His'),
            ],
            $root,
            null,
            [
                'APP_ENV' => $env['APP_ENV'] ?? 'local',
                'DB_TYPE' => $env['DB_TYPE'] ?? '',
                'DB_HOST' => $env['DB_HOST'] ?? '',
                'DB_PORT' => $env['DB_PORT'] ?? '',
                'DB_NAME' => $env['DB_NAME'] ?? '',
                'DB_USER' => $env['DB_USER'] ?? '',
                'DB_PASSWORD' => $env['DB_PASSWORD'] ?? '',
            ],
        );
    }

    private static function signalRuntimeReload(string $root): bool
    {
        if (!function_exists('posix_kill') || !defined('SIGUSR2')) {
            return false;
        }
        $pidFile = $root . '/runtime/webman.pid';
        $raw = is_file($pidFile) ? file_get_contents($pidFile) : false;
        $pid = is_string($raw) && preg_match('/^\d+$/', trim($raw)) === 1 ? (int) trim($raw) : 0;

        return $pid > 0 && @posix_kill($pid, SIGUSR2);
    }

    public static function runtime(): self
    {
        return new self(dirname(__DIR__, 5));
    }

    /**
     * installed 采用“锁文件或已存在管理员任一成立即视为已安装”的防重装口径；
     * admin_exists 单独返回，便于排查锁丢失但账号已建好的半完成状态。
     *
     * @return array{installed: bool, lock_exists: bool, admin_exists: bool|null}
     */
    public function status(): array
    {
        $lockExists = is_file($this->installLockPath());
        $adminExists = $this->adminExists();

        return [
            'installed' => $lockExists || $adminExists === true,
            'lock_exists' => $lockExists,
            'admin_exists' => $adminExists,
        ];
    }

    /** SPA 重定向只关心是否已安装；锁在就不再为每次页面进站额外连数据库。 */
    public function isInstalled(): bool
    {
        if (is_file($this->installLockPath())) {
            return true;
        }

        return $this->adminExists() === true;
    }

    /**
     * @return array{passed: bool, items: list<array{key: string, name: string, ok: bool, detail: string}>}
     */
    public function environmentCheck(): array
    {
        $this->assertNotInstalled();
        // 先把令牌文件备好；写权限问题仍由下面的逐项检查反馈，不能让环境检查先变成 500。
        $tokenReady = $this->tryEnsureSetupToken();
        $items = [];
        $phpOk = version_compare(PHP_VERSION, '8.4.0', '>=');
        $items[] = [
            'key' => 'php_version',
            'name' => ErrorText::detail('setup_php_version_name'),
            'ok' => $phpOk,
            'detail' => ErrorText::detail($phpOk ? 'setup_php_version_ok' : 'setup_php_version_fail', ['version' => PHP_VERSION]),
        ];

        $databaseDriver = extension_loaded('pdo_pgsql') || extension_loaded('pdo_mysql');
        $driverNames = [];
        if (extension_loaded('pdo_pgsql')) {
            $driverNames[] = 'pdo_pgsql';
        }
        if (extension_loaded('pdo_mysql')) {
            $driverNames[] = 'pdo_mysql';
        }
        $items[] = [
            'key' => 'database_driver',
            'name' => ErrorText::detail('setup_database_driver_name'),
            'ok' => $databaseDriver,
            'detail' => $databaseDriver
                ? ErrorText::detail('setup_database_driver_enabled', ['drivers' => implode(', ', $driverNames)])
                : ErrorText::detail('setup_database_driver_missing'),
        ];

        foreach (['openssl' => 'setup_openssl_name', 'mbstring' => 'setup_mbstring_name'] as $extension => $nameKey) {
            $loaded = extension_loaded($extension);
            $items[] = [
                'key' => 'extension_' . $extension,
                'name' => ErrorText::detail($nameKey),
                'ok' => $loaded,
                'detail' => $loaded
                    ? ErrorText::detail('setup_extension_enabled')
                    : ErrorText::detail('setup_extension_missing', ['extension' => $extension]),
            ];
        }

        $runtimePath = $this->serverRoot . '/runtime';
        $runtimeWritable = is_dir($runtimePath) ? is_writable($runtimePath) : is_writable($this->serverRoot);
        $items[] = [
            'key' => 'runtime_writable',
            'name' => ErrorText::detail('setup_runtime_writable_name'),
            'ok' => $runtimeWritable,
            'detail' => ErrorText::detail($runtimeWritable ? 'setup_runtime_writable_ok' : 'setup_runtime_writable_fail'),
        ];
        $items[] = [
            'key' => 'setup_token',
            'name' => ErrorText::detail('setup_token_name'),
            'ok' => $tokenReady,
            'detail' => ErrorText::detail($tokenReady ? 'setup_token_ok' : 'setup_token_fail'),
        ];

        // 原子替换 .env 需要先在同目录写临时文件，所以这里必须检查目录而不是只检查已有文件。
        $envWritable = is_writable($this->serverRoot);
        $items[] = [
            'key' => 'config_writable',
            'name' => ErrorText::detail('setup_config_writable_name'),
            'ok' => $envWritable,
            'detail' => ErrorText::detail($envWritable ? 'setup_config_writable_ok' : 'setup_config_writable_fail'),
        ];

        $passed = true;
        foreach ($items as $item) {
            if (!$item['ok']) {
                $passed = false;
                break;
            }
        }

        return ['passed' => $passed, 'items' => $items];
    }

    /**
     * @param array<string, mixed> $body
     * @return array{ok: true, driver: string, server_version: string, message: string}
     */
    public function testDatabase(array $body, string $setupToken): array
    {
        $this->assertNotInstalled();
        $this->assertSetupToken($setupToken);
        $database = $this->databaseInput($body);
        $pdo = $this->connectChecked($this->databaseForCheck($database, $this->existingEnv()));
        try {
            $version = $this->serverVersion($pdo);
            $this->assertSupportedVersion($pdo, $version);
        } finally {
            unset($pdo);
        }

        return [
            'ok' => true,
            'driver' => $database['DB_TYPE'],
            'server_version' => $version,
            'message' => ErrorText::detail('setup_db_connect_ok'),
        ];
    }

    /**
     * @param array<string, mixed> $body
     * @return array{installed: true, admin_user_id: int, reload_signaled: bool, message: string}
     */
    public function install(array $body, string $setupToken, ?string $siteOrigin): array
    {
        $this->assertNotInstalled();
        $this->assertSetupToken($setupToken);
        $database = $this->databaseInput($body);
        $admin = $this->adminInput($body);

        $lockHandle = $this->acquireInstallingLock();
        try {
            $this->assertNotInstalled();
            $envPath = $this->envPath();
            $previousEnv = is_file($envPath) ? file_get_contents($envPath) : null;
            $previousEnv = is_string($previousEnv) ? $previousEnv : null;
            $existingEnv = $this->existingEnv();
            $env = SetupEnvironment::defaultEnv($database, $existingEnv, $siteOrigin);

            $pdo = $this->connectChecked($this->databaseForCheck($database, $existingEnv));
            $version = $this->serverVersion($pdo);
            $this->assertSupportedVersion($pdo, $version);

            $renderedEnv = SetupEnvironment::renderEnv($env);
            $this->writePrivateFile($envPath, $renderedEnv);
            $migrationDone = false;

            try {
                $migrationCode = ($this->runMigration)($env, $this->serverRoot);
                if ($migrationCode !== 0) {
                    throw new SetupException(
                        ErrorText::detail('setup_migration_failed'),
                        ErrorCodeRegistry::DB_CONNECTION_FAILED,
                        422,
                    );
                }
                $migrationDone = true;

                $adminResult = InitialAdmin::create(
                    $pdo,
                    $admin['username'],
                    $admin['phone'],
                    $admin['nickname'],
                    $admin['password'],
                );
                $userId = $adminResult['user_id'];
                $this->writeInstallLock($userId);
                $this->consumeSetupToken();
            } catch (SetupException $error) {
                if (!$migrationDone) {
                    $this->restoreEnv($envPath, $previousEnv, $renderedEnv);
                }
                throw $error;
            } catch (\Throwable $error) {
                if (!$migrationDone) {
                    $this->restoreEnv($envPath, $previousEnv, $renderedEnv);
                }
                throw new SetupException(
                    ErrorText::detail('setup_install_failed', ['reason' => $this->safeErrorMessage($error, $database['DB_PASSWORD'])]),
                    ErrorCodeRegistry::INTERNAL_ERROR,
                    500,
                );
            } finally {
                unset($pdo);
            }

            $reloadSignaled = ($this->signalReload)($this->serverRoot);

            return [
                'installed' => true,
                'admin_user_id' => $userId,
                'reload_signaled' => $reloadSignaled,
                'message' => ErrorText::detail($reloadSignaled ? 'setup_done_reload' : 'setup_done_no_reload'),
            ];
        } finally {
            flock($lockHandle, LOCK_UN);
            fclose($lockHandle);
        }
    }

    /** @return resource */
    private function acquireInstallingLock()
    {
        $runtime = $this->serverRoot . '/runtime';
        if (!is_dir($runtime) && !@mkdir($runtime, 0775, true) && !is_dir($runtime)) {
            throw new SetupException(ErrorText::detail('setup_runtime_create_failed'), ErrorCodeRegistry::VALIDATION_FAILED, 422);
        }
        $handle = fopen($runtime . '/installing.lock', 'c');
        if ($handle === false) {
            throw new SetupException(ErrorText::detail('setup_install_lock_failed'), ErrorCodeRegistry::VALIDATION_FAILED, 422);
        }
        if (!flock($handle, LOCK_EX | LOCK_NB)) {
            fclose($handle);
            throw new SetupException(
                ErrorText::forCode(ErrorCodeRegistry::SETUP_IN_PROGRESS),
                ErrorCodeRegistry::SETUP_IN_PROGRESS,
                409,
            );
        }

        return $handle;
    }

    private function assertNotInstalled(): void
    {
        if ($this->status()['installed']) {
            throw new SetupException(
                ErrorText::forCode(ErrorCodeRegistry::SETUP_ALREADY_INSTALLED),
                ErrorCodeRegistry::SETUP_ALREADY_INSTALLED,
                409,
            );
        }
    }

    private function assertSetupToken(string $setupToken): void
    {
        $expected = $this->readSetupToken();
        $given = trim($setupToken);
        if ($expected === null || $given === '' || !hash_equals($expected, $given)) {
            throw new SetupException(
                ErrorText::forCode(ErrorCodeRegistry::SETUP_TOKEN_INVALID),
                ErrorCodeRegistry::SETUP_TOKEN_INVALID,
                403,
                ['setup_token' => [ErrorText::forCode(ErrorCodeRegistry::SETUP_TOKEN_INVALID)]],
            );
        }
    }

    private function tryEnsureSetupToken(): bool
    {
        try {
            $this->ensureSetupToken();

            return $this->readTokenFile() !== null;
        } catch (\Throwable) {
            return false;
        }
    }

    private function readSetupToken(): ?string
    {
        try {
            $this->ensureSetupToken();
        } catch (\Throwable) {
            return null;
        }

        return $this->readTokenFile();
    }

    private function ensureSetupToken(): void
    {
        if ($this->readTokenFile() !== null) {
            return;
        }
        $runtime = $this->serverRoot . '/runtime';
        if (!is_dir($runtime) && !@mkdir($runtime, 0775, true) && !is_dir($runtime)) {
            throw new \RuntimeException(ErrorText::detail('setup_runtime_create_failed'));
        }
        $handle = @fopen($runtime . '/setup-token.lock', 'c');
        if ($handle === false) {
            throw new \RuntimeException(ErrorText::detail('setup_install_lock_failed'));
        }
        try {
            if (!flock($handle, LOCK_EX)) {
                throw new \RuntimeException(ErrorText::detail('setup_install_lock_failed'));
            }
            if ($this->readTokenFile() === null) {
                $this->writePrivateFile($this->setupTokenPath(), bin2hex(random_bytes(32)) . "\n");
            }
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    /** @phpstan-impure 读取的是可能被其他并发 worker 同时创建的运行时文件 */
    private function readTokenFile(): ?string
    {
        $path = $this->setupTokenPath();
        clearstatcache(true, $path);
        $contents = is_file($path) ? file_get_contents($path) : false;
        if (!is_string($contents)) {
            return null;
        }
        $token = trim($contents);

        return preg_match('/^[a-f0-9]{64}$/', $token) === 1 ? $token : null;
    }

    private function consumeSetupToken(): void
    {
        $path = $this->setupTokenPath();
        if (is_file($path)) {
            @unlink($path);
        }
    }

    private function setupTokenPath(): string
    {
        return $this->serverRoot . '/runtime/setup-token';
    }

    /** @return array<string, string> */
    private function existingEnv(): array
    {
        $envPath = $this->envPath();
        $contents = is_file($envPath) ? file_get_contents($envPath) : null;
        if (!is_string($contents)) {
            return [];
        }

        return SetupEnvironment::parseEnvFile($envPath);
    }

    /**
     * 连接探测必须与随后写入的部署环境一致，否则生产 TLS 策略会在安装时才暴露。
     *
     * @param array<string, string> $database
     * @param array<string, string> $existing
     * @return array<string, string>
     */
    private function databaseForCheck(array $database, array $existing): array
    {
        $appEnvironment = trim($existing['APP_ENV'] ?? '');
        if ($appEnvironment !== '') {
            $database['APP_ENV'] = $appEnvironment;
        }

        return $database;
    }

    private function adminExists(): ?bool
    {
        $envPath = $this->envPath();
        if (!is_file($envPath)) {
            return false;
        }
        try {
            $env = SetupEnvironment::parseEnvFile($envPath);
            $env['DB_CONNECT_TIMEOUT'] = '1';
            $pdo = ($this->connectDatabase)($env);
            try {
                $statement = $pdo->query('SELECT COUNT(*) FROM sand_system_user WHERE is_super AND status = 1 AND delete_time IS NULL');
                $count = $statement === false ? 0 : $statement->fetchColumn();

                return is_numeric($count) && (int) $count > 0;
            } finally {
                unset($pdo);
            }
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * @param array<string, string> $database
     */
    private function connectChecked(array $database): PDO
    {
        $database['DB_CONNECT_TIMEOUT'] = '3';
        try {
            $pdo = ($this->connectDatabase)($database);
            $pdo->query('SELECT 1');

            return $pdo;
        } catch (SetupException $error) {
            throw $error;
        } catch (\Throwable $error) {
            throw new SetupException(
                ErrorText::detail('setup_db_connection_failed', ['reason' => $this->safeErrorMessage($error, $database['DB_PASSWORD'])]),
                ErrorCodeRegistry::DB_CONNECTION_FAILED,
                422,
                ['db_host' => [ErrorText::detail('setup_db_host_error')]],
            );
        }
    }

    private function serverVersion(PDO $pdo): string
    {
        $driver = $this->pdoDriver($pdo);
        $statement = $driver === 'mysql'
            ? $pdo->query('SELECT VERSION()')
            : $pdo->query("SELECT current_setting('server_version')");
        $version = $statement === false ? '' : $statement->fetchColumn();
        if (!is_string($version) || trim($version) === '') {
            throw new SetupException(ErrorText::detail('setup_db_version_read_failed'), ErrorCodeRegistry::DB_CONNECTION_FAILED, 422);
        }

        return trim($version);
    }

    private function assertSupportedVersion(PDO $pdo, string $version): void
    {
        $driver = $this->pdoDriver($pdo);
        if (preg_match('/^(\d+)\.(\d+)/', $version, $match) !== 1) {
            throw new SetupException(ErrorText::detail('setup_db_version_invalid'), ErrorCodeRegistry::DB_CONNECTION_FAILED, 422);
        }
        if ($driver === 'mysql' && stripos($version, 'mariadb') !== false) {
            throw new SetupException(
                ErrorText::detail('setup_db_mariadb_unsupported'),
                ErrorCodeRegistry::DB_CONNECTION_FAILED,
                422,
                ['db_host' => [ErrorText::detail('setup_db_mariadb_unsupported')]],
            );
        }
        $major = (int) $match[1];
        $minor = (int) $match[2];
        $supported = $driver === 'mysql'
            ? ($major > 8 || ($major === 8 && $minor >= 4))
            : $major >= 15;
        if (!$supported) {
            $need = ErrorText::detail($driver === 'mysql' ? 'setup_mysql_requirement' : 'setup_pgsql_requirement');
            throw new SetupException(
                ErrorText::detail('setup_db_version_low', ['version' => $version, 'need' => $need]),
                ErrorCodeRegistry::DB_CONNECTION_FAILED,
                422,
                ['db_host' => [ErrorText::detail('setup_db_version_low_field', ['need' => $need])]],
            );
        }
    }

    private function pdoDriver(PDO $pdo): string
    {
        $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        if (!is_string($driver) || $driver === '') {
            throw new SetupException(ErrorText::detail('setup_db_version_read_failed'), ErrorCodeRegistry::DB_CONNECTION_FAILED, 422);
        }

        return $driver;
    }

    /**
     * @param array<string, mixed> $body
     * @return array<string, string>
     */
    private function databaseInput(array $body): array
    {
        /** @var array<string, list<string>> $fields */
        $fields = [];
        $type = strtolower(trim($this->stringValue($body, 'db_type', 'pgsql')));
        if (!in_array($type, ['pgsql', 'mysql'], true)) {
            $fields['db_type'][] = ErrorText::detail('setup_db_type_invalid');
            $type = 'pgsql';
        }
        $host = trim($this->stringValue($body, 'db_host'));
        if ($host === '' || preg_match('/[;\x00-\x1f\x7f]/', $host) === 1) {
            $fields['db_host'][] = ErrorText::detail('setup_db_host_invalid');
        }
        $portRaw = trim($this->stringValue($body, 'db_port', $type === 'mysql' ? '3306' : '5432'));
        if (preg_match('/^\d+$/', $portRaw) !== 1 || (int) $portRaw < 1 || (int) $portRaw > 65535) {
            $fields['db_port'][] = ErrorText::detail('setup_db_port_invalid');
        }
        $name = trim($this->stringValue($body, 'db_name'));
        if ($name === '' || preg_match('/[;\x00-\x1f\x7f]/', $name) === 1) {
            $fields['db_name'][] = ErrorText::detail('setup_db_name_invalid');
        }
        $user = trim($this->stringValue($body, 'db_user'));
        if ($user === '') {
            $fields['db_user'][] = ErrorText::detail('setup_db_user_required');
        }
        $password = $this->stringValue($body, 'db_password');
        $tlsMode = strtolower(trim($this->stringValue($body, 'db_tls_mode')));
        if (!in_array($tlsMode, ['', 'disable', 'verify-full'], true)) {
            $fields['db_tls_mode'][] = ErrorText::detail('setup_db_tls_mode_invalid');
        }
        foreach ([
            'db_tls_ca' => 'setup_tls_ca_label',
            'db_tls_cert' => 'setup_tls_cert_label',
            'db_tls_key' => 'setup_tls_key_label',
        ] as $key => $labelKey) {
            $value = trim($this->stringValue($body, $key));
            if ($value !== '' && (!str_starts_with($value, '/') || preg_match('/[;\x00-\x1f\x7f]/', $value) === 1)) {
                $fields[$key][] = ErrorText::detail('setup_tls_path_invalid', ['label' => ErrorText::detail($labelKey)]);
            }
        }
        if ($fields !== []) {
            throw SetupException::validation($fields);
        }

        return [
            'DB_TYPE' => $type,
            'DB_HOST' => $host,
            'DB_PORT' => $portRaw,
            'DB_NAME' => $name,
            'DB_USER' => $user,
            'DB_PASSWORD' => $password,
            'DB_TLS_MODE' => $tlsMode,
            'DB_TLS_CA' => trim($this->stringValue($body, 'db_tls_ca')),
            'DB_TLS_CERT' => trim($this->stringValue($body, 'db_tls_cert')),
            'DB_TLS_KEY' => trim($this->stringValue($body, 'db_tls_key')),
            'DB_CONNECT_TIMEOUT' => '3',
        ];
    }

    /**
     * @param array<string, mixed> $body
     * @return array{username: string, phone: string, nickname: string, password: string}
     */
    private function adminInput(array $body): array
    {
        /** @var array<string, list<string>> $fields */
        $fields = [];
        $username = trim($this->stringValue($body, 'admin_username'));
        if (preg_match('/^[A-Za-z0-9_]{4,20}$/', $username) !== 1) {
            $fields['admin_username'][] = ErrorText::detail('setup_admin_username_invalid');
        }
        $phone = trim($this->stringValue($body, 'admin_phone'));
        if (preg_match('/^1[0-9]{10}$/', $phone) !== 1) {
            $fields['admin_phone'][] = ErrorText::detail('setup_admin_phone_invalid');
        }
        $nickname = trim($this->stringValue($body, 'admin_nickname'));
        if (mb_strlen($nickname) < 1 || mb_strlen($nickname) > 20) {
            $fields['admin_nickname'][] = ErrorText::detail('setup_admin_nickname_invalid');
        }
        $password = $this->stringValue($body, 'admin_password');
        if (strlen($password) < 10 || preg_match('/[A-Za-z]/', $password) !== 1 || preg_match('/\d/', $password) !== 1) {
            $fields['admin_password'][] = ErrorText::detail('setup_admin_password_invalid');
        }
        if (strcasecmp($password, $username) === 0) {
            $fields['admin_password'][] = ErrorText::detail('setup_admin_password_same');
        }
        if ($fields !== []) {
            throw SetupException::validation($fields);
        }

        return ['username' => $username, 'phone' => $phone, 'nickname' => $nickname, 'password' => $password];
    }

    /** @param array<string, mixed> $body */
    private function stringValue(array $body, string $key, string $default = ''): string
    {
        $value = $body[$key] ?? $default;
        if (is_string($value)) {
            return $value;
        }
        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }

        return $default;
    }

    private function envPath(): string
    {
        return $this->serverRoot . '/.env';
    }

    private function installLockPath(): string
    {
        return $this->serverRoot . '/runtime/install.lock';
    }

    private function writeInstallLock(int $userId): void
    {
        $payload = json_encode([
            'installed_at' => gmdate('c'),
            'host_version' => '1.0.0',
            'admin_user_id' => $userId,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (!is_string($payload)) {
            throw new \RuntimeException(ErrorText::detail('setup_lock_encode_failed'));
        }
        $this->writePrivateFile($this->installLockPath(), $payload . "\n");
    }

    private function writePrivateFile(string $path, string $contents): void
    {
        $directory = dirname($path);
        if (!is_dir($directory) && !@mkdir($directory, 0775, true) && !is_dir($directory)) {
            throw new \RuntimeException(ErrorText::detail('setup_directory_create_failed', ['directory' => basename($directory)]));
        }
        $temporary = $path . '.tmp-' . bin2hex(random_bytes(8));
        try {
            $oldUmask = umask(0077);
            try {
                $written = file_put_contents($temporary, $contents, LOCK_EX);
            } finally {
                umask($oldUmask);
            }
            if ($written === false || !chmod($temporary, 0600)) {
                throw new \RuntimeException(ErrorText::detail('setup_temp_write_failed'));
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

    private function restoreEnv(string $envPath, ?string $previousEnv, string $renderedEnv): void
    {
        $current = is_file($envPath) ? file_get_contents($envPath) : false;
        if (!is_string($current) || !hash_equals($renderedEnv, $current)) {
            return;
        }
        if ($previousEnv === null) {
            @unlink($envPath);
            return;
        }
        $this->writePrivateFile($envPath, $previousEnv);
    }

    private function safeErrorMessage(\Throwable $error, string $password): string
    {
        $message = $error->getMessage();
        if ($message === 'setup_pdo_mysql_missing' || $message === 'setup_pdo_pgsql_missing') {
            return ErrorText::detail('setup_extension_missing', ['extension' => $message === 'setup_pdo_mysql_missing' ? 'pdo_mysql' : 'pdo_pgsql']);
        }
        if ($password !== '') {
            $message = str_replace($password, '***', $message);
            $message = str_replace(rawurlencode($password), '***', $message);
        }
        $trimmed = trim($message);

        return $trimmed !== '' ? $trimmed : ErrorText::detail('setup_db_fallback_error');
    }
}
