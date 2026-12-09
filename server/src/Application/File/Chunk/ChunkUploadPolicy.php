<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Application\File\Chunk;

use Sandadmin\Application\Error\ErrorText;
use Sandadmin\Application\File\StorageConfig;
use Sandadmin\Domain\File\FileException;

/** 分片上传限制；默认单片 1–8MiB、总会话 100MiB、一天过期。 */
final readonly class ChunkUploadPolicy
{
    /** @var list<string> */
    public array $allowedMimeTypes;

    /** @var list<string> */
    public array $allowedExtensions;

    /**
     * @param list<string> $allowedMimeTypes 空数组表示使用平台默认白名单
     * @param list<string> $allowedExtensions 空数组表示使用平台默认白名单
     */
    public function __construct(
        public int $maxBytes = 104857600,
        public int $minChunkBytes = 1048576,
        public int $maxChunkBytes = 8388608,
        public int $maxChunks = 1024,
        public int $sessionTtlSeconds = 86400,
        array $allowedMimeTypes = [],
        array $allowedExtensions = [],
        public int $userInflightBytes = 314572800,
        public int $orgInflightBytes = 1073741824,
    ) {
        if ($this->maxBytes < 1
            || $this->minChunkBytes < 1
            || $this->maxChunkBytes < $this->minChunkBytes
            || $this->maxChunks < 1
            || $this->sessionTtlSeconds < 60
            || $this->userInflightBytes < 1
            || $this->orgInflightBytes < 1
        ) {
            throw FileException::internal(ErrorText::detail('chunk_upload_config_invalid'));
        }
        $mimes = $allowedMimeTypes === [] ? StorageConfig::defaultAllowedMimeTypes() : $allowedMimeTypes;
        $extensions = $allowedExtensions === [] ? StorageConfig::defaultAllowedExtensions() : $allowedExtensions;
        foreach ($mimes as $mime) {
            if (preg_match(StorageConfig::MIME_PATTERN, $mime) !== 1) {
                throw FileException::internal(ErrorText::detail('chunk_upload_types_config_invalid'));
            }
        }
        foreach ($extensions as $extension) {
            if (preg_match('/\A[a-z0-9]{1,16}\z/', $extension) !== 1) {
                throw FileException::internal(ErrorText::detail('chunk_upload_extensions_config_invalid'));
            }
        }
        $this->allowedMimeTypes = $mimes;
        $this->allowedExtensions = $extensions;
    }
}
