<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Migration;

use Sandadmin\Infra\Migration\Exception\MigrationException;

/**
 * 流式索引解析 schema-contract.json，以固定 64 KiB 缓冲顺序扫描并按需读取单版本 objects。
 *
 * @phpstan-type VersionIndex array{
 *     complete: bool,
 *     has_objects: bool,
 *     objects_offset: int|null,
 *     objects_length: int|null,
 * }
 * @phpstan-type NamespaceIndex array{
 *     managed_objects: mixed,
 *     down_terminal: mixed,
 *     files: mixed,
 *     historical_variants: mixed,
 *     versions: array<string, VersionIndex|null>,
 *     versions_valid: bool,
 * }
 * @phpstan-type ParsedManifest array{
 *     format_version: mixed,
 *     dialect: mixed,
 *     namespaces: array<string, NamespaceIndex|null>|null,
 * }
 */
final class SchemaStreamParser
{
    private const CHUNK_SIZE = 65536;

    /** @var resource */
    private $fh;
    private string $buf = '';
    private int $bufStart = 0;
    private int $pos = 0;
    private int $len = 0;
    private bool $eof = false;

    /** @param resource $fh */
    private function __construct($fh, private readonly string $path)
    {
        $this->fh = $fh;
    }

    /** @return ParsedManifest */
    public static function parseFile(string $path): array
    {
        $fh = @fopen($path, 'rb');
        if ($fh === false) {
            throw new MigrationException("结构清单不可读：{$path}");
        }
        try {
            $parser = new self($fh, $path);

            return $parser->parseRoot();
        } finally {
            fclose($fh);
        }
    }

    /**
     * 按字节区间读取单个版本的 objects JSON 并解码。
     *
     * @return array<array-key, mixed>
     */
    public static function readObjectsSlice(string $path, int $offset, int $length): array
    {
        $fh = @fopen($path, 'rb');
        if ($fh === false) {
            throw new MigrationException("结构清单不可读：{$path}");
        }
        try {
            if (fseek($fh, $offset, SEEK_SET) !== 0) {
                throw new MigrationException("结构清单定位失败：{$path}");
            }
            $raw = '';
            $remaining = $length;
            while ($remaining > 0) {
                $chunk = fread($fh, min(self::CHUNK_SIZE, $remaining));
                if ($chunk === false || $chunk === '') {
                    throw new MigrationException("结构清单读取截断：{$path}");
                }
                $raw .= $chunk;
                $remaining -= strlen($chunk);
            }
        } finally {
            fclose($fh);
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            throw new MigrationException("结构清单版本对象不是合法 JSON 对象：{$path}");
        }

        return $decoded;
    }

    /** @return ParsedManifest */
    private function parseRoot(): array
    {
        $this->skipWhitespace();
        if ($this->peekChar() !== '{') {
            throw new MigrationException("结构清单不是合法 JSON：{$this->path}");
        }
        $this->advance(1);

        $formatVersion = null;
        $dialect = null;
        $namespaces = null;

        $this->skipWhitespace();
        if ($this->peekChar() === '}') {
            $this->advance(1);
        } else {
            while (true) {
                $key = $this->readString();
                $this->expectChar(':');
                if ($key === 'format_version') {
                    $formatVersion = $this->decodeRawValue($this->readRawValue());
                } elseif ($key === 'dialect') {
                    $dialect = $this->decodeRawValue($this->readRawValue());
                } elseif ($key === 'namespaces') {
                    $namespaces = $this->parseNamespaces();
                } else {
                    $this->skipValue();
                }
                $this->skipWhitespace();
                $next = $this->peekChar();
                if ($next === ',') {
                    $this->advance(1);
                    continue;
                }
                if ($next === '}') {
                    $this->advance(1);
                    break;
                }
                throw new MigrationException("结构清单不是合法 JSON：{$this->path}");
            }
        }

        $this->skipWhitespace();
        if ($this->peekChar() !== null) {
            throw new MigrationException("结构清单不是合法 JSON：{$this->path}");
        }

        return [
            'format_version' => $formatVersion,
            'dialect' => $dialect,
            'namespaces' => $namespaces,
        ];
    }

    /** @return array<string, NamespaceIndex|null>|null */
    private function parseNamespaces(): ?array
    {
        $this->skipWhitespace();
        if ($this->peekChar() !== '{') {
            $this->skipValue();

            return null;
        }
        $this->advance(1);
        $result = [];
        $this->skipWhitespace();
        if ($this->peekChar() === '}') {
            $this->advance(1);

            return $result;
        }
        while (true) {
            $nsKey = $this->readString();
            $this->expectChar(':');
            $result[$nsKey] = $this->parseNamespaceEntry();
            $this->skipWhitespace();
            $next = $this->peekChar();
            if ($next === ',') {
                $this->advance(1);
                continue;
            }
            if ($next === '}') {
                $this->advance(1);
                break;
            }
            throw new MigrationException("结构清单不是合法 JSON：{$this->path}");
        }

        return $result;
    }

    /** @return NamespaceIndex|null */
    private function parseNamespaceEntry(): ?array
    {
        $this->skipWhitespace();
        if ($this->peekChar() !== '{') {
            $this->skipValue();

            return null;
        }
        $this->advance(1);
        $managedObjects = null;
        $downTerminal = null;
        $files = null;
        $historicalVariants = null;
        $versions = [];
        $versionsValid = false;

        $this->skipWhitespace();
        if ($this->peekChar() === '}') {
            $this->advance(1);

            return [
                'managed_objects' => null,
                'down_terminal' => null,
                'files' => null,
                'historical_variants' => null,
                'versions' => [],
                'versions_valid' => false,
            ];
        }
        while (true) {
            $key = $this->readString();
            $this->expectChar(':');
            if ($key === 'managed_objects') {
                $managedObjects = $this->decodeRawValue($this->readRawValue());
            } elseif ($key === 'down_terminal') {
                $downTerminal = $this->decodeRawValue($this->readRawValue());
            } elseif ($key === 'files') {
                $files = $this->decodeRawValue($this->readRawValue());
            } elseif ($key === 'historical_variants') {
                $historicalVariants = $this->decodeRawValue($this->readRawValue());
            } elseif ($key === 'versions') {
                $parsedVersions = $this->parseVersions();
                if ($parsedVersions !== null) {
                    $versions = $parsedVersions;
                    $versionsValid = true;
                } else {
                    $versions = [];
                    $versionsValid = false;
                }
            } else {
                $this->skipValue();
            }
            $this->skipWhitespace();
            $next = $this->peekChar();
            if ($next === ',') {
                $this->advance(1);
                continue;
            }
            if ($next === '}') {
                $this->advance(1);
                break;
            }
            throw new MigrationException("结构清单不是合法 JSON：{$this->path}");
        }

        return [
            'managed_objects' => $managedObjects,
            'down_terminal' => $downTerminal,
            'files' => $files,
            'historical_variants' => $historicalVariants,
            'versions' => $versions,
            'versions_valid' => $versionsValid,
        ];
    }

    /** @return array<string, VersionIndex|null>|null */
    private function parseVersions(): ?array
    {
        $this->skipWhitespace();
        if ($this->peekChar() !== '{') {
            $this->skipValue();

            return null;
        }
        $this->advance(1);
        $versions = [];
        $this->skipWhitespace();
        if ($this->peekChar() === '}') {
            $this->advance(1);

            return $versions;
        }
        while (true) {
            $version = $this->readString();
            $this->expectChar(':');
            $versions[$version] = $this->parseVersionEntry();
            $this->skipWhitespace();
            $next = $this->peekChar();
            if ($next === ',') {
                $this->advance(1);
                continue;
            }
            if ($next === '}') {
                $this->advance(1);
                break;
            }
            throw new MigrationException("结构清单不是合法 JSON：{$this->path}");
        }

        return $versions;
    }

    /** @return VersionIndex|null */
    private function parseVersionEntry(): ?array
    {
        $this->skipWhitespace();
        if ($this->peekChar() !== '{') {
            $this->skipValue();

            return null;
        }
        $this->advance(1);
        $complete = false;
        $hasObjects = false;
        $objectsOffset = null;
        $objectsLength = null;

        $this->skipWhitespace();
        if ($this->peekChar() === '}') {
            $this->advance(1);

            return [
                'complete' => false,
                'has_objects' => false,
                'objects_offset' => null,
                'objects_length' => null,
            ];
        }
        while (true) {
            $key = $this->readString();
            $this->expectChar(':');
            if ($key === 'complete') {
                $complete = $this->decodeRawValue($this->readRawValue()) === true;
            } elseif ($key === 'objects') {
                $span = $this->skipValue();
                if ($span['first_char'] === '{' || $span['first_char'] === '[') {
                    $hasObjects = true;
                    $objectsOffset = $span['offset'];
                    $objectsLength = $span['length'];
                } else {
                    $hasObjects = false;
                    $objectsOffset = null;
                    $objectsLength = null;
                }
            } else {
                $this->skipValue();
            }
            $this->skipWhitespace();
            $next = $this->peekChar();
            if ($next === ',') {
                $this->advance(1);
                continue;
            }
            if ($next === '}') {
                $this->advance(1);
                break;
            }
            throw new MigrationException("结构清单不是合法 JSON：{$this->path}");
        }

        return [
            'complete' => $complete,
            'has_objects' => $hasObjects,
            'objects_offset' => $objectsOffset,
            'objects_length' => $objectsLength,
        ];
    }

    private function readString(): string
    {
        $this->skipWhitespace();
        if ($this->peekChar() !== '"') {
            throw new MigrationException("结构清单不是合法 JSON：{$this->path}");
        }
        $raw = '"';
        $this->advance(1);
        while (true) {
            if (!$this->ensure(1)) {
                throw new MigrationException("结构清单不是合法 JSON：{$this->path}");
            }
            $span = strcspn($this->buf, '"\\', $this->pos);
            if ($span > 0) {
                $raw .= substr($this->buf, $this->pos, $span);
                $this->pos += $span;
            }
            if ($this->pos >= $this->len) {
                continue;
            }
            $ch = $this->buf[$this->pos];
            if ($ch === '"') {
                $raw .= '"';
                $this->pos++;
                break;
            }
            // 转义字符
            if (!$this->ensure(2)) {
                throw new MigrationException("结构清单不是合法 JSON：{$this->path}");
            }
            $raw .= substr($this->buf, $this->pos, 2);
            $this->pos += 2;
        }
        $decoded = json_decode($raw, true);
        if (!is_string($decoded)) {
            throw new MigrationException("结构清单不是合法 JSON：{$this->path}");
        }

        return $decoded;
    }

    private function readRawValue(): string
    {
        $this->skipWhitespace();
        $first = $this->peekChar();
        if ($first === null) {
            throw new MigrationException("结构清单不是合法 JSON：{$this->path}");
        }
        if ($first === '"') {
            return $this->readRawString();
        }
        if ($first === '{' || $first === '[') {
            return $this->readRawContainer();
        }
        $raw = '';
        while (true) {
            if (!$this->ensure(1)) {
                break;
            }
            $span = strcspn($this->buf, " \t\r\n,}]", $this->pos);
            if ($span > 0) {
                $raw .= substr($this->buf, $this->pos, $span);
                $this->pos += $span;
            }
            if ($this->pos < $this->len) {
                break;
            }
        }
        if ($raw === '') {
            throw new MigrationException("结构清单不是合法 JSON：{$this->path}");
        }

        return $raw;
    }

    private function readRawString(): string
    {
        $raw = '"';
        $this->advance(1);
        while (true) {
            if (!$this->ensure(1)) {
                throw new MigrationException("结构清单不是合法 JSON：{$this->path}");
            }
            $span = strcspn($this->buf, '"\\', $this->pos);
            if ($span > 0) {
                $raw .= substr($this->buf, $this->pos, $span);
                $this->pos += $span;
            }
            if ($this->pos >= $this->len) {
                continue;
            }
            $ch = $this->buf[$this->pos];
            if ($ch === '"') {
                $raw .= '"';
                $this->pos++;

                return $raw;
            }
            if (!$this->ensure(2)) {
                throw new MigrationException("结构清单不是合法 JSON：{$this->path}");
            }
            $raw .= substr($this->buf, $this->pos, 2);
            $this->pos += 2;
        }
    }

    private function readRawContainer(): string
    {
        $raw = '';
        $depth = 0;
        $quoted = false;
        while (true) {
            if (!$this->ensure(1)) {
                throw new MigrationException("结构清单不是合法 JSON：{$this->path}");
            }
            if ($quoted) {
                $span = strcspn($this->buf, '"\\', $this->pos);
                if ($span > 0) {
                    $raw .= substr($this->buf, $this->pos, $span);
                    $this->pos += $span;
                }
                // 字符串跨缓冲块时先续读，不能把下一块的首字符当转义处理
                if ($this->pos >= $this->len) {
                    continue;
                }
                $ch = $this->buf[$this->pos];
                if ($ch === '"') {
                    $raw .= '"';
                    $this->pos++;
                    $quoted = false;
                } else {
                    if (!$this->ensure(2)) {
                        throw new MigrationException("结构清单不是合法 JSON：{$this->path}");
                    }
                    $raw .= substr($this->buf, $this->pos, 2);
                    $this->pos += 2;
                }
                continue;
            }
            $span = strcspn($this->buf, '{}[]"', $this->pos);
            if ($span > 0) {
                $raw .= substr($this->buf, $this->pos, $span);
                $this->pos += $span;
            }
            if ($this->pos >= $this->len) {
                continue;
            }
            $ch = $this->buf[$this->pos];
            $raw .= $ch;
            $this->pos++;
            if ($ch === '"') {
                $quoted = true;
            } elseif ($ch === '{' || $ch === '[') {
                $depth++;
            } elseif ($ch === '}' || $ch === ']') {
                $depth--;
                if ($depth === 0) {
                    return $raw;
                }
                if ($depth < 0) {
                    throw new MigrationException("结构清单不是合法 JSON：{$this->path}");
                }
            }
        }
    }

    /** @return array{offset: int, length: int, first_char: string} */
    private function skipValue(): array
    {
        $this->skipWhitespace();
        $first = $this->peekChar();
        if ($first === null) {
            throw new MigrationException("结构清单不是合法 JSON：{$this->path}");
        }
        $startOffset = $this->currentOffset();
        if ($first === '"') {
            $this->skipString();
        } elseif ($first === '{' || $first === '[') {
            $this->skipContainer();
        } else {
            while (true) {
                if (!$this->ensure(1)) {
                    break;
                }
                $span = strcspn($this->buf, " \t\r\n,}]", $this->pos);
                $this->pos += $span;
                if ($this->pos < $this->len) {
                    break;
                }
            }
        }
        $endOffset = $this->currentOffset();
        if ($endOffset <= $startOffset) {
            throw new MigrationException("结构清单不是合法 JSON：{$this->path}");
        }

        return [
            'offset' => $startOffset,
            'length' => $endOffset - $startOffset,
            'first_char' => $first,
        ];
    }

    private function skipString(): void
    {
        $this->advance(1);
        while (true) {
            if (!$this->ensure(1)) {
                throw new MigrationException("结构清单不是合法 JSON：{$this->path}");
            }
            $span = strcspn($this->buf, '"\\', $this->pos);
            $this->pos += $span;
            if ($this->pos >= $this->len) {
                continue;
            }
            $ch = $this->buf[$this->pos];
            if ($ch === '"') {
                $this->pos++;

                return;
            }
            if (!$this->ensure(2)) {
                throw new MigrationException("结构清单不是合法 JSON：{$this->path}");
            }
            $this->pos += 2;
        }
    }

    private function skipContainer(): void
    {
        $depth = 0;
        $quoted = false;
        while (true) {
            if (!$this->ensure(1)) {
                throw new MigrationException("结构清单不是合法 JSON：{$this->path}");
            }
            if ($quoted) {
                $span = strcspn($this->buf, '"\\', $this->pos);
                $this->pos += $span;
                if ($this->pos >= $this->len) {
                    continue;
                }
                $ch = $this->buf[$this->pos];
                if ($ch === '"') {
                    $this->pos++;
                    $quoted = false;
                } else {
                    if (!$this->ensure(2)) {
                        throw new MigrationException("结构清单不是合法 JSON：{$this->path}");
                    }
                    $this->pos += 2;
                }
                continue;
            }
            $span = strcspn($this->buf, '{}[]"', $this->pos);
            $this->pos += $span;
            if ($this->pos >= $this->len) {
                continue;
            }
            $ch = $this->buf[$this->pos];
            $this->pos++;
            if ($ch === '"') {
                $quoted = true;
            } elseif ($ch === '{' || $ch === '[') {
                $depth++;
            } elseif ($ch === '}' || $ch === ']') {
                $depth--;
                if ($depth === 0) {
                    return;
                }
                if ($depth < 0) {
                    throw new MigrationException("结构清单不是合法 JSON：{$this->path}");
                }
            }
        }
    }

    private function decodeRawValue(string $raw): mixed
    {
        try {
            return json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new MigrationException("结构清单不是合法 JSON：{$this->path}");
        }
    }

    private function skipWhitespace(): void
    {
        while (true) {
            if (!$this->ensure(1)) {
                return;
            }
            $span = strspn($this->buf, " \t\r\n", $this->pos);
            $this->pos += $span;
            if ($this->pos < $this->len) {
                return;
            }
        }
    }

    private function expectChar(string $expected): void
    {
        $this->skipWhitespace();
        if ($this->peekChar() !== $expected) {
            throw new MigrationException("结构清单不是合法 JSON：{$this->path}");
        }
        $this->advance(1);
    }

    private function peekChar(): ?string
    {
        if (!$this->ensure(1)) {
            return null;
        }

        return $this->buf[$this->pos];
    }

    private function advance(int $bytes): void
    {
        $this->pos += $bytes;
    }

    private function currentOffset(): int
    {
        return $this->bufStart + $this->pos;
    }

    private function ensure(int $minBytes): bool
    {
        if ($this->len - $this->pos >= $minBytes) {
            return true;
        }
        if ($this->eof) {
            return false;
        }
        if ($this->pos > 0) {
            $this->bufStart += $this->pos;
            $this->buf = substr($this->buf, $this->pos);
            $this->pos = 0;
            $this->len = strlen($this->buf);
        }
        while ($this->len < $minBytes) {
            $chunk = fread($this->fh, self::CHUNK_SIZE);
            if ($chunk === false || $chunk === '') {
                $this->eof = true;
                break;
            }
            $this->buf .= $chunk;
            $this->len += strlen($chunk);
        }

        return $this->len - $this->pos >= $minBytes;
    }
}
