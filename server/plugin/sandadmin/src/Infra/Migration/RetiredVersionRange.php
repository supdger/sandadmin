<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Migration;

/**
 * 经宿主审定的退役迁移编号区间（P0-09）：
 * 仅允许宿主声明历史冻结区间（例如 0015–0040），普通插件严禁声明退役区间绕过连续性检查。
 */
final readonly class RetiredVersionRange
{
    public const HOST_AI_SPLIT_FROM = 15;
    public const HOST_AI_SPLIT_TO = 40;

    /**
     * @param array<string, string> $frozenFileHashes 可信退役清单登记的原始文件名 => sha256
     */
    public function __construct(
        public int $from,
        public int $to,
        public string $reason = '',
        public array $frozenFileHashes = [],
    ) {
        if ($this->from < 1 || $this->to < $this->from || $this->to > 9999) {
            throw new \InvalidArgumentException(
                "退役编号区间非法：{$this->from}-{$this->to}"
            );
        }
        foreach ($this->frozenFileHashes as $hash) {
            if (preg_match('/^[a-f0-9]{64}$/', $hash) !== 1) {
                throw new \InvalidArgumentException('退役编号区间的冻结文件 checksum 登记非法');
            }
        }
    }

    public static function hostAiSplit(): self
    {
        return new self(
            self::HOST_AI_SPLIT_FROM,
            self::HOST_AI_SPLIT_TO,
            'SandAI 迁出宿主核心后的冻结历史编号区间（0015–0040）',
        );
    }

    public function contains(int $versionNumber): bool
    {
        return $versionNumber >= $this->from && $versionNumber <= $this->to;
    }

    public function containsVersion(string $version): bool
    {
        if (preg_match('/^\d{4}$/', $version) !== 1) {
            return false;
        }

        return $this->contains((int) $version);
    }

    /** @return list<string> 可信清单登记的冻结文件名全集 */
    public function expectedFrozenFileNames(): array
    {
        return array_keys($this->frozenFileHashes);
    }

    /** 账本行的版本、原始文件名与 checksum 是否与可信退役清单的同一条登记吻合。 */
    public function isVerifiedRetiredRow(string $version, string $filename, string $checksum): bool
    {
        $expected = $this->frozenFileHashes[$filename] ?? null;

        return is_string($expected)
            && str_starts_with($filename, $version . '_') && hash_equals($expected, strtolower($checksum));
    }

    /** 冻结迁移文件及 down 文件是否逐字节命中可信退役清单。 */
    public function isVerifiedFrozenFile(MigrationFile $file): bool
    {
        if ($this->frozenFileHashes === []) {
            return false;
        }
        $upHash = $this->frozenFileHashes[$file->name] ?? null;
        if (!is_string($upHash) || !hash_equals($upHash, $file->checksum)) {
            return false;
        }
        if (!$file->hasDown()) {
            return false;
        }
        $downHash = $this->frozenFileHashes[(string) $file->downName] ?? null;

        return is_string($downHash) && hash_equals($downHash, $file->downChecksum());
    }

    public function label(): string
    {
        return str_pad((string) $this->from, 4, '0', STR_PAD_LEFT)
            . '–'
            . str_pad((string) $this->to, 4, '0', STR_PAD_LEFT);
    }
}
