<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Support;

use Sandadmin\Domain\File\S3ObjectTransport;
use Sandadmin\Domain\File\S3TransportResponse;

/** 内存 S3 传输：记录签名后的请求并按方法返回成功响应。 */
final class FakeS3Transport implements S3ObjectTransport
{
    /** @var list<array{method: string, url: string, headers: array<string, string>, size: int}> */
    public array $requests = [];

    public function send(string $method, string $url, array $headers, mixed $body = null): S3TransportResponse
    {
        $size = 0;
        if (is_resource($body)) {
            while (!feof($body)) {
                $part = fread($body, 8192);
                if (!is_string($part) || $part === '') {
                    break;
                }
                $size += strlen($part);
            }
        }
        $this->requests[] = ['method' => $method, 'url' => $url, 'headers' => $headers, 'size' => $size];

        if ($method === 'GET') {
            $stream = fopen('php://temp', 'wb+');
            if (!is_resource($stream)) {
                throw new \RuntimeException('无法创建测试流');
            }
            fwrite($stream, 's3-body');
            rewind($stream);

            return new S3TransportResponse(200, $stream);
        }
        if ($method === 'HEAD') {
            return new S3TransportResponse(404);
        }

        return new S3TransportResponse($method === 'PUT' ? 200 : 204);
    }
}
