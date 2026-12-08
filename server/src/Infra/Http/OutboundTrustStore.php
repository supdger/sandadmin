<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Http;

use InvalidArgumentException;
use RuntimeException;

/**
 * 出站 TLS 信任库：内部 CA 只允许追加到系统 CA 后使用，绝不替换公共信任根。
 * 配置内部 CA 时把系统 bundle 与内部 CA 合成进程私有的 0600 临时 bundle。
 */
final class OutboundTrustStore
{
    private ?string $bundlePath = null;

    private bool $temporary = false;

    /** @param array<string, mixed> $config outbound.php 配置 */
    public function __construct(array $config)
    {
        $internalPaths = array_map(
            static fn (string $path): string => self::normalizeFileUrl($path, '内部 CA'),
            self::pathList($config, 'internal_ca_paths'),
        );
        $explicitSystemPath = self::stringOption($config, 'system_ca_bundle_path');
        if ($explicitSystemPath !== null) {
            $explicitSystemPath = self::normalizeFileUrl($explicitSystemPath, '系统 CA bundle');
        }
        if ($internalPaths === []) {
            if ($explicitSystemPath === null) {
                return;
            }
            self::readCertificates($explicitSystemPath, '系统 CA bundle');
            $this->bundlePath = $explicitSystemPath;
            return;
        }
        $systemPath = $explicitSystemPath ?? self::defaultSystemBundle();
        if ($systemPath === null) {
            throw new InvalidArgumentException('配置内部 CA 时必须能通过 system_ca_bundle_path 定位系统 CA bundle');
        }
        $certificates = self::readCertificates($systemPath, '系统 CA bundle');
        foreach ($internalPaths as $path) {
            $certificates = array_merge($certificates, self::readCertificates($path, '内部 CA'));
        }
        $bundle = tempnam(sys_get_temp_dir(), 'sand-outbound-ca-');
        if ($bundle === false) {
            throw new RuntimeException('无法创建出站 CA 临时 bundle');
        }
        chmod($bundle, 0600);
        if (file_put_contents($bundle, implode("\n", $certificates) . "\n", LOCK_EX) === false) {
            @unlink($bundle);
            throw new RuntimeException('无法写入出站 CA 临时 bundle');
        }
        $this->bundlePath = $bundle;
        $this->temporary = true;
    }

    public function __destruct()
    {
        $this->close();
    }

    /** 无显式 bundle 时返回 null，curl 继续使用系统默认信任库。 */
    public function path(): ?string
    {
        return $this->bundlePath;
    }

    public function close(): void
    {
        if ($this->temporary && $this->bundlePath !== null && is_file($this->bundlePath)) {
            @unlink($this->bundlePath);
        }
        $this->bundlePath = null;
        $this->temporary = false;
    }

    /** @param array<string, mixed> $config */
    public static function assertConfigValid(array $config): void
    {
        $store = new self($config);
        $store->close();
    }

    private static function normalizeFileUrl(string $path, string $label): string
    {
        if (preg_match('/^file:\/\//i', $path) !== 1) {
            return $path;
        }
        if (preg_match('/^file:\/\/(?:localhost)?(\/.+)$/i', $path, $matches) !== 1) {
            throw new InvalidArgumentException($label . ' file URL 只支持本机绝对路径：' . $path);
        }
        $native = $matches[1];
        if (DIRECTORY_SEPARATOR === '\\' && preg_match('#^/[A-Za-z]:[/\\\\]#', $native) === 1) {
            $native = substr($native, 1);
        }

        return $native;
    }

    /** @return list<string> */
    private static function readCertificates(string $path, string $label): array
    {
        if (!is_file($path) || !is_readable($path)) {
            throw new InvalidArgumentException($label . '不可读：' . $path);
        }
        $content = file_get_contents($path);
        if ($content === false) {
            throw new InvalidArgumentException($label . '读取失败：' . $path);
        }
        preg_match_all('/-----BEGIN CERTIFICATE-----.*?-----END CERTIFICATE-----/s', $content, $matches);
        if ($matches[0] === []) {
            throw new InvalidArgumentException($label . '不含 PEM 证书：' . $path);
        }
        foreach ($matches[0] as $certificate) {
            if (openssl_x509_parse($certificate) === false) {
                throw new InvalidArgumentException($label . '含无法解析的 PEM 证书：' . $path);
            }
        }

        return $matches[0];
    }

    private static function defaultSystemBundle(): ?string
    {
        $locations = function_exists('openssl_get_cert_locations') ? openssl_get_cert_locations() : [];
        $file = $locations['default_cert_file'] ?? null;
        if (is_string($file) && is_file($file) && is_readable($file)) {
            return $file;
        }
        foreach (['/etc/ssl/certs/ca-certificates.crt', '/etc/pki/tls/certs/ca-bundle.crt', '/etc/ssl/cert.pem'] as $candidate) {
            if (is_file($candidate) && is_readable($candidate)) {
                return $candidate;
            }
        }

        return null;
    }

    /** @param array<string, mixed> $config */
    private static function stringOption(array $config, string $key): ?string
    {
        $value = $config[$key] ?? null;

        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    /**
     * @param array<string, mixed> $config
     *
     * @return list<string>
     */
    private static function pathList(array $config, string $key): array
    {
        $value = $config[$key] ?? null;
        if (is_string($value)) {
            $value = explode(',', $value);
        }
        if (!is_array($value)) {
            return [];
        }
        $paths = [];
        foreach ($value as $item) {
            if (is_string($item) && trim($item) !== '') {
                $paths[] = trim($item);
            }
        }

        return $paths;
    }
}
