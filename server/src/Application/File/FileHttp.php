<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Application\File;

use Sandadmin\Application\Error\ErrorText;
use Sandadmin\Contract\Generated\ErrorCodeRegistry;
use Sandadmin\Contract\Generated\PermissionRegistry;
use Sandadmin\Domain\File\FileActor;
use Sandadmin\Domain\File\FileException;
use Sandadmin\Domain\File\FileKind;
use Sandadmin\Domain\File\FileQuery;
use Sandadmin\Domain\File\FileUsageState;
use Sandadmin\Domain\File\FileVisibility;
use Sandadmin\Domain\File\UsageAccess;
use Sandadmin\Domain\File\UsageDraft;
use Sandadmin\Http\ApiOutcome;

/**
 * /api/admin/v1/files 契约形状的组装层：入参校验、权限判定、
 * FileObject/PageFile/TaskAccepted/ErrorEnvelope 输出，不含 HTTP 传输细节。
 * 成功信封 {data,request_id}、失败信封 {code,message,fields,request_id}；
 * 错误码只用 api-conventions §2.4 总表。B2 统一错误实现（#56）合入后，
 * 控制器改调其 ErrorResponder/JsonErrorResponse，本类输出形状不变。
 */
final class FileHttp
{
    private const FILE_ID_PATTERN = '/\A\d{1,18}\z/';

    private const PERMISSION_INDEX = PermissionRegistry::FILE_INDEX;

    private const PERMISSION_DELETE = PermissionRegistry::FILE_DELETE;

    private const PERMISSION_CLEANUP = PermissionRegistry::FILE_CLEANUP;

    private const IDEMPOTENCY_PATTERN = '/^[A-Za-z0-9._~-]{1,128}$/';

    /**
     * POST /files。multipart 的 file 字段由控制器提取为流后传入；
     * visibility/usage 为可选表单字段，Idempotency-Key 防重复上传。
     *
     * @param resource $stream
     * @return array{status: int, body: array<string, mixed>}
     */
    public static function upload(
        UploadService $uploads,
        ?FileActor $actor,
        mixed $stream,
        ?int $contentLength,
        string $originalName,
        mixed $visibilityParam,
        mixed $usageParam,
        ?string $idempotencyKey,
        string $requestId,
    ): array {
        if ($actor === null) {
            return self::failure(401, ErrorCodeRegistry::UNAUTHENTICATED, ErrorText::forCode(ErrorCodeRegistry::UNAUTHENTICATED), [], $requestId);
        }
        $fields = [];
        $keyError = self::idempotencyKeyError($idempotencyKey);
        if ($keyError !== null) {
            $fields['idempotency_key'] = [$keyError];
        }
        $visibility = self::visibility($visibilityParam, $fields);
        $usage = self::usage($usageParam, $fields);
        if ($fields !== []) {
            return self::failure(400, ErrorCodeRegistry::VALIDATION_FAILED, ErrorText::forCode(ErrorCodeRegistry::VALIDATION_FAILED), $fields, $requestId);
        }
        try {
            $record = $uploads->upload(
                $stream,
                $contentLength,
                $originalName,
                $visibility ?? FileVisibility::Private,
                $usage,
                $actor->userId,
                $idempotencyKey,
                $actor->requireOrgId(),
            );

            return self::success($record->toApi(), $requestId);
        } catch (IdempotentReplay $replay) {
            return self::success($replay->response, $requestId);
        } catch (FileException $error) {
            return self::failure($error->status, $error->errorCode, self::resolveFileMessage($error), $error->fields, $requestId);
        }
    }

    /**
     * GET /files
     *
     * @param array<array-key, mixed> $query
     * @return array{status: int, body: array<string, mixed>}
     */
    public static function index(FileService $files, ?FileActor $actor, array $query, string $requestId): array
    {
        if ($actor === null) {
            return self::failure(401, ErrorCodeRegistry::UNAUTHENTICATED, ErrorText::forCode(ErrorCodeRegistry::UNAUTHENTICATED), [], $requestId);
        }
        if (!$actor->can(self::PERMISSION_INDEX)) {
            return self::failure(403, ErrorCodeRegistry::PERMISSION_DENIED, ErrorText::forCode(ErrorCodeRegistry::PERMISSION_DENIED), [], $requestId);
        }
        $fields = [];
        $fileQuery = self::fileQuery($query, $fields);
        if ($fields !== []) {
            return self::failure(400, ErrorCodeRegistry::VALIDATION_FAILED, ErrorText::forCode(ErrorCodeRegistry::VALIDATION_FAILED), $fields, $requestId);
        }
        try {
            $page = $files->search($fileQuery);

            return self::success([
                'items' => array_map(static fn ($record) => $record->toApi(), $page->items),
                'total' => $page->total,
                'page' => $page->page,
                'page_size' => $page->pageSize,
            ], $requestId);
        } catch (FileException $error) {
            return self::failure($error->status, $error->errorCode, self::resolveFileMessage($error), $error->fields, $requestId);
        }
    }

    /**
     * GET /files/{file_id}
     *
     * @return array{status: int, body: array<string, mixed>}
     */
    public static function show(FileService $files, ?FileActor $actor, string $fileId, string $requestId): array
    {
        if ($actor === null) {
            return self::failure(401, ErrorCodeRegistry::UNAUTHENTICATED, ErrorText::forCode(ErrorCodeRegistry::UNAUTHENTICATED), [], $requestId);
        }
        if (!$actor->can(self::PERMISSION_INDEX)) {
            return self::failure(403, ErrorCodeRegistry::PERMISSION_DENIED, ErrorText::forCode(ErrorCodeRegistry::PERMISSION_DENIED), [], $requestId);
        }
        $id = self::fileId($fileId);
        if ($id === null) {
            return self::failure(400, ErrorCodeRegistry::VALIDATION_FAILED, ErrorText::forCode(ErrorCodeRegistry::VALIDATION_FAILED), ['file_id' => [ErrorText::detail('file_id_invalid')]], $requestId);
        }
        try {
            return self::success($files->findForManagement($id)->toApi(), $requestId);
        } catch (FileException $error) {
            return self::failure($error->status, $error->errorCode, self::resolveFileMessage($error), $error->fields, $requestId);
        }
    }

    /**
     * DELETE /files/{file_id}
     *
     * @return array{status: int, body: array<string, mixed>}
     */
    public static function destroy(FileService $files, ?FileActor $actor, string $fileId, ?string $idempotencyKey, string $requestId): array
    {
        if ($actor === null) {
            return self::failure(401, ErrorCodeRegistry::UNAUTHENTICATED, ErrorText::forCode(ErrorCodeRegistry::UNAUTHENTICATED), [], $requestId);
        }
        if (!$actor->can(self::PERMISSION_DELETE)) {
            return self::failure(403, ErrorCodeRegistry::PERMISSION_DENIED, ErrorText::forCode(ErrorCodeRegistry::PERMISSION_DENIED), [], $requestId);
        }
        $fields = [];
        $keyError = self::idempotencyKeyError($idempotencyKey);
        if ($keyError !== null) {
            $fields['idempotency_key'] = [$keyError];
        }
        $id = self::fileId($fileId);
        if ($id === null) {
            $fields['file_id'] = [ErrorText::detail('file_id_invalid')];
            return self::failure(400, ErrorCodeRegistry::VALIDATION_FAILED, ErrorText::forCode(ErrorCodeRegistry::VALIDATION_FAILED), $fields, $requestId);
        }
        if ($fields !== []) {
            return self::failure(400, ErrorCodeRegistry::VALIDATION_FAILED, ErrorText::forCode(ErrorCodeRegistry::VALIDATION_FAILED), $fields, $requestId);
        }
        try {
            $files->remove($id, $actor->userId, $idempotencyKey);

            return self::success(new \stdClass(), $requestId);
        } catch (IdempotentReplay $replay) {
            return self::success($replay->response, $requestId);
        } catch (FileException $error) {
            return self::failure($error->status, $error->errorCode, self::resolveFileMessage($error), $error->fields, $requestId);
        }
    }

    /**
     * GET /files/{file_id}/download
     *
     * @return array{status: int, body?: array<string, mixed>, file?: array{stream: resource, name: string, media_type: string}}
     */
    public static function download(FileService $files, UsageAccess $access, ?FileActor $actor, string $fileId, string $requestId): array
    {
        if ($actor === null) {
            return self::failure(401, ErrorCodeRegistry::UNAUTHENTICATED, ErrorText::forCode(ErrorCodeRegistry::UNAUTHENTICATED), [], $requestId);
        }
        $id = self::fileId($fileId);
        if ($id === null) {
            return self::failure(400, ErrorCodeRegistry::VALIDATION_FAILED, ErrorText::forCode(ErrorCodeRegistry::VALIDATION_FAILED), ['file_id' => [ErrorText::detail('file_id_invalid')]], $requestId);
        }
        try {
            // 下载分流：只服务 purpose=attachment，export/package/plugin 按 FILE_NOT_FOUND
            $record = $files->findForManagement($id);
            $files->assertDownloadable($record, $actor, $access);
            $stream = $files->downloadStream($record, $actor->requireOrgId());

            return [
                'status' => 200,
                'file' => [
                    'stream' => $stream,
                    'name' => $record->originalName,
                    'media_type' => $record->mediaType,
                ],
            ];
        } catch (FileException $error) {
            return self::failure($error->status, $error->errorCode, self::resolveFileMessage($error), $error->fields, $requestId);
        }
    }

    /**
     * POST /files/{file_id}/temporary-url：生成 5 分钟有效的签名下载地址。
     *
     * @return array{status: int, body: array<string, mixed>}
     */
    public static function temporaryUrl(FileService $files, UsageAccess $access, ?FileActor $actor, string $fileId, string $requestId): array
    {
        if ($actor === null) {
            return self::failure(401, ErrorCodeRegistry::UNAUTHENTICATED, ErrorText::forCode(ErrorCodeRegistry::UNAUTHENTICATED), [], $requestId);
        }
        $id = self::fileId($fileId);
        if ($id === null) {
            return self::failure(400, ErrorCodeRegistry::VALIDATION_FAILED, ErrorText::forCode(ErrorCodeRegistry::VALIDATION_FAILED), ['file_id' => [ErrorText::detail('file_id_invalid')]], $requestId);
        }
        try {
            $record = $files->findForManagement($id);
            $files->assertDownloadable($record, $actor, $access);
            $expiresAt = new \DateTimeImmutable('+300 seconds', new \DateTimeZone('UTC'));

            return self::success([
                'url' => $files->temporaryUrl($record, $expiresAt, $actor->requireOrgId()),
                'expires_at' => $expiresAt->format('Y-m-d\TH:i:sP'),
            ], $requestId);
        } catch (FileException $error) {
            return self::failure($error->status, $error->errorCode, $error->getMessage(), $error->fields, $requestId);
        }
    }

    /**
     * POST /files/cleanup → TaskAccepted{task_id,state:queued}
     *
     * @return array{status: int, body: array<string, mixed>}
     */
    public static function cleanup(FileService $files, ?FileActor $actor, ?string $idempotencyKey, string $requestId): array
    {
        if ($actor === null) {
            return self::failure(401, ErrorCodeRegistry::UNAUTHENTICATED, ErrorText::forCode(ErrorCodeRegistry::UNAUTHENTICATED), [], $requestId);
        }
        if (!$actor->can(self::PERMISSION_CLEANUP)) {
            return self::failure(403, ErrorCodeRegistry::PERMISSION_DENIED, ErrorText::forCode(ErrorCodeRegistry::PERMISSION_DENIED), [], $requestId);
        }
        $fields = [];
        $keyError = self::idempotencyKeyError($idempotencyKey);
        if ($keyError !== null) {
            $fields['idempotency_key'] = [$keyError];
        }
        if ($fields !== []) {
            return self::failure(400, ErrorCodeRegistry::VALIDATION_FAILED, ErrorText::forCode(ErrorCodeRegistry::VALIDATION_FAILED), $fields, $requestId);
        }
        try {
            return self::success($files->cleanup($actor->userId, $idempotencyKey), $requestId);
        } catch (FileException $error) {
            return self::failure($error->status, $error->errorCode, self::resolveFileMessage($error), $error->fields, $requestId);
        }
    }

    /**
     * @param array<string, list<string>> $fields 出参：收集字段级错误
     */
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
        $fields['visibility'] = [ErrorText::detail('file_visibility_invalid')];

        return null;
    }

    /**
     * @param array<string, list<string>> $fields
     */
    private static function usage(mixed $value, array &$fields): ?UsageDraft
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (!is_string($value)) {
            $fields['usage'] = [ErrorText::detail('file_usage_invalid')];

            return null;
        }
        try {
            return UsageDraft::parse($value);
        } catch (FileException) {
            $fields['usage'] = [ErrorText::detail('file_usage_invalid')];

            return null;
        }
    }

    /**
     * @param array<array-key, mixed> $query
     * @param array<string, list<string>> $fields
     */
    private static function fileQuery(array $query, array &$fields): FileQuery
    {
        $keyword = self::stringParam($query, 'keyword');
        if ($keyword !== null && mb_strlen($keyword) > 100) {
            $fields['keyword'] = [ErrorText::detail('keyword_too_long')];
        }
        $kind = null;
        $kindParam = self::stringParam($query, 'kind');
        if ($kindParam !== null) {
            $kind = FileKind::tryFrom($kindParam);
            if ($kind === null) {
                $fields['kind'] = [ErrorText::detail('file_kind_invalid')];
            }
        }
        $usageState = null;
        $stateParam = self::stringParam($query, 'usage_state');
        if ($stateParam !== null) {
            $usageState = FileUsageState::tryFrom($stateParam);
            if ($usageState === null) {
                $fields['usage_state'] = [ErrorText::detail('usage_state_invalid')];
            }
        }
        $uploaderId = self::intParam($query, 'uploader_id', null, 1, PHP_INT_MAX, 'uploader_id', $fields);
        $from = self::timeParam($query, 'create_time_from', $fields);
        $to = self::timeParam($query, 'create_time_to', $fields);
        $page = self::intParam($query, 'page', 1, 1, 1000000, 'page', $fields) ?? 1;
        $pageSize = self::intParam($query, 'page_size', 20, 1, 100, 'page_size', $fields) ?? 20;

        return new FileQuery(
            keyword: $keyword,
            kind: $kind,
            usageState: $usageState,
            uploaderId: $uploaderId,
            createTimeFrom: $from,
            createTimeTo: $to,
            page: $page,
            pageSize: $pageSize,
        );
    }

    private static function fileId(string $fileId): ?int
    {
        if (preg_match(self::FILE_ID_PATTERN, $fileId) !== 1) {
            return null;
        }
        $id = (int) $fileId;

        return $id > 0 ? $id : null;
    }

    private static function idempotencyKeyError(?string $key): ?string
    {
        if ($key === null) {
            return null;
        }
        if (preg_match(self::IDEMPOTENCY_PATTERN, $key) !== 1) {
            return ErrorText::detail('idempotency_key_invalid');
        }

        return null;
    }

    /**
     * @param array<array-key, mixed> $query
     */
    private static function stringParam(array $query, string $key): ?string
    {
        $value = $query[$key] ?? null;
        if (!is_string($value) || trim($value) === '') {
            return null;
        }

        return trim($value);
    }

    /**
     * @param array<array-key, mixed> $query
     * @param array<string, list<string>> $fields
     */
    private static function intParam(
        array $query,
        string $key,
        ?int $default,
        int $min,
        int $max,
        string $field,
        array &$fields,
    ): ?int {
        $value = $query[$key] ?? null;
        if ($value === null || $value === '') {
            return $default;
        }
        if (!is_string($value) && !is_int($value)) {
            $fields[$field] = [ErrorText::detail('integer_invalid')];

            return $default;
        }
        if (!preg_match('/^-?\d+$/', (string) $value)) {
            $fields[$field] = [ErrorText::detail('integer_invalid')];

            return $default;
        }
        $number = (int) $value;
        if ($number < $min || $number > $max) {
            $fields[$field] = [ErrorText::detail('integer_range_invalid')];

            return $default;
        }

        return $number;
    }

    /**
     * @param array<array-key, mixed> $query
     * @param array<string, list<string>> $fields
     */
    private static function timeParam(array $query, string $key, array &$fields): ?\DateTimeImmutable
    {
        $value = $query[$key] ?? null;
        if (!is_string($value) || trim($value) === '') {
            return null;
        }
        $value = trim($value);
        if (preg_match('/\A\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}(:\d{2})?(\.\d+)?(Z|[+-]\d{2}:?\d{2})?\z/', $value) !== 1) {
            $fields[$key] = [ErrorText::detail('time_format_invalid')];

            return null;
        }
        try {
            return new \DateTimeImmutable($value);
        } catch (\Exception) {
            $fields[$key] = [ErrorText::detail('time_format_invalid')];

            return null;
        }
    }

    /** 领域异常不带默认文案时，在响应装配层按错误码解析。 */
    private static function resolveFileMessage(FileException $error): string
    {
        if ($error->errorCode === ErrorCodeRegistry::INTERNAL_ERROR || $error->getMessage() === '') {
            return ErrorText::forCode($error->errorCode);
        }

        return $error->getMessage();
    }

    /**
     * data 为契约 JSON 值：对象、数组、标量或 null（幂等重放快照原样返回）。
     *
     * @return array{status: int, body: array<string, mixed>}
     */
    private static function success(mixed $data, string $requestId): array
    {
        // 成功信封统一走 ApiOutcome 单点（code=OK + message）
        return ApiOutcome::ok($data, $requestId);
    }

    /**
     * @param array<string, list<string>> $fields
     * @return array{status: int, body: array<string, mixed>}
     */
    private static function failure(int $status, string $code, string $message, array $fields, string $requestId): array
    {
        FileException::assertCode($code);

        return [
            'status' => $status,
            'body' => [
                'code' => $code,
                'message' => $message,
                'fields' => $fields === [] ? new \stdClass() : $fields,
                'request_id' => $requestId,
            ],
        ];
    }
}
