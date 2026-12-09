<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\File;

use Sandadmin\Application\Error\ErrorText;

/**
 * 对象存储键。组织前缀固定为 org/<正整数组织号>，后续段只允许受控字符；
 * 不接受绝对路径、反斜杠、百分号编码、空段与 .. 段。
 */
final readonly class ObjectKey
{
    public const MAX_BYTES = 240;

    private const ORG_PATTERN = '/\A[1-9][0-9]{0,18}\z/';

    private const SEGMENT_PATTERN = '/\A[a-z0-9][a-z0-9._-]{0,63}\z/';

    private function __construct(
        public string $value,
        public int $orgId,
    ) {
    }

    /** 生成组织隔离的随机对象键；随机段不含原始文件名。 */
    public static function mint(int $orgId): self
    {
        return self::forPath($orgId, [bin2hex(random_bytes(16))]);
    }

    /**
     * 按显式段构造对象键。段由调用方用常量化命名（如 uploads、chunks），
     * 不接受用户输入原文。
     *
     * @param list<string> $segments
     */
    public static function forPath(int $orgId, array $segments): self
    {
        self::assertOrg($orgId);
        if ($segments === []) {
            throw new \InvalidArgumentException(ErrorText::detail('object_key_segment_required'));
        }
        foreach ($segments as $segment) {
            self::assertSegment($segment);
        }

        return self::parse('org/' . $orgId . '/' . implode('/', $segments));
    }

    public static function parse(string $value): self
    {
        if ($value === '' || strlen($value) > self::MAX_BYTES || str_contains($value, "\0")) {
            throw new \InvalidArgumentException(ErrorText::detail('object_key_format_invalid'));
        }
        if (str_contains($value, '\\') || str_contains($value, '%') || str_starts_with($value, '/')) {
            throw new \InvalidArgumentException(ErrorText::detail('object_key_path_character_invalid'));
        }
        $segments = explode('/', $value);
        if (count($segments) < 3) {
            throw new \InvalidArgumentException(ErrorText::detail('object_key_org_prefix_missing'));
        }
        $prefix = array_shift($segments);
        $orgRaw = array_shift($segments);
        if ($prefix !== 'org' || preg_match(self::ORG_PATTERN, $orgRaw) !== 1) {
            throw new \InvalidArgumentException(ErrorText::detail('object_key_org_prefix_invalid'));
        }
        foreach ($segments as $index => $segment) {
            self::assertSegment($segment);
            if ($segment === 'org' && isset($segments[$index + 1]) && preg_match(self::ORG_PATTERN, $segments[$index + 1]) === 1) {
                throw new \InvalidArgumentException(ErrorText::detail('object_key_org_prefix_nested'));
            }
        }
        $orgId = (int) $orgRaw;
        self::assertOrg($orgId);

        return new self($value, $orgId);
    }

    public function child(string $segment): self
    {
        self::assertSegment($segment);

        return self::parse($this->value . '/' . $segment);
    }

    public function belongsTo(int $orgId): bool
    {
        return $this->orgId === $orgId;
    }

    private static function assertOrg(int $orgId): void
    {
        if ($orgId < 1) {
            throw new \InvalidArgumentException(ErrorText::detail('org_number_positive_integer_required'));
        }
    }

    private static function assertSegment(string $segment): void
    {
        if (preg_match(self::SEGMENT_PATTERN, $segment) !== 1 || str_contains($segment, '..')) {
            throw new \InvalidArgumentException(ErrorText::detail('object_key_path_segment_invalid'));
        }
    }
}
