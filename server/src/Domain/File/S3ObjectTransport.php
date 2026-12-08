<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\File;

/**
 * S3 兼容对象存储的流式传输契约。实现方落在 Infra/Http 出站层，
 * 负责 TLS、超时、SSRF 与重试；本契约不暴露 curl/Guzzle 等传输原语。
 */
interface S3ObjectTransport
{
    /**
     * @param array<string, string> $headers 已签名的请求头
     * @param resource|null $body
     */
    public function send(string $method, string $url, array $headers, mixed $body = null): S3TransportResponse;
}
