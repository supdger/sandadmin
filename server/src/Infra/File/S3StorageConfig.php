<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\File;

use Sandadmin\Domain\File\FileException;
use Sandadmin\Domain\File\ObjectKey;

/** S3 兼容存储连接配置。secretKey 只留在进程配置对象内，不进日志与异常。 */
final readonly class S3StorageConfig
{
    private const BUCKET_PATTERN = '/\A[a-z0-9][a-z0-9.-]{1,61}[a-z0-9]\z/';

    private const REGION_PATTERN = '/\A[a-z0-9][a-z0-9-]{0,31}\z/';

    public function __construct(
        public string $endpoint,
        public string $bucket,
        public string $region,
        public string $accessKey,
        public string $secretKey,
        public int $orgId,
        public string $pathPrefix = '',
        public ?string $sessionToken = null,
    ) {
        $parts = parse_url($this->endpoint);
        $scheme = is_array($parts) ? strtolower((string) ($parts['scheme'] ?? '')) : '';
        $path = is_array($parts) ? (string) ($parts['path'] ?? '') : '';
        if ($parts === false || !in_array($scheme, ['http', 'https'], true) || !isset($parts['host'])
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])
        ) {
            throw FileException::internal('S3 端点配置无效');
        }
        if ($path !== '' && $path !== '/') {
            throw FileException::internal('S3 端点只允许主机根路径');
        }
        if (preg_match(self::BUCKET_PATTERN, $this->bucket) !== 1
            || preg_match(self::REGION_PATTERN, $this->region) !== 1
            || $this->accessKey === ''
            || strlen($this->secretKey) < 8
            || $this->orgId < 1
        ) {
            throw FileException::internal('S3 存储配置无效');
        }
        if ($this->pathPrefix !== '') {
            try {
                foreach (explode('/', trim($this->pathPrefix, '/')) as $segment) {
                    ObjectKey::forPath($this->orgId, [$segment]);
                }
            } catch (\InvalidArgumentException $error) {
                throw FileException::internal('S3 前缀配置无效', $error);
            }
        }
    }

    public function hostHeader(): string
    {
        $parts = parse_url($this->endpoint);
        if (!is_array($parts) || !is_string($parts['host'] ?? null)) {
            throw FileException::internal('S3 端点配置无效');
        }
        $host = strtolower($parts['host']);
        $port = $parts['port'] ?? null;
        if (!is_int($port)) {
            return $host;
        }
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        if (($scheme === 'https' && $port === 443) || ($scheme === 'http' && $port === 80)) {
            return $host;
        }

        return $host . ':' . $port;
    }

    public function normalizedEndpoint(): string
    {
        return rtrim($this->endpoint, '/');
    }

    public function normalizedPrefix(): string
    {
        return trim($this->pathPrefix, '/');
    }
}
