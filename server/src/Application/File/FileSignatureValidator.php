<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Application\File;

use Sandadmin\Application\Error\ErrorText;
use Sandadmin\Domain\File\FileException;

/**
 * 扩展名、MIME 与文件头魔数三方一致性校验。
 * 文本类格式没有魔数，按「有效 UTF-8 + 无危险控制字节」做全文件流式识别；
 * 二进制格式必须命中登记魔数，伪造后缀或伪造 MIME 不能绕过去。
 */
final class FileSignatureValidator
{
    private const HEADER_BYTES = 4096;

    /** @var array<string, list<string>> */
    private const MIME_BY_EXTENSION = [
        'jpg' => ['image/jpeg'],
        'jpeg' => ['image/jpeg'],
        'png' => ['image/png'],
        'gif' => ['image/gif'],
        'webp' => ['image/webp'],
        'pdf' => ['application/pdf'],
        'txt' => ['text/plain'],
        'csv' => ['text/plain', 'text/csv'],
        'md' => ['text/plain', 'text/markdown'],
        'zip' => ['application/zip', 'application/x-zip-compressed'],
        'xlsx' => ['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'application/zip'],
        'docx' => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'application/zip'],
    ];

    /**
     * @param resource $stream 已落临时区的完整候选文件；方法结束后恢复开头
     * @param list<string> $allowedMimeTypes
     * @param list<string> $allowedExtensions
     */
    public function validate(
        mixed $stream,
        string $extension,
        string $sniffedMime,
        array $allowedMimeTypes,
        array $allowedExtensions,
    ): void {
        if (!is_resource($stream)) {
            throw FileException::invalid(['file' => [ErrorText::detail('upload_content_not_readable_stream')]]);
        }
        $extension = strtolower($extension);
        if ($extension === '' || !in_array($extension, $allowedExtensions, true)) {
            throw FileException::typeNotAllowed();
        }
        $mimes = self::MIME_BY_EXTENSION[$extension] ?? null;
        if ($mimes === null || !in_array($sniffedMime, $mimes, true) || !in_array($sniffedMime, $allowedMimeTypes, true)) {
            throw FileException::typeNotAllowed();
        }
        if (!rewind($stream)) {
            throw FileException::internal(ErrorText::detail('upload_content_read_failed'));
        }
        $header = fread($stream, self::HEADER_BYTES);
        if (!is_string($header) || $header === '') {
            throw FileException::invalid(['file' => [ErrorText::detail('empty_file_upload_forbidden')]]);
        }
        if (!rewind($stream)) {
            throw FileException::internal(ErrorText::detail('upload_content_read_failed'));
        }
        if (in_array($extension, ['txt', 'csv', 'md'], true)) {
            if (!$this->textStreamIsClean($stream) || !rewind($stream)) {
                throw FileException::typeNotAllowed();
            }

            return;
        }
        if (!$this->matchesSignature($extension, $header)) {
            throw FileException::typeNotAllowed();
        }
    }

    private function matchesSignature(string $extension, string $header): bool
    {
        return match ($extension) {
            'jpg', 'jpeg' => str_starts_with($header, "\xff\xd8\xff"),
            'png' => str_starts_with($header, "\x89PNG\r\n\x1a\n"),
            'gif' => str_starts_with($header, 'GIF87a') || str_starts_with($header, 'GIF89a'),
            'webp' => strlen($header) >= 12
                && substr($header, 0, 4) === 'RIFF'
                && substr($header, 8, 4) === 'WEBP',
            'pdf' => str_starts_with($header, '%PDF-'),
            'zip', 'xlsx', 'docx' => str_starts_with($header, "PK\x03\x04")
                || str_starts_with($header, "PK\x05\x06")
                || str_starts_with($header, "PK\x07\x08"),
            'txt', 'csv', 'md' => $this->looksLikeText($header),
            default => false,
        };
    }

    private function looksLikeText(string $header): bool
    {
        if (!mb_check_encoding($header, 'UTF-8')) {
            return false;
        }
        $length = strlen($header);
        for ($index = 0; $index < $length; $index++) {
            $byte = ord($header[$index]);
            if ($byte === 0) {
                return false;
            }
            if ($byte < 32 && !in_array($byte, [9, 10, 13], true)) {
                return false;
            }
        }

        return true;
    }

    /**
     * 文本格式没有魔数，必须全文件扫描；否则把二进制 payload 放到
     * 前 4KiB 之后就能绕过头部轮廓检查。这里按 UTF-8 字节状态机流式验证，
     * 不整读入内存，也正确处理跨读块的多字节字符。
     *
     * @param resource $stream
     */
    private function textStreamIsClean(mixed $stream): bool
    {
        if (!rewind($stream)) {
            return false;
        }
        $needed = 0;
        $codepoint = 0;
        $minimum = 0;
        $lower = 0x80;
        $upper = 0xBF;
        while (!feof($stream)) {
            $chunk = fread($stream, 8192);
            if (!is_string($chunk)) {
                return false;
            }
            $length = strlen($chunk);
            for ($index = 0; $index < $length; $index++) {
                $byte = ord($chunk[$index]);
                if ($needed === 0) {
                    if ($byte < 0x80) {
                        if ($byte === 0 || ($byte < 32 && !in_array($byte, [9, 10, 13], true))) {
                            return false;
                        }
                        continue;
                    }
                    if ($byte >= 0xC2 && $byte <= 0xDF) {
                        $needed = 1;
                        $codepoint = $byte & 0x1F;
                        $minimum = 0x80;
                        $lower = 0x80;
                        continue;
                    }
                    if ($byte >= 0xE0 && $byte <= 0xEF) {
                        $needed = 2;
                        $codepoint = $byte & 0x0F;
                        $minimum = 0x800;
                        $lower = $byte === 0xE0 ? 0xA0 : 0x80;
                        $upper = $byte === 0xED ? 0x9F : 0xBF;
                        continue;
                    }
                    if ($byte >= 0xF0 && $byte <= 0xF4) {
                        $needed = 3;
                        $codepoint = $byte & 0x07;
                        $minimum = 0x10000;
                        $lower = $byte === 0xF0 ? 0x90 : 0x80;
                        $upper = $byte === 0xF4 ? 0x8F : 0xBF;
                        continue;
                    }

                    return false;
                }
                if ($byte < $lower || $byte > $upper) {
                    return false;
                }
                $codepoint = ($codepoint << 6) | ($byte & 0x3F);
                $needed--;
                $lower = 0x80;
                $upper = 0xBF;
                if ($needed === 0 && $codepoint < $minimum) {
                    return false;
                }
            }
        }

        return $needed === 0;
    }
}
