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
        $scope = self::scope($body['scope'] ?? null);
        $sourceKey = self::text($body, 'source_key', 191);
        $title = self::text($body, 'title', 255);
        $content = self::content($body['content'] ?? null);
        $sourceUri = self::sourceUri($body['source_uri'] ?? '');
        $metadata = self::metadata($body['metadata'] ?? []);
        [$name, $collectionTitle] = self::COLLECTIONS[$scope];
        $collection = $this->knowledge->ensureCollection($orgId, $scope, $name, $collectionTitle);
        $receipt = $this->knowledge->upsertDocument($orgId, $collection->id, new AiKnowledgeDocument($sourceKey, $title, $content, $sourceUri, $metadata));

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
        if (is_string($scopeInput) && trim($scopeInput) !== '') {
            $scopes = [self::scope($scopeInput)];
        }
        $limitValue = $queryInput['limit'] ?? 5;
        if (!is_numeric($limitValue) || (int) $limitValue < 1 || (int) $limitValue > 20) {
            throw LvxuException::invalid(['limit' => ['数值要在 1 到 20 之间']]);
        }
        $filters = [];
        $docketNo = $queryInput['docket_no'] ?? null;
        if (is_string($docketNo) && trim($docketNo) !== '') {
            $filters['docket_no'] = trim($docketNo);
        }
        $hits = $this->knowledge->search(new AiKnowledgeQuery($orgId, $scopes, $text, (int) $limitValue, $filters));

        return ['hits' => AiKnowledgeService::citations($hits)];
    }

    private static function scope(mixed $value): string
    {
        if (!is_string($value) || !in_array($value, self::SCOPES, true)) {
            throw LvxuException::invalid(['scope' => ['只能是 lvxu:statute 或 lvxu:case']]);
        }

        return $value;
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
        if (!is_string($value) || strlen($value) > 512 || (!str_starts_with($value, '/') && !str_starts_with($value, 'https://'))) {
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
            $metadata[$key] = $item;
        }

        return $metadata;
    }
}
