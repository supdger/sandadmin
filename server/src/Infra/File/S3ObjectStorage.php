<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\File;

use Sandadmin\Domain\File\FileException;
use Sandadmin\Domain\File\ObjectKey;
use Sandadmin\Domain\File\S3ObjectTransport;
use Sandadmin\Domain\File\SecureObjectStorage;

/**
 * S3 兼容对象存储适配器。传输由 S3ObjectTransport 契约承接，
 * 适配器内收口对象键组织隔离、流式哈希、SigV4 签名与状态码语义。
 * 采用 path-style 端点（/<bucket>/<key>），兼容常见私有化 S3 网关。
 */
final class S3ObjectStorage implements SecureObjectStorage
{
    private const COPY_BYTES = 8192;

    private readonly S3RequestSigner $signer;

    public function __construct(
        private readonly S3StorageConfig $config,
        private readonly S3ObjectTransport $transport,
    ) {
        $this->signer = new S3RequestSigner(
            $this->config->accessKey,
            $this->config->secretKey,
            $this->config->region,
            $this->config->sessionToken,
        );
    }

    /** @param resource $stream */
    public function write(mixed $stream, ?int $maxBytes = null, ?int $orgId = null): string
    {
        if ($orgId !== null && $orgId !== $this->config->orgId) {
            throw FileException::denied();
        }
        $key = null;
        for ($attempt = 0; $attempt < 3; $attempt++) {
            $candidate = ObjectKey::mint($this->config->orgId);
            if (!$this->exists($candidate->value)) {
                $key = $candidate;
                break;
            }
        }
        if (!$key instanceof ObjectKey) {
            throw FileException::internal('无法分配文件存储键');
        }
        $this->put($key->value, $stream, $maxBytes);

        return $key->value;
    }

    /** @param resource $stream */
    public function put(string $key, mixed $stream, ?int $maxBytes = null): int
    {
        $objectKey = $this->key($key);
        [$body, $payloadHash, $size] = $this->spool($stream, $maxBytes);
        try {
            $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
            $headers = $this->signer->signedHeaders(
                'PUT',
                $this->canonicalPath($objectKey),
                [],
                [
                    'host' => $this->config->hostHeader(),
                    'content-length' => (string) $size,
                ],
                $payloadHash,
                $now,
            );
            $response = $this->transport->send('PUT', $this->objectUrl($objectKey), $headers, $body);
            try {
                if (!in_array($response->status, [200, 201], true)) {
                    throw FileException::internal('S3 文件写入失败');
                }
            } finally {
                $response->close();
            }

            return $size;
        } finally {
            fclose($body);
        }
    }

    /** @return resource */
    public function read(string $key): mixed
    {
        $objectKey = $this->key($key);
        $response = $this->requestWithoutBody('GET', $objectKey);
        if ($response->status === 404) {
            $response->close();
            throw FileException::notFound();
        }
        if ($response->status !== 200 || !is_resource($response->body)) {
            $response->close();
            throw FileException::internal('S3 文件读取失败');
        }

        return $response->body;
    }

    public function exists(string $key): bool
    {
        $objectKey = $this->key($key);
        $response = $this->requestWithoutBody('HEAD', $objectKey);
        try {
            if ($response->status === 404) {
                return false;
            }
            if ($response->status !== 200) {
                throw FileException::internal('S3 文件状态读取失败');
            }

            return true;
        } finally {
            $response->close();
        }
    }

    public function delete(string $key): void
    {
        $objectKey = $this->key($key);
        $response = $this->requestWithoutBody('DELETE', $objectKey);
        try {
            if (!in_array($response->status, [200, 202, 204, 404], true)) {
                throw FileException::internal('S3 文件删除失败');
            }
        } finally {
            $response->close();
        }
    }

    public function temporaryUrl(string $key, \DateTimeImmutable $expiresAt): string
    {
        $objectKey = $this->key($key);
        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $seconds = $expiresAt->getTimestamp() - $now->getTimestamp();

        return $this->signer->presignedGetUrl(
            $this->objectUrl($objectKey),
            $this->canonicalPath($objectKey),
            $this->config->hostHeader(),
            $seconds,
            $now,
        );
    }

    private function requestWithoutBody(string $method, ObjectKey $key): \Sandadmin\Domain\File\S3TransportResponse
    {
        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $headers = $this->signer->signedHeaders(
            $method,
            $this->canonicalPath($key),
            [],
            ['host' => $this->config->hostHeader()],
            hash('sha256', ''),
            $now,
        );

        return $this->transport->send($method, $this->objectUrl($key), $headers);
    }

    /**
     * @param resource $stream
     * @return array{0: resource, 1: string, 2: int}
     */
    private function spool(mixed $stream, ?int $maxBytes): array
    {
        if (!is_resource($stream)) {
            throw FileException::invalid(['file' => ['上传内容不是可读流']]);
        }
        if (!rewind($stream)) {
            throw FileException::internal('无法读取上传内容');
        }
        $body = fopen('php://temp/maxmemory:1048576', 'wb+');
        if ($body === false) {
            throw FileException::internal('无法创建临时文件');
        }
        $hash = hash_init('sha256');
        $size = 0;
        try {
            while (!feof($stream)) {
                $chunk = fread($stream, self::COPY_BYTES);
                if ($chunk === false) {
                    throw FileException::internal('读取上传内容失败');
                }
                if ($chunk === '') {
                    break;
                }
                $size += strlen($chunk);
                if ($maxBytes !== null && $size > $maxBytes) {
                    throw FileException::tooLarge();
                }
                hash_update($hash, $chunk);
                $this->writeAll($body, $chunk);
            }
            if (!rewind($body)) {
                throw FileException::internal('无法读取临时文件');
            }
        } catch (\Throwable $error) {
            fclose($body);
            throw $error;
        }

        return [$body, hash_final($hash), $size];
    }

    /**
     * fwrite 允许短写；循环到整段写完，保证 Content-Length 与签名哈希一致。
     *
     * @param resource $target
     */
    private function writeAll(mixed $target, string $bytes): void
    {
        $offset = 0;
        $length = strlen($bytes);
        while ($offset < $length) {
            $written = fwrite($target, substr($bytes, $offset));
            if ($written === false || $written === 0) {
                throw FileException::internal('写入临时文件失败');
            }
            $offset += $written;
        }
    }

    private function key(string $key): ObjectKey
    {
        try {
            $objectKey = ObjectKey::parse($key);
        } catch (\InvalidArgumentException $error) {
            throw FileException::internal('存储键无效', $error);
        }
        if (!$objectKey->belongsTo($this->config->orgId)) {
            throw FileException::denied();
        }

        return $objectKey;
    }

    private function objectUrl(ObjectKey $key): string
    {
        return $this->config->normalizedEndpoint() . $this->canonicalPath($key);
    }

    private function canonicalPath(ObjectKey $key): string
    {
        $segments = [$this->config->bucket];
        $prefix = $this->config->normalizedPrefix();
        if ($prefix !== '') {
            foreach (explode('/', $prefix) as $segment) {
                $segments[] = $segment;
            }
        }
        foreach (explode('/', $key->value) as $segment) {
            $segments[] = $segment;
        }
        $encoded = [];
        foreach ($segments as $segment) {
            $encoded[] = str_replace('%7E', '~', rawurlencode($segment));
        }

        return '/' . implode('/', $encoded);
    }
}
