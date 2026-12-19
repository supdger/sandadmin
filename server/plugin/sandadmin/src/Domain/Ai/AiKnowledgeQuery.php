<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Ai;


/**
 * 知识库检索请求。scopes 是必须命中的业务作用域（如 lvxu:statute），检索实现只能在
 * 这些作用域且属于 orgId 的启用集合里找；filters 是文档元数据等值过滤，键为小写蛇形。
 */
final readonly class AiKnowledgeQuery
{
    public const MAX_LIMIT = 20;
    public const MAX_TEXT_CHARS = 500;

    /** @var list<string> */
    public array $scopes;

    /** @var list<int>|null */
    public ?array $collectionIds;

    /** @var array<string, string|int|float|bool> */
    public array $filters;

    public string $text;

    /**
     * @param list<string> $scopes
     * @param array<string, string|int|float|bool> $filters
     * @param list<int>|null $collectionIds null 表示作用域内全部启用集合
     */
    public function __construct(
        public int $orgId,
        array $scopes,
        string $text,
        public int $limit = 5,
        array $filters = [],
        ?array $collectionIds = null,
    ) {
        if ($orgId < 1) {
            throw new \InvalidArgumentException('知识库检索组织号必须是正整数');
        }
        $clean = [];
        foreach ($scopes as $scope) {
            if (!self::isScope($scope)) {
                throw new \InvalidArgumentException('知识库作用域非法');
            }
            $clean[] = $scope;
        }
        if ($clean === []) {
            throw new \InvalidArgumentException('知识库检索至少需要一个作用域');
        }
        $text = trim($text);
        if ($text === '' || mb_strlen($text) > self::MAX_TEXT_CHARS) {
            throw new \InvalidArgumentException('知识库检索词不能为空且不能超过 500 字符');
        }
        if ($limit < 1 || $limit > self::MAX_LIMIT) {
            throw new \InvalidArgumentException('知识库检索条数必须在 1..20');
        }
        foreach ($filters as $key => $value) {
            if (preg_match('/^[a-z][a-z0-9_]{0,63}$/', $key) !== 1) {
                throw new \InvalidArgumentException('知识库元数据过滤键非法');
            }
            if (is_string($value) && mb_strlen($value) > 255) {
                throw new \InvalidArgumentException('知识库元数据过滤值过长');
            }
        }
        if ($collectionIds !== null) {
            foreach ($collectionIds as $id) {
                if ($id < 1) {
                    throw new \InvalidArgumentException('知识库集合编号必须是正整数');
                }
            }
            $collectionIds = array_values(array_unique($collectionIds));
        }
        $this->scopes = array_values(array_unique($clean));
        $this->text = $text;
        $this->filters = $filters;
        $this->collectionIds = $collectionIds;
    }

    /** 作用域写法：插件标识开头，可用 . 或 : 分段，如 lvxu:statute、lvxu.case:civil，全长不超过 64。 */
    public static function isScope(string $scope): bool
    {
        return strlen($scope) <= 64
            && preg_match('/^[a-z][a-z0-9_]{0,31}([.:][a-z0-9_]{1,31})*$/', $scope) === 1;
    }

    /** @param array<string, mixed> $metadata */
    public function matchesMetadata(array $metadata): bool
    {
        foreach ($this->filters as $key => $expected) {
            if (!array_key_exists($key, $metadata) || $metadata[$key] !== $expected) {
                return false;
            }
        }

        return true;
    }
}
