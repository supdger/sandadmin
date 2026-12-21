<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Db;

use PDO;
use Sandadmin\Infra\Db\Observation\SqlObserverInterface;

/**
 * @phpstan-import-type NormalizedDatabaseConfig from DatabaseConfig
 *
 * @phpstan-type TlsSettings array{mode:'verify-full'|'disable',ca:?string,cert:?string,key:?string}
 */
final class DatabaseTransport
{
    private const MODE_VERIFY_FULL = 'verify-full';
    private const MODE_DISABLE = 'disable';

    /** @var NormalizedDatabaseConfig */
    private array $config;

    /** @var TlsSettings */
    private array $tls;

    private string $appEnvironment;
    private bool $allowInsecureTransport;
    private string $insecureTransportRef;
    private int $connectTimeout;

    /**
     * @param array<array-key, mixed> $databaseConfig
     */
    private function __construct(
        array $databaseConfig,
        ?string $appEnvironment,
    ) {
        $this->config = DatabaseConfig::normalize($databaseConfig);
        $this->appEnvironment = self::normalizeEnvironment($appEnvironment ?? $databaseConfig['app_env'] ?? getenv('APP_ENV') ?: 'dev');
        $this->connectTimeout = self::readConnectTimeout($databaseConfig, $this->config);
        self::assertSafeDsnParts($this->config);
        self::assertConnectionMode($databaseConfig);

        $this->allowInsecureTransport = self::readBoolean($databaseConfig['allow_insecure_transport'] ?? false);
        $this->insecureTransportRef = trim(self::scalarString($databaseConfig['insecure_transport_ref'] ?? ''));
        $this->tls = self::resolveTls($databaseConfig, $this->config, $this->appEnvironment);
        self::assertTlsPolicy(
            $this->tls,
            $this->config['host'],
            $this->appEnvironment,
            $this->allowInsecureTransport,
            $this->insecureTransportRef,
        );
    }

    /**
     * @param array<array-key, mixed> $databaseConfig
     */
    public static function fromConfig(array $databaseConfig, ?string $appEnvironment = null): self
    {
        return new self($databaseConfig, $appEnvironment);
    }

    /** @return NormalizedDatabaseConfig */
    public function config(): array
    {
        return $this->config;
    }

    /** @return 'pdo_mysql'|'pdo_pgsql' */
    public function driver(): string
    {
        return $this->config['driver'];
    }

    public function usesTls(): bool
    {
        return $this->tls['mode'] === self::MODE_VERIFY_FULL;
    }

    /** @return TlsSettings */
    public function tls(): array
    {
        return $this->tls;
    }

    public function connectTimeout(): int
    {
        return $this->connectTimeout;
    }

    /**
     * @return array<int|string, mixed>
     */
    public function pdoOptions(): array
    {
        $options = [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ];
        if ($this->driver() === 'pdo_mysql') {
            if (!class_exists(\Pdo\Mysql::class)) {
                throw new \RuntimeException('当前 PHP 缺少 pdo_mysql TLS 能力');
            }
            $options[\Pdo\Mysql::ATTR_INIT_COMMAND] = 'SET NAMES ' . $this->config['charset'];
            $options[PDO::ATTR_TIMEOUT] = $this->connectTimeout;
            if ($this->usesTls()) {
                $options[\Pdo\Mysql::ATTR_SSL_CA] = $this->tls['ca'];
                $options[\Pdo\Mysql::ATTR_SSL_VERIFY_SERVER_CERT] = true;
                if ($this->tls['cert'] !== null && $this->tls['key'] !== null) {
                    $options[\Pdo\Mysql::ATTR_SSL_CERT] = $this->tls['cert'];
                    $options[\Pdo\Mysql::ATTR_SSL_KEY] = $this->tls['key'];
                }
            } else {
                $options[\Pdo\Mysql::ATTR_SSL_VERIFY_SERVER_CERT] = false;
            }
        }
        if ($this->driver() === 'pdo_pgsql') {
            if (class_exists(\Pdo\Pgsql::class)) {
                $options[\Pdo\Pgsql::ATTR_DISABLE_PREPARES] = true;
            }
        }

        return $options;
    }

    public function dsn(): string
    {
        $base = DatabaseConfig::buildPdoDsn($this->config);
        if ($this->driver() !== 'pdo_pgsql') {
            return $base;
        }

        $pairs = [
            'connect_timeout' => (string)$this->connectTimeout,
            'application_name' => 'sandadmin',
            'sslmode' => $this->usesTls() ? 'verify-full' : 'disable',
            'gssencmode' => 'disable',
        ];
        if ($this->usesTls()) {
            $pairs['sslrootcert'] = (string)$this->tls['ca'];
            if ($this->tls['cert'] !== null && $this->tls['key'] !== null) {
                $pairs['sslcert'] = $this->tls['cert'];
                $pairs['sslkey'] = $this->tls['key'];
            }
        }
        foreach ($pairs as $key => $value) {
            $base .= ';' . $key . '=' . self::libpqValue($value);
        }

        return $base;
    }

    public function connect(
        ?DatabaseSessionGeneration $generation = null,
        ?SqlObserverInterface $sqlObserver = null,
        string $connectionName = 'default',
    ): PDO {
        try {
            return new SlowQueryPdo(
                $this->dsn(),
                $this->config['user'],
                $this->config['password'],
                $this->pdoOptions(),
                $this->driver(),
                $generation,
                $sqlObserver,
                $connectionName,
            );
        } catch (\PDOException $error) {
            // verify-full 下部分驱动只暴露握手期 EOF/断连码，必须归类为安全传输
            // 握手拒绝并保留底层错误链，避免被误读成普通网络故障。
            if ($this->usesTls() && self::isHandshakeFailure($this->driver(), $error)) {
                $driverLabel = $this->driver() === 'pdo_mysql' ? 'MySQL' : 'PostgreSQL';
                throw new \RuntimeException($driverLabel . ' 安全传输握手失败：端点未完成 TLS 协商，连接未通过验证', 0, $error);
            }
            throw $error;
        }
    }

    private static function isHandshakeFailure(string $driver, \PDOException $error): bool
    {
        if ($driver === 'pdo_mysql') {
            return preg_match('/server has gone away|lost connection|\[2006\]|\[2013\]/i', $error->getMessage()) === 1;
        }

        return preg_match('/server closed the connection unexpectedly|ssl connection has been closed unexpectedly/i', $error->getMessage()) === 1;
    }

    public function assertSecureIdentity(PDO $pdo): void
    {
        if (!$this->usesTls()) {
            return;
        }
        if ($this->driver() === 'pdo_pgsql') {
            $statement = DatabaseControl::query($pdo, 'SELECT ssl FROM pg_stat_ssl WHERE pid = pg_backend_pid()');
            if ($statement === false) {
                throw new \RuntimeException('PostgreSQL TLS 会话状态查询失败');
            }
            $value = $statement->fetchColumn();
            if (!in_array($value, [true, 't', '1', 1], true)) {
                throw new \RuntimeException('PostgreSQL TLS 会话状态未通过验证');
            }

            return;
        }

        $cipherStatement = DatabaseControl::query($pdo, "SHOW STATUS LIKE 'Ssl_cipher'");
        if ($cipherStatement === false) {
            throw new \RuntimeException('MySQL TLS 会话状态查询失败');
        }
        $cipher = $cipherStatement->fetch(PDO::FETCH_ASSOC);
        $cipherValue = is_array($cipher) ? ($cipher['Value'] ?? null) : null;
        if (!is_string($cipherValue) || trim($cipherValue) === '') {
            throw new \RuntimeException('MySQL TLS 会话状态未通过验证');
        }
        $requiredStatement = DatabaseControl::query($pdo, "SHOW VARIABLES LIKE 'require_secure_transport'");
        if ($requiredStatement === false) {
            throw new \RuntimeException('MySQL 安全传输要求查询失败');
        }
        $required = $requiredStatement->fetch(PDO::FETCH_ASSOC);
        $requiredValue = is_array($required) ? strtoupper(self::scalarString($required['Value'] ?? '')) : '';
        if ($requiredValue !== 'ON' && $requiredValue !== '1') {
            throw new \RuntimeException('MySQL 服务端未强制要求安全传输');
        }
    }

    public function assertPrimaryRole(PDO $pdo): void
    {
        if ($this->driver() === 'pdo_pgsql') {
            $statement = DatabaseControl::query($pdo, 'SELECT pg_is_in_recovery()');
            if ($statement === false) {
                throw new \RuntimeException('PostgreSQL 主库角色查询失败');
            }
            $value = $statement->fetchColumn();
            if (!in_array($value, [false, 'f', '0', 0], true)) {
                throw new \RuntimeException('数据库连接未落在可写主库');
            }

            return;
        }

        $statement = DatabaseControl::query($pdo, 'SELECT @@global.read_only AS read_only, @@global.super_read_only AS super_read_only');
        if ($statement === false) {
            throw new \RuntimeException('MySQL 主库角色查询失败');
        }
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        $readOnly = is_array($row) ? self::scalarString($row['read_only'] ?? '1') : '1';
        $superReadOnly = is_array($row) ? self::scalarString($row['super_read_only'] ?? '1') : '1';
        if ($readOnly !== '0' || $superReadOnly !== '0') {
            throw new \RuntimeException('数据库连接未落在可写主库');
        }
    }

    /**
     * @param array<array-key, mixed> $databaseConfig
     * @param NormalizedDatabaseConfig $config
     * @return TlsSettings
     */
    private static function resolveTls(array $databaseConfig, array $config, string $appEnvironment): array
    {
        $rawTls = $databaseConfig['tls'] ?? [];
        if (!is_array($rawTls)) {
            throw new \InvalidArgumentException('数据库 TLS 配置必须是数组');
        }
        $options = $config['options'];
        $driver = $config['driver'];

        $modeSource = strtolower(trim(self::scalarString($rawTls['mode'] ?? '')));
        if ($driver === 'pdo_pgsql') {
            $urlMode = strtolower(trim(self::scalarString($options['sslmode'] ?? '')));
            if ($urlMode !== '' && !in_array($urlMode, [self::MODE_VERIFY_FULL, self::MODE_DISABLE], true)) {
                throw new \InvalidArgumentException('数据库 TLS 只允许 verify-full 或显式受限 disable');
            }
            self::assertNoConflict($modeSource, $urlMode, '数据库 TLS 模式');
            $modeSource = $modeSource !== '' ? $modeSource : $urlMode;
            $ca = self::resolveTlsPath($rawTls['ca'] ?? null, $options['sslrootcert'] ?? null, '数据库 TLS CA');
            $cert = self::resolveTlsPath($rawTls['cert'] ?? null, $options['sslcert'] ?? null, '数据库 TLS 客户端证书');
            $key = self::resolveTlsPath($rawTls['key'] ?? null, $options['sslkey'] ?? null, '数据库 TLS 客户端私钥');
        } else {
            $verify = self::readNullableBoolean($options['ssl_verify_server_cert'] ?? null);
            $urlMode = $verify === null ? '' : ($verify ? self::MODE_VERIFY_FULL : self::MODE_DISABLE);
            self::assertNoConflict($modeSource, $urlMode, '数据库 TLS 模式');
            $modeSource = $modeSource !== '' ? $modeSource : $urlMode;
            $ca = self::resolveTlsPath($rawTls['ca'] ?? null, $options['ssl_ca'] ?? null, '数据库 TLS CA');
            $cert = self::resolveTlsPath($rawTls['cert'] ?? null, $options['ssl_cert'] ?? null, '数据库 TLS 客户端证书');
            $key = self::resolveTlsPath($rawTls['key'] ?? null, $options['ssl_key'] ?? null, '数据库 TLS 客户端私钥');
        }

        if ($modeSource !== '' && !in_array($modeSource, [self::MODE_VERIFY_FULL, self::MODE_DISABLE], true)) {
            throw new \InvalidArgumentException('数据库 TLS 只允许 verify-full 或显式受限 disable');
        }
        $isLoopback = self::isLoopbackHost($config['host']);
        $loopbackDefaultAllowed = in_array($appEnvironment, ['dev', 'development', 'local', 'test'], true);
        $hasCertificateConfig = $ca !== null || $cert !== null || $key !== null;
        $mode = $modeSource !== '' ? $modeSource : (($isLoopback && $loopbackDefaultAllowed && !$hasCertificateConfig) ? self::MODE_DISABLE : self::MODE_VERIFY_FULL);

        return [
            'mode' => $mode,
            'ca' => $ca,
            'cert' => $cert,
            'key' => $key,
        ];
    }

    /** @param TlsSettings $tls */
    private static function assertTlsPolicy(array $tls, string $host, string $appEnvironment, bool $allowInsecureTransport, string $insecureTransportRef): void
    {
        $isProduction = self::isProduction($appEnvironment);
        $isLoopback = self::isLoopbackHost($host);
        if ($isProduction && ($allowInsecureTransport || $insecureTransportRef !== '')) {
            throw new \InvalidArgumentException('生产环境禁止任何数据库明文传输例外声明');
        }
        if ($tls['mode'] === self::MODE_DISABLE) {
            if ($isProduction) {
                throw new \InvalidArgumentException('生产环境禁止关闭数据库传输加密');
            }
            if (!$isLoopback && (!$allowInsecureTransport || $insecureTransportRef === '')) {
                throw new \InvalidArgumentException('跨主机关闭数据库传输加密缺少受控例外审批引用');
            }
            if ($tls['ca'] !== null || $tls['cert'] !== null || $tls['key'] !== null) {
                throw new \InvalidArgumentException('数据库 TLS disable 与证书配置冲突');
            }

            return;
        }

        if ($tls['ca'] === null) {
            throw new \InvalidArgumentException('数据库 TLS verify-full 缺少 CA 证书');
        }
        self::assertReadableFile($tls['ca'], '数据库 TLS CA');
        if (($tls['cert'] === null) !== ($tls['key'] === null)) {
            throw new \InvalidArgumentException('数据库 TLS 客户端证书与私钥必须同时配置');
        }
        if ($tls['cert'] !== null && $tls['key'] !== null) {
            self::assertReadableFile($tls['cert'], '数据库 TLS 客户端证书');
            self::assertReadableFile($tls['key'], '数据库 TLS 客户端私钥');
            if ($isProduction) {
                $permissions = fileperms($tls['key']);
                if (is_int($permissions) && ($permissions & 077) !== 0) {
                    throw new \InvalidArgumentException('生产数据库 TLS 私钥权限过宽');
                }
            }
        }
    }

    /** @param NormalizedDatabaseConfig $config */
    private static function assertSafeDsnParts(array $config): void
    {
        foreach (['host' => $config['host'], 'dbname' => $config['dbname'], 'charset' => $config['charset']] as $label => $value) {
            if (preg_match('/[;\x00-\x1f\x7f]/', $value) === 1) {
                throw new \InvalidArgumentException('数据库连接配置含不安全 DSN 字符');
            }
        }
        if ($config['port'] < 1 || $config['port'] > 65535) {
            throw new \InvalidArgumentException('数据库端口超出合法范围');
        }
        if ($config['charset'] !== '' && preg_match('/^[A-Za-z0-9_]+$/', $config['charset']) !== 1) {
            throw new \InvalidArgumentException('数据库字符集配置非法');
        }
    }

    private static function scalarString(mixed $value): string
    {
        if (is_string($value)) {
            return $value;
        }
        if (is_scalar($value)) {
            return (string)$value;
        }

        return '';
    }

    /** @param array<array-key, mixed> $databaseConfig */
    private static function assertConnectionMode(array $databaseConfig): void
    {
        $mode = strtolower(trim(self::scalarString($databaseConfig['connection_mode'] ?? 'direct')));
        if ($mode !== 'direct') {
            throw new \InvalidArgumentException('数据库只接受 direct 主库连接，拒绝代理或事务池模式');
        }
    }

    /**
     * @param array<array-key, mixed> $databaseConfig
     * @param NormalizedDatabaseConfig $config
     */
    private static function readConnectTimeout(array $databaseConfig, array $config): int
    {
        $raw = $databaseConfig['connect_timeout'] ?? $config['options']['connect_timeout'] ?? 2;
        if (is_string($raw) && preg_match('/^-?\d+$/', trim($raw)) === 1) {
            $raw = (int)trim($raw);
        }
        if (!is_int($raw) || $raw < 1 || $raw > 5) {
            throw new \InvalidArgumentException('数据库连接超时必须是 1 到 5 秒整数');
        }

        return $raw;
    }

    private static function resolveTlsPath(mixed $configured, mixed $urlValue, string $label): ?string
    {
        $first = trim(self::scalarString($configured));
        $second = trim(self::scalarString($urlValue));
        self::assertNoConflict($first, $second, $label);
        $path = $first !== '' ? $first : $second;
        if ($path === '') {
            return null;
        }
        if (preg_match('/[;\x00-\x1f\x7f]/', $path) === 1 || str_contains($path, '://')) {
            throw new \InvalidArgumentException($label . '路径非法');
        }
        if (!str_starts_with($path, '/')) {
            throw new \InvalidArgumentException($label . '必须使用绝对路径');
        }

        return $path;
    }

    private static function assertReadableFile(string $path, string $label): void
    {
        if (!is_file($path) || !is_readable($path)) {
            throw new \InvalidArgumentException($label . '文件不可读');
        }
    }

    private static function assertNoConflict(string $first, string $second, string $label): void
    {
        if ($first !== '' && $second !== '' && $first !== $second) {
            throw new \InvalidArgumentException($label . '在 URL 与离散配置中冲突');
        }
    }

    private static function isLoopbackHost(string $host): bool
    {
        return in_array(strtolower(trim($host, '[]')), ['127.0.0.1', '::1'], true);
    }

    private static function isProduction(string $appEnvironment): bool
    {
        return in_array($appEnvironment, ['production', 'prod'], true);
    }

    private static function normalizeEnvironment(mixed $environment): string
    {
        return strtolower(trim(self::scalarString($environment)));
    }

    private static function readBoolean(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        return in_array(strtolower(trim(self::scalarString($value))), ['1', 'true', 'yes', 'on'], true);
    }

    private static function readNullableBoolean(mixed $value): ?bool
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (is_bool($value)) {
            return $value;
        }
        $normalized = strtolower(trim(self::scalarString($value)));
        if (in_array($normalized, ['1', 'true', 'yes', 'on'], true)) {
            return true;
        }
        if (in_array($normalized, ['0', 'false', 'no', 'off'], true)) {
            return false;
        }
        throw new \InvalidArgumentException('数据库 TLS 验证开关非法');
    }

    private static function libpqValue(string $value): string
    {
        if (preg_match('/^[A-Za-z0-9_\.\/-]+$/', $value) === 1) {
            return $value;
        }

        return "'" . str_replace(['\\', "'"], ['\\\\', "\\'"], $value) . "'";
    }
}
