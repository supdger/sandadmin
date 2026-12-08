<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\File;

/** S3 传输层响应。body 只能是空或只读流，避免大文件进入内存。 */
final readonly class S3TransportResponse
{
    /**
     * @param resource|null $body
     * @param array<string, string> $headers
     */
    public function __construct(
        public int $status,
        public mixed $body = null,
        public array $headers = [],
    ) {
        if ($body !== null && !is_resource($body)) {
            throw new \InvalidArgumentException('S3 响应体必须是流');
        }
    }

    public function close(): void
    {
        if (is_resource($this->body)) {
            fclose($this->body);
        }
    }
}
