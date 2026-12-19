<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace plugin\lvxu\app\service;

use Sandadmin\Domain\Ai\AiKnowledgeDocument;
use Sandadmin\Domain\Ai\AiKnowledgeQuery;
use Sandadmin\Module\Ai\AiKnowledgeService;

/** 律序知识库门面：作用域硬限定在法规与案卷两类，集合名由服务端决定，客户端不能越权指定。 */
final readonly class KnowledgeDocumentService
{
    public const SCOPES = ['lvxu:statute', 'lvxu:case'];
    private const COLLECTIONS = [
        'lvxu:statute' => ['statutes', '律序法规库'],
        'lvxu:case' => ['case_files', '律序案卷库'],
    ];

    public function __construct(private AiKnowledgeService $knowledge)
    {
    }

    /**
     * @param array<string,mixed> $body
     * @return array<string,mixed>
     */
    public function store(int $orgId, array $body): array
    {
        $allowed = ['scope', 'source_key', 'title', 'content', 'source_uri', 'metadata'];
        $unknown = [];
        foreach (array_keys($body) as $key) {
            if (!in_array($key, $allowed, true)) {
                $unknown[$key] = ['不支持这个字段'];
            }
        }
        if ($unknown !== []) {
            throw LvxuException::invalid($unknown);
        }
        $scope = self::scope($body['scope'] ?? null);
        $sourceKey = self::sourceKey($body['source_key'] ?? null);
        $title = self::text($body, 'title', 255);
        $content = self::content($body['content'] ?? null);
        $sourceUri = self::sourceUri($body['source_uri'] ?? '');
        $metadata = self::metadata($body['metadata'] ?? []);
        $document = new AiKnowledgeDocument($sourceKey, $title, $content, $sourceUri, $metadata);
        [$name, $collectionTitle] = self::COLLECTIONS[$scope];
        $collection = $this->knowledge->ensureCollection($orgId, $scope, $name, $collectionTitle);
        $receipt = $this->knowledge->upsertDocument($orgId, $collection->id, $document);

        return [
            'collection_id' => (string) $collection->id,
            'document_id' => (string) $receipt->documentId,
            'chunk_count' => $receipt->chunkCount,
            'changed' => $receipt->changed,
            'scope' => $scope,
            'source_key' => $sourceKey,
        ];
    }

    /**
     * @param array<string,mixed> $queryInput
     * @return array{hits:list<array<string,mixed>>}
     */
    public function search(int $orgId, array $queryInput): array
    {
        $text = self::text($queryInput, 'query', 500);
        $scopeInput = $queryInput['scope'] ?? null;
        $scopes = self::SCOPES;
        if ($scopeInput !== null && !is_string($scopeInput)) {
            throw LvxuException::invalid(['scope' => ['作用域格式不正确']]);
        }
        if (is_string($scopeInput) && trim($scopeInput) !== '') {
            $scopes = [self::scope($scopeInput)];
        }
        $limitValue = $queryInput['limit'] ?? 5;
        if (!(is_int($limitValue) || (is_string($limitValue) && preg_match('/^\d+$/', $limitValue) === 1))) {
            throw LvxuException::invalid(['limit' => ['数值要在 1 到 20 之间']]);
        }
        $limit = (int) $limitValue;
        if ($limit < 1 || $limit > 20) {
            throw LvxuException::invalid(['limit' => ['数值要在 1 到 20 之间']]);
        }
        $filters = [];
        $docketNo = $queryInput['docket_no'] ?? null;
        if ($docketNo !== null && !is_string($docketNo)) {
            throw LvxuException::invalid(['docket_no' => ['案号格式不正确']]);
        }
        if (is_string($docketNo) && trim($docketNo) !== '') {
            $filters['docket_no'] = trim($docketNo);
        }
        $hits = $this->knowledge->search(new AiKnowledgeQuery($orgId, $scopes, $text, $limit, $filters));

        return ['hits' => AiKnowledgeService::citations($hits)];
    }

    private static function scope(mixed $value): string
    {
        if (!is_string($value) || !in_array($value, self::SCOPES, true)) {
            throw LvxuException::invalid(['scope' => ['只能是 lvxu:statute 或 lvxu:case']]);
        }

        return $value;
    }


    private static function sourceKey(mixed $value): string
    {
        if (!is_string($value) || trim($value) === '') {
            throw LvxuException::invalid(['source_key' => ['来源键不能为空']]);
        }
        $sourceKey = trim($value);
        if (strlen($sourceKey) > 191 || preg_match('/[\x00-\x1F\x7F]/', $sourceKey) === 1) {
            throw LvxuException::invalid(['source_key' => ['来源键不能超过 191 字节且不能含控制字符']]);
        }

        return $sourceKey;
    }

    /** @param array<string,mixed> $body */
    private static function text(array $body, string $key, int $max): string
    {
        $value = $body[$key] ?? '';
        if (!is_string($value) || trim($value) === '' || mb_strlen(trim($value)) > $max) {
            throw LvxuException::invalid([$key => ['请正确填写，长度不能超过 ' . $max . ' 字']]);
        }

        return trim($value);
    }

    private static function content(mixed $value): string
    {
        if (!is_string($value) || trim($value) === '' || strlen($value) > AiKnowledgeDocument::MAX_CONTENT_BYTES) {
            throw LvxuException::invalid(['content' => ['正文不能为空且不能超过 2MB']]);
        }

        return $value;
    }

    private static function sourceUri(mixed $value): string
    {
        if ($value === null || $value === '') {
            return '';
        }
        if (!is_string($value) || strlen($value) > 512
            || (!str_starts_with($value, '/') && !str_starts_with($value, 'https://'))
            || preg_match('#^(https?://|/)[^\s<>"\x00-\x1F]*$#i', $value) !== 1) {
            throw LvxuException::invalid(['source_uri' => ['来源地址只能是站内路径或 https 地址']]);
        }

        return $value;
    }

    /** @return array<string,string|int|float|bool> */
    private static function metadata(mixed $value): array
    {
        if ($value === null) {
            return [];
        }
        if (!is_array($value) || count($value) > 32) {
            throw LvxuException::invalid(['metadata' => ['元数据格式不正确']]);
        }
        $metadata = [];
        foreach ($value as $key => $item) {
            if (!is_string($key) || preg_match('/^[a-z][a-z0-9_]{0,63}$/', $key) !== 1 || !(is_string($item) || is_int($item) || is_float($item) || is_bool($item))) {
                throw LvxuException::invalid(['metadata' => ['元数据键名与取值不正确']]);
            }
            if (is_string($item) && mb_strlen($item) > 255) {
                throw LvxuException::invalid(['metadata' => ['元数据取值不能超过 255 字']]);
            }
            $metadata[$key] = $item;
        }

        return $metadata;
    }
}
