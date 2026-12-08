<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Application\File\Chunk;

use Sandadmin\Contract\Generated\ErrorCodeRegistry;
use Sandadmin\Domain\File\FileActor;
use Sandadmin\Domain\File\FileException;
use Sandadmin\Domain\File\FileVisibility;
use Sandadmin\Domain\File\UploadSession;
use Sandadmin\Domain\Tenancy\SingleOrgContext;
use Sandadmin\Http\ApiOutcome;

/**
 * /api/admin/v1/file-upload-sessions 契约组装层。
 * 会话只允许上传人本人读写，跨用户与跨组织都按不存在处理，避免枚举。
 */
final class ChunkUploadHttp
{
    private const SESSION_PATTERN = '/\A[0-9a-f]{32}\z/';

    private const SHA256_PATTERN = '/\A[0-9a-f]{64}\z/';

    /**
     * POST /file-upload-sessions
     *
     * @param array<array-key, mixed> $body
     * @return array{status: int, body: array<string, mixed>}
     */
    public static function begin(
        ChunkUploadService $chunks,
        ?FileActor $actor,
        array $body,
        string $requestId,
    ): array {
        if ($actor === null) {
            return self::unauthenticated($requestId);
        }
        $fields = [];
        $originalName = self::stringField($body, 'original_name', 255, $fields);
        $sizeBytes = self::intField($body, 'size_bytes', 1, null, $fields);
        $chunkSize = self::intField($body, 'chunk_size', 1, null, $fields);
        $sha256 = self::stringField($body, 'sha256', 64, $fields);
        if ($sha256 !== null && preg_match(self::SHA256_PATTERN, $sha256) !== 1) {
            $fields['sha256'] = ['文件 SHA-256 不正确'];
        }
        $visibility = self::visibility($body['visibility'] ?? null, $fields);
        if ($fields !== [] || $originalName === null || $sizeBytes === null || $chunkSize === null || $sha256 === null) {
            return self::validation($fields === [] ? ['file' => ['分片上传参数不完整']] : $fields, $requestId);
        }
        try {
            $session = $chunks->begin(
                SingleOrgContext::DEFAULT_ORG_ID,
                $originalName,
                $sizeBytes,
                $chunkSize,
                $sha256,
                $actor->userId,
                $visibility ?? FileVisibility::Private,
                new \DateTimeImmutable('now', new \DateTimeZone('UTC')),
            );

            return ApiOutcome::ok(self::payload($session), $requestId);
        } catch (FileException $error) {
            return self::fileFailure($error, $requestId);
        }
    }

    /** @return array{status: int, body: array<string, mixed>} */
    public static function show(ChunkUploadService $chunks, ?FileActor $actor, string $sessionId, string $requestId): array
    {
        if ($actor === null) {
            return self::unauthenticated($requestId);
        }
        if (!self::validSessionId($sessionId)) {
            return self::validation(['upload_session_id' => ['上传会话编号不正确']], $requestId);
        }
        try {
            return ApiOutcome::ok(self::payload($chunks->session(
                SingleOrgContext::DEFAULT_ORG_ID,
                $sessionId,
                $actor->userId,
            )), $requestId);
        } catch (FileException $error) {
            return self::fileFailure($error, $requestId);
        }
    }

    /**
     * PUT /file-upload-sessions/{id}/chunks/{index}
     *
     * @param resource $stream
     * @return array{status: int, body: array<string, mixed>}
     */
    public static function writeChunk(
        ChunkUploadService $chunks,
        ?FileActor $actor,
        string $sessionId,
        string $chunkIndex,
        mixed $stream,
        ?string $sha256,
        string $requestId,
    ): array {
        if ($actor === null) {
            return self::unauthenticated($requestId);
        }
        $fields = [];
        if (!self::validSessionId($sessionId)) {
            $fields['upload_session_id'] = ['上传会话编号不正确'];
        }
        if (preg_match('/\A\d{1,6}\z/', $chunkIndex) !== 1) {
            $fields['chunk_index'] = ['分片序号不正确'];
        }
        if ($sha256 !== null && preg_match(self::SHA256_PATTERN, $sha256) !== 1) {
            $fields['sha256'] = ['分片 SHA-256 不正确'];
        }
        if ($fields !== []) {
            return self::validation($fields, $requestId);
        }
        try {
            $session = $chunks->writeChunk(
                SingleOrgContext::DEFAULT_ORG_ID,
                $sessionId,
                $actor->userId,
                (int) $chunkIndex,
                $stream,
                $sha256,
                new \DateTimeImmutable('now', new \DateTimeZone('UTC')),
            );

            return ApiOutcome::ok(self::payload($session), $requestId);
        } catch (FileException $error) {
            return self::fileFailure($error, $requestId);
        }
    }

    /** @return array{status: int, body: array<string, mixed>} */
    public static function complete(ChunkUploadService $chunks, ?FileActor $actor, string $sessionId, string $requestId): array
    {
        if ($actor === null) {
            return self::unauthenticated($requestId);
        }
        if (!self::validSessionId($sessionId)) {
            return self::validation(['upload_session_id' => ['上传会话编号不正确']], $requestId);
        }
        try {
            $session = $chunks->complete(
                SingleOrgContext::DEFAULT_ORG_ID,
                $sessionId,
                $actor->userId,
                new \DateTimeImmutable('now', new \DateTimeZone('UTC')),
            );

            return ApiOutcome::ok(self::payload($session), $requestId);
        } catch (FileException $error) {
            return self::fileFailure($error, $requestId);
        }
    }

    /** @return array{status: int, body: array<string, mixed>} */
    public static function abort(ChunkUploadService $chunks, ?FileActor $actor, string $sessionId, string $requestId): array
    {
        if ($actor === null) {
            return self::unauthenticated($requestId);
        }
        if (!self::validSessionId($sessionId)) {
            return self::validation(['upload_session_id' => ['上传会话编号不正确']], $requestId);
        }
        try {
            $session = $chunks->abort(
                SingleOrgContext::DEFAULT_ORG_ID,
                $sessionId,
                $actor->userId,
                new \DateTimeImmutable('now', new \DateTimeZone('UTC')),
            );

            return ApiOutcome::ok(self::payload($session), $requestId);
        } catch (FileException $error) {
            return self::fileFailure($error, $requestId);
        }
    }

    /** @return array<string, mixed> */
    private static function payload(UploadSession $session): array
    {
        $uploaded = array_keys($session->chunks);
        sort($uploaded);
        $payload = [
            'upload_session_id' => $session->id,
            'state' => $session->state->value,
            'original_name' => $session->originalName,
            'extension' => $session->extension,
            'size_bytes' => $session->sizeBytes,
            'chunk_size' => $session->chunkSize,
            'chunk_count' => $session->chunkCount,
            'uploaded_indexes' => $uploaded,
            'missing_indexes' => $session->missingIndexes(),
            'visibility' => $session->visibility->value,
            'expires_at' => $session->expireTime->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\\TH:i:sP'),
        ];
        if ($session->fileId !== null) {
            $payload['file_id'] = $session->fileId;
        }

        return $payload;
    }

    /**
     * @param array<array-key, mixed> $body
     * @param array<string, list<string>> $fields
     */
    private static function stringField(array $body, string $name, int $maxLength, array &$fields): ?string
    {
        $value = $body[$name] ?? null;
        if (!is_string($value) || trim($value) === '' || mb_strlen($value) > $maxLength) {
            $fields[$name] = ['格式不正确'];

            return null;
        }

        return trim($value);
    }

    /**
     * @param array<array-key, mixed> $body
     * @param array<string, list<string>> $fields
     */
    private static function intField(array $body, string $name, int $minimum, ?int $maximum, array &$fields): ?int
    {
        $value = $body[$name] ?? null;
        if (!is_int($value) || $value < $minimum || ($maximum !== null && $value > $maximum)) {
            $fields[$name] = ['必须是有效整数'];

            return null;
        }

        return $value;
    }

    /** @param array<string, list<string>> $fields */
    private static function visibility(mixed $value, array &$fields): ?FileVisibility
    {
        if ($value === null || $value === '') {
            return null;
        }
        if ($value === 'private') {
            return FileVisibility::Private;
        }
        if ($value === 'public') {
            return FileVisibility::Public;
        }
        $fields['visibility'] = ['取值必须是 private 或 public'];

        return null;
    }

    private static function validSessionId(string $sessionId): bool
    {
        return preg_match(self::SESSION_PATTERN, $sessionId) === 1;
    }

    /** @return array{status: int, body: array<string, mixed>} */
    private static function unauthenticated(string $requestId): array
    {
        return ApiOutcome::fail(401, ErrorCodeRegistry::UNAUTHENTICATED, '请先登录', [], $requestId);
    }

    /**
     * @param array<string, list<string>> $fields
     * @return array{status: int, body: array<string, mixed>}
     */
    private static function validation(array $fields, string $requestId): array
    {
        return ApiOutcome::fail(400, ErrorCodeRegistry::VALIDATION_FAILED, '请求内容有误，请按提示修改', $fields, $requestId);
    }

    /** @return array{status: int, body: array<string, mixed>} */
    private static function fileFailure(FileException $error, string $requestId): array
    {
        return ApiOutcome::fail($error->status, $error->errorCode, $error->getMessage(), $error->fields, $requestId);
    }
}
