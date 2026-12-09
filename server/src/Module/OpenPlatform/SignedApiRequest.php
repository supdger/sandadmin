<?php

declare(strict_types=1);

namespace Sandadmin\Module\OpenPlatform;

/** 已提取的开放平台签名请求。path 是含原始 query 的请求目标；body 必须是原始字节串。 */
final readonly class SignedApiRequest
{
    public function __construct(
        public string $keyId,
        public string $method,
        public string $path,
        public string $body,
        public string $timestamp,
        public string $nonce,
        public string $signature,
    ) {
    }
}
