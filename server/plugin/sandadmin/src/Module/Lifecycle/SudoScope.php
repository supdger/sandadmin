<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Lifecycle;

/**
 * 操作级二次验证绑定范围。
 * 任一字段与后续提交的写请求不一致，凭据校验即失败。
 */
final readonly class SudoScope
{
    public function __construct(
        public int $userId,
        public string $sessionId,
        public int $authzVersion,
        public SudoOperation $operation,
        public string $pluginCode,
        public ?string $targetVersion,
        public ?string $packageHash,
        public string $requestHash,
    ) {
    }

    /** 规范化载荷计算稳定请求体摘要（小写 64 位 SHA-256）。 */
    /**
     * @param array<string, mixed> $payload
     */
    public static function hashPayload(array $payload): string
    {
        $sorted = self::sortRecursive($payload);
        // 空请求体在 JSON 里是对象 {}，不是数组 []；浏览器与后端必须共用同一规范化形状。
        $encoded = json_encode($sorted === [] ? new \stdClass() : $sorted, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return hash('sha256', is_string($encoded) ? $encoded : '{}');
    }

    public function matches(self $other): bool
    {
        return $this->userId === $other->userId
            && hash_equals($this->sessionId, $other->sessionId)
            && $this->authzVersion === $other->authzVersion
            && $this->operation === $other->operation
            && $this->pluginCode === $other->pluginCode
            && $this->targetVersion === $other->targetVersion
            && $this->packageHash === $other->packageHash
            && hash_equals($this->requestHash, $other->requestHash);
    }

    /**
     * @param array<mixed> $input
     *
     * @return array<mixed>
     */
    private static function sortRecursive(array $input): array
    {
        if (array_is_list($input)) {
            $result = [];
            foreach ($input as $item) {
                $result[] = is_array($item) ? self::sortRecursive($item) : $item;
            }

            return $result;
        }
        ksort($input);
        $result = [];
        foreach ($input as $key => $value) {
            $result[$key] = is_array($value) ? self::sortRecursive($value) : $value;
        }

        return $result;
    }
}
