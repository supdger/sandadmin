<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace app\controller;

use Sandadmin\Application\Error\ErrorText;
use Sandadmin\Application\File\Chunk\ChunkUploadHttp;
use Sandadmin\Application\File\FileHttp;
use Sandadmin\Application\File\FileObjectHttp;
use Sandadmin\Application\File\FileRuntime;
use Sandadmin\Application\File\StorageConfig;
use Sandadmin\Contract\Generated\ErrorCodeRegistry;
use Sandadmin\Domain\File\FileException;
use Sandadmin\Domain\File\ObjectKey;
use Sandadmin\Domain\Tenancy\DatabaseOrgContext;
use Sandadmin\Domain\Tenancy\ShardResolverInterface;
use Sandadmin\Domain\Tenancy\SingleRequestContext;
use Sandadmin\Http\OrgContextStore;
use support\Request;
use support\Response;
use Webman\Http\UploadFile;

/**
 * /api/admin/v1/files 契约端点。文件身份由 FileActorProvider 按真实会话解析；
 * request_id 暂由控制器生成，统一请求上下文合入后改从上下文取。
 */
final class FileController
{
    private const REQUEST_ID_PATTERN = '/^[A-Za-z0-9_-]{8,128}$/';

    public function store(Request $request): Response
    {
        $requestId = $this->requestId($request);
        try {
            $runtime = $this->runtime();
            if ($runtime === null) {
                return $this->failure(500, ErrorCodeRegistry::INTERNAL_ERROR, ErrorText::forCode(ErrorCodeRegistry::INTERNAL_ERROR), [], $requestId);
            }
            $upload = $request->file('file');
            if (is_array($upload)) {
                return $this->failure(400, ErrorCodeRegistry::VALIDATION_FAILED, '请求内容有误，请按提示修改', ['file' => ['一次只能上传一个文件']], $requestId);
            }
            if (!$upload instanceof UploadFile) {
                return $this->failure(400, ErrorCodeRegistry::VALIDATION_FAILED, '请求内容有误，请按提示修改', ['file' => ['请使用 file 字段上传文件']], $requestId);
            }
            if (!$upload->isValid()) {
                return $this->failure(400, ErrorCodeRegistry::VALIDATION_FAILED, '请求内容有误，请按提示修改', ['file' => ['上传未完成']], $requestId);
            }
            $stream = fopen($upload->getPathname(), 'rb');
            if ($stream === false) {
                return $this->failure(400, ErrorCodeRegistry::VALIDATION_FAILED, '请求内容有误，请按提示修改', ['file' => ['无法读取上传文件']], $requestId);
            }
            try {
                $size = $upload->getSize();
                $name = $upload->getUploadName();
                $outcome = FileHttp::upload(
                    $runtime->uploads,
                    $runtime->actors->actor($request),
                    $stream,
                    is_int($size) ? $size : null,
                    is_string($name) && $name !== '' ? $name : 'file',
                    $request->post('visibility'),
                    $request->post('usage'),
                    $this->idempotencyKey($request),
                    $requestId,
                );

                return $this->respond($outcome, $requestId);
            } finally {
                fclose($stream);
            }
        } catch (FileException $error) {
            return $this->failure($error->status, $error->errorCode, $error->getMessage(), $error->fields, $requestId);
        } catch (\Throwable $error) {
            return $this->unexpected($error, $requestId);
        }
    }

    public function index(Request $request): Response
    {
        $requestId = $this->requestId($request);
        try {
            $runtime = $this->runtime();
            if ($runtime === null) {
                return $this->failure(500, ErrorCodeRegistry::INTERNAL_ERROR, ErrorText::forCode(ErrorCodeRegistry::INTERNAL_ERROR), [], $requestId);
            }
            $query = $request->get();

            return $this->respondJson(
                FileHttp::index($runtime->files, $runtime->actors->actor($request), is_array($query) ? $query : [], $requestId),
                $requestId,
            );
        } catch (\Throwable $error) {
            return $this->unexpected($error, $requestId);
        }
    }

    public function show(Request $request, string $file_id): Response
    {
        $requestId = $this->requestId($request);
        try {
            $runtime = $this->runtime();
            if ($runtime === null) {
                return $this->failure(500, ErrorCodeRegistry::INTERNAL_ERROR, ErrorText::forCode(ErrorCodeRegistry::INTERNAL_ERROR), [], $requestId);
            }

            return $this->respondJson(
                FileHttp::show($runtime->files, $runtime->actors->actor($request), $file_id, $requestId),
                $requestId,
            );
        } catch (\Throwable $error) {
            return $this->unexpected($error, $requestId);
        }
    }

    public function destroy(Request $request, string $file_id): Response
    {
        $requestId = $this->requestId($request);
        try {
            $runtime = $this->runtime();
            if ($runtime === null) {
                return $this->failure(500, ErrorCodeRegistry::INTERNAL_ERROR, ErrorText::forCode(ErrorCodeRegistry::INTERNAL_ERROR), [], $requestId);
            }

            return $this->respondJson(
                FileHttp::destroy($runtime->files, $runtime->actors->actor($request), $file_id, $this->idempotencyKey($request), $requestId),
                $requestId,
            );
        } catch (\Throwable $error) {
            return $this->unexpected($error, $requestId);
        }
    }

    public function download(Request $request, string $file_id): Response
    {
        $requestId = $this->requestId($request);
        try {
            $runtime = $this->runtime();
            if ($runtime === null) {
                return $this->failure(500, ErrorCodeRegistry::INTERNAL_ERROR, ErrorText::forCode(ErrorCodeRegistry::INTERNAL_ERROR), [], $requestId);
            }
            $outcome = FileHttp::download(
                $runtime->files,
                $runtime->usageAccess,
                $runtime->actors->actor($request),
                $file_id,
                $requestId,
            );
            $file = $outcome['file'] ?? null;
            if (is_array($file)) {
                return $this->respondFile($file, $requestId);
            }

            return $this->respondJson($outcome, $requestId);
        } catch (\Throwable $error) {
            return $this->unexpected($error, $requestId);
        }
    }

    public function temporaryUrl(Request $request, string $file_id): Response
    {
        $requestId = $this->requestId($request);
        try {
            $runtime = $this->runtime();
            if ($runtime === null) {
                return $this->failure(500, ErrorCodeRegistry::INTERNAL_ERROR, ErrorText::forCode(ErrorCodeRegistry::INTERNAL_ERROR), [], $requestId);
            }

            return $this->respondJson(
                FileHttp::temporaryUrl(
                    $runtime->files,
                    $runtime->usageAccess,
                    $runtime->actors->actor($request),
                    $file_id,
                    $requestId,
                ),
                $requestId,
            );
        } catch (\Throwable $error) {
            return $this->unexpected($error, $requestId);
        }
    }

    public function downloadObject(Request $request): Response
    {
        $requestId = $this->requestId($request);
        $orgContexts = new OrgContextStore();
        $temporaryOrg = null;
        if (!$orgContexts->has()) {
            // 免登录签名链接不经过组织中间件；对象键内嵌的组织号是签名的一部分，
            // 这里只用它打开同组织存储，后面的 HMAC 校验仍决定链接是否有效。
            $key = $request->get('key');
            if (is_string($key) && $key !== '') {
                try {
                    $orgId = ObjectKey::parse($key)->orgId;
                    $requestedOrg = $request->header('x-org-id');
                    if (is_string($requestedOrg) && trim($requestedOrg) !== '') {
                        $requestedOrg = trim($requestedOrg);
                        if (preg_match('/\A[1-9][0-9]{0,18}\z/', $requestedOrg) !== 1 || (int) $requestedOrg !== $orgId) {
                            return $this->failure(403, ErrorCodeRegistry::PERMISSION_DENIED, ErrorText::detail('download_link_expired_or_signature_invalid'), [], $requestId);
                        }
                    }
                    $orgKey = $orgId === 1 ? ShardResolverInterface::DEFAULT_SHARD_KEY : 'org_' . $orgId;
                    $temporaryOrg = new SingleRequestContext(new DatabaseOrgContext($orgId, $orgKey), $requestId);
                    $orgContexts->set($temporaryOrg);
                } catch (\InvalidArgumentException) {
                    $temporaryOrg = null;
                }
            }
        }
        try {
            $runtime = $this->runtime();
            if ($runtime === null) {
                return $this->failure(500, ErrorCodeRegistry::INTERNAL_ERROR, ErrorText::forCode(ErrorCodeRegistry::INTERNAL_ERROR), [], $requestId);
            }
            $orgId = $runtime->orgs->orgId($request);
            if ($orgId === null) {
                return $this->failure(403, ErrorCodeRegistry::PERMISSION_DENIED, ErrorText::forCode(ErrorCodeRegistry::PERMISSION_DENIED), [], $requestId);
            }
            $query = $request->get();
            $outcome = FileObjectHttp::download(
                $runtime->objects,
                $runtime->urlSigner,
                $runtime->files,
                $orgId,
                is_array($query) ? $query : [],
                $requestId,
            );
            $file = $outcome['file'] ?? null;
            if (is_array($file)) {
                return $this->respondFile($file, $requestId);
            }

            return $this->respondJson($outcome, $requestId);
        } catch (\Throwable $error) {
            return $this->unexpected($error, $requestId);
        } finally {
            if ($temporaryOrg instanceof SingleRequestContext) {
                $temporaryOrg->clear();
                $orgContexts->clear();
            }
        }
    }

    public function cleanup(Request $request): Response
    {
        $requestId = $this->requestId($request);
        try {
            $runtime = $this->runtime();
            if ($runtime === null) {
                return $this->failure(500, ErrorCodeRegistry::INTERNAL_ERROR, ErrorText::forCode(ErrorCodeRegistry::INTERNAL_ERROR), [], $requestId);
            }
            $key = $this->idempotencyKey($request);

            return $this->respondJson(
                FileHttp::cleanup(
                    $runtime->files,
                    $runtime->actors->actor($request),
                    $key,
                    $requestId,
                ),
                $requestId,
            );
        } catch (\Throwable $error) {
            return $this->unexpected($error, $requestId);
        }
    }

    public function storeUploadSession(Request $request): Response
    {
        $requestId = $this->requestId($request);
        try {
            $runtime = $this->runtime();
            if ($runtime === null) {
                return $this->failure(500, ErrorCodeRegistry::INTERNAL_ERROR, ErrorText::forCode(ErrorCodeRegistry::INTERNAL_ERROR), [], $requestId);
            }

            return $this->respondJson(
                ChunkUploadHttp::begin(
                    $runtime->chunks,
                    $runtime->actors->actor($request),
                    $this->jsonBody($request),
                    $requestId,
                ),
                $requestId,
            );
        } catch (\Throwable $error) {
            return $this->unexpected($error, $requestId);
        }
    }

    public function showUploadSession(Request $request, string $upload_session_id): Response
    {
        $requestId = $this->requestId($request);
        try {
            $runtime = $this->runtime();
            if ($runtime === null) {
                return $this->failure(500, ErrorCodeRegistry::INTERNAL_ERROR, ErrorText::forCode(ErrorCodeRegistry::INTERNAL_ERROR), [], $requestId);
            }

            return $this->respondJson(
                ChunkUploadHttp::show($runtime->chunks, $runtime->actors->actor($request), $upload_session_id, $requestId),
                $requestId,
            );
        } catch (\Throwable $error) {
            return $this->unexpected($error, $requestId);
        }
    }

    public function writeUploadChunk(Request $request, string $upload_session_id, string $chunk_index): Response
    {
        $requestId = $this->requestId($request);
        try {
            $runtime = $this->runtime();
            if ($runtime === null) {
                return $this->failure(500, ErrorCodeRegistry::INTERNAL_ERROR, ErrorText::forCode(ErrorCodeRegistry::INTERNAL_ERROR), [], $requestId);
            }
            $stream = fopen('php://temp/maxmemory:1048576', 'wb+');
            if ($stream === false) {
                return $this->failure(500, ErrorCodeRegistry::INTERNAL_ERROR, ErrorText::forCode(ErrorCodeRegistry::INTERNAL_ERROR), [], $requestId);
            }
            try {
                $this->writeAll($stream, $request->rawBody());
                if (!rewind($stream)) {
                    return $this->failure(500, ErrorCodeRegistry::INTERNAL_ERROR, ErrorText::forCode(ErrorCodeRegistry::INTERNAL_ERROR), [], $requestId);
                }
                $sha256 = $request->header('x-chunk-sha256');

                return $this->respondJson(
                    ChunkUploadHttp::writeChunk(
                        $runtime->chunks,
                        $runtime->actors->actor($request),
                        $upload_session_id,
                        $chunk_index,
                        $stream,
                        is_string($sha256) && $sha256 !== '' ? strtolower(trim($sha256)) : null,
                        $requestId,
                    ),
                    $requestId,
                );
            } finally {
                fclose($stream);
            }
        } catch (\Throwable $error) {
            return $this->unexpected($error, $requestId);
        }
    }

    public function completeUploadSession(Request $request, string $upload_session_id): Response
    {
        $requestId = $this->requestId($request);
        try {
            $runtime = $this->runtime();
            if ($runtime === null) {
                return $this->failure(500, ErrorCodeRegistry::INTERNAL_ERROR, ErrorText::forCode(ErrorCodeRegistry::INTERNAL_ERROR), [], $requestId);
            }

            return $this->respondJson(
                ChunkUploadHttp::complete($runtime->chunks, $runtime->actors->actor($request), $upload_session_id, $requestId),
                $requestId,
            );
        } catch (\Throwable $error) {
            return $this->unexpected($error, $requestId);
        }
    }

    public function abortUploadSession(Request $request, string $upload_session_id): Response
    {
        $requestId = $this->requestId($request);
        try {
            $runtime = $this->runtime();
            if ($runtime === null) {
                return $this->failure(500, ErrorCodeRegistry::INTERNAL_ERROR, ErrorText::forCode(ErrorCodeRegistry::INTERNAL_ERROR), [], $requestId);
            }

            return $this->respondJson(
                ChunkUploadHttp::abort($runtime->chunks, $runtime->actors->actor($request), $upload_session_id, $requestId),
                $requestId,
            );
        } catch (\Throwable $error) {
            return $this->unexpected($error, $requestId);
        }
    }

    /** @return array<array-key, mixed> */
    private function jsonBody(Request $request): array
    {
        $raw = $request->rawBody();
        if (trim($raw) === '') {
            return [];
        }
        $decoded = json_decode($raw, true);

        return is_array($decoded) ? $decoded : [];
    }

    private function idempotencyKey(Request $request): ?string
    {
        $key = $request->header('idempotency-key');

        return is_string($key) && $key !== '' ? $key : null;
    }

    private function runtime(): ?FileRuntime
    {
        try {
            return FileRuntime::fromWebman();
        } catch (\Throwable $error) {
            error_log('file 运行时初始化失败 ' . $error::class . ': ' . $error->getMessage());

            return null;
        }
    }

    /**
     * X-Request-Id：沿用合法请求头，否则生成；与错误/成功信封内
     * request_id 保持一致，B2 合入后由统一中间件接管。
     */
    private function requestId(Request $request): string
    {
        $incoming = $request->header('x-request-id');
        if (is_string($incoming) && preg_match(self::REQUEST_ID_PATTERN, $incoming) === 1) {
            return $incoming;
        }

        return bin2hex(random_bytes(16));
    }

    /**
     * @param array{status: int, body?: array<string, mixed>, file?: array{stream: resource, name: string, media_type: string}} $outcome
     */
    private function respondJson(array $outcome, string $requestId): Response
    {
        $body = $outcome['body'] ?? null;
        if (!is_array($body)) {
            return $this->failure(500, ErrorCodeRegistry::INTERNAL_ERROR, ErrorText::forCode(ErrorCodeRegistry::INTERNAL_ERROR), [], $requestId);
        }

        return new Response(
            $outcome['status'],
            ['Content-Type' => 'application/json; charset=utf-8', 'X-Request-Id' => $requestId],
            (string) json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
        );
    }

    /**
     * @param array{status: int, body?: array<string, mixed>, file?: array{stream: resource, name: string, media_type: string}} $outcome
     */
    private function respond(array $outcome, string $requestId): Response
    {
        $file = $outcome['file'] ?? null;
        if (is_array($file)) {
            return $this->respondFile($file, $requestId);
        }

        return $this->respondJson($outcome, $requestId);
    }

    /**
     * @param array{stream: resource, name: string, media_type: string} $file
     */
    private function respondFile(array $file, string $requestId): Response
    {
        $name = $file['name'];
        $mediaType = preg_match(StorageConfig::MIME_PATTERN, $file['media_type']) === 1
            ? $file['media_type']
            : 'application/octet-stream';
        try {
            $body = stream_get_contents($file['stream']);
        } finally {
            fclose($file['stream']);
        }
        if (!is_string($body)) {
            return $this->failure(500, ErrorCodeRegistry::INTERNAL_ERROR, ErrorText::forCode(ErrorCodeRegistry::INTERNAL_ERROR), [], $requestId);
        }

        return new Response(200, [
            'Content-Type' => $mediaType,
            'Content-Disposition' => 'attachment; filename="' . $this->asciiName($name) . '"; filename*=UTF-8\'\'' . rawurlencode($name),
            'X-Request-Id' => $requestId,
        ], $body);
    }

    /**
     * fwrite 允许短写；请求体进临时流必须完整，不能让分片少了尾部字节。
     *
     * @param resource $stream
     */
    private function writeAll(mixed $stream, string $bytes): void
    {
        $offset = 0;
        $length = strlen($bytes);
        while ($offset < $length) {
            $written = fwrite($stream, substr($bytes, $offset));
            if ($written === false || $written === 0) {
                throw new \RuntimeException(ErrorText::detail('chunk_temp_stream_write_failed'));
            }
            $offset += $written;
        }
    }

    private function asciiName(string $name): string
    {
        $ascii = preg_replace('/[^A-Za-z0-9._-]+/', '_', $name);
        $ascii = is_string($ascii) && $ascii !== '' ? $ascii : 'file';

        return substr($ascii, 0, 100);
    }

    /**
     * @param array<string, list<string>> $fields
     */
    private function failure(int $status, string $code, string $message, array $fields, string $requestId): Response
    {
        return $this->respondJson([
            'status' => $status,
            'body' => [
                'code' => $code,
                'message' => $message,
                'fields' => $fields === [] ? new \stdClass() : $fields,
                'request_id' => $requestId,
            ],
        ], $requestId);
    }

    private function unexpected(\Throwable $error, string $requestId): Response
    {
        error_log('FileController 异常 ' . $error::class . ': ' . $error->getMessage());

        return $this->failure(500, ErrorCodeRegistry::INTERNAL_ERROR, ErrorText::forCode(ErrorCodeRegistry::INTERNAL_ERROR), [], $requestId);
    }
}
