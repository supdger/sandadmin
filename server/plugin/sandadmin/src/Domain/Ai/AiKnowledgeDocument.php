<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Ai;


/**
 * 待入库文档。sourceKey 是业务侧稳定来源键（如法规条目号、案卷号），同一集合内唯一，
 * 重复写入按内容摘要判断是否需要重切片；metadata 只收标量值，供检索过滤与引用展示。
 * shouldReplace 为 false 时，内容变化不能直接覆盖旧切片，必须先让调用方确认。
 */
final readonly class AiKnowledgeDocument
{
    public const MAX_CONTENT_BYTES = 2_000_000;

    /** @var array<string, string|int|float|bool> */
    public array $metadata;

    /** @param array<string, string|int|float|bool> $metadata */
    public function __construct(
        public string $sourceKey,
        public string $title,
        public string $content,
        public string $sourceUri = '',
        array $metadata = [],
        public bool $shouldReplace = true,
    ) {
        if ($sourceKey === '' || strlen($sourceKey) > 191 || preg_match('/[\x00-\x1F\x7F]/', $sourceKey) === 1) {
            throw new \InvalidArgumentException('知识库来源键不能为空、不能超过 191 字节且不能含控制字符');
        }
        if (trim($title) === '' || mb_strlen($title) > 255) {
            throw new \InvalidArgumentException('知识库文档标题不能为空且不能超过 255 字符');
        }
        if (trim($content) === '' || strlen($content) > self::MAX_CONTENT_BYTES) {
            throw new \InvalidArgumentException('知识库文档正文不能为空且不能超过 2MB');
        }
        if (strlen($sourceUri) > 512 || ($sourceUri !== '' && preg_match('#^(https?://|/)[^\s<>"\x00-\x1F]*$#i', $sourceUri) !== 1)) {
            throw new \InvalidArgumentException('知识库来源地址只能是 http(s) 绝对地址或站内路径');
        }
        foreach ($metadata as $key => $value) {
            if (preg_match('/^[a-z][a-z0-9_]{0,63}$/', $key) !== 1) {
                throw new \InvalidArgumentException('知识库元数据键必须是小写蛇形');
            }
            if (is_string($value) && mb_strlen($value) > 255) {
                throw new \InvalidArgumentException('知识库元数据值过长');
            }
        }
        if (count($metadata) > 32) {
            throw new \InvalidArgumentException('知识库元数据不能超过 32 项');
        }
        $this->metadata = $metadata;
    }

    public function contentHash(): string
    {
        return hash('sha256', $this->content);
    }
}
