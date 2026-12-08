<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Application\File;

use Sandadmin\Contract\Generated\ErrorCodeRegistry;
use Sandadmin\Domain\File\FileException;
use Sandadmin\Domain\File\ObjectKey;
use Sandadmin\Domain\File\SecureObjectStorage;
use Sandadmin\Http\ApiOutcome;
use Sandadmin\Infra\File\LocalFileStorage;
use Sandadmin\Infra\File\TemporaryUrlSigner;

/**
 * 本机签名对象下载组装层。签名本身是限时能力凭证；
 * 校验通过后仍回查文件元数据，软删文件不能继续下载。
 */
final class FileObjectHttp
{
    /**
     * @param array<array-key, mixed> $query
     * @return array{status: int, body?: array<string, mixed>, file?: array{stream: resource, name: string, media_type: string}}
     */
    public static function download(
        SecureObjectStorage $storage,
        ?TemporaryUrlSigner $signer,
        FileService $files,
        int $trustedOrgId,
        array $query,
        string $requestId,
    ): array {
        if ($signer === null || !$storage instanceof LocalFileStorage) {
            return self::failure(500, ErrorCodeRegistry::INTERNAL_ERROR, '系统出了点问题，请稍后再试', [], $requestId);
        }
        $fields = [];
        $key = self::stringParam($query, 'key');
        $objectKey = null;
        if ($key === null) {
            $fields['key'] = ['对象键不正确'];
        } else {
            try {
                $objectKey = ObjectKey::parse($key);
            } catch (\InvalidArgumentException) {
                $fields['key'] = ['对象键不正确'];
            }
        }
        $expiresRaw = self::stringParam($query, 'expires');
        $expires = $expiresRaw !== null && preg_match('/\A\d{1,18}\z/', $expiresRaw) === 1 ? (int) $expiresRaw : 0;
        if ($expires < 1) {
            $fields['expires'] = ['过期时间不正确'];
        }
        $signature = self::stringParam($query, 'signature');
        if ($signature === null) {
            $fields['signature'] = ['签名不正确'];

            return self::failure(400, ErrorCodeRegistry::VALIDATION_FAILED, '请求内容有误，请按提示修改', $fields, $requestId);
        }
        if (preg_match('/\A[A-Za-z0-9_-]{43}\z/', $signature) !== 1) {
            $fields['signature'] = ['签名不正确'];
        }
        if ($fields !== []) {
            return self::failure(400, ErrorCodeRegistry::VALIDATION_FAILED, '请求内容有误，请按提示修改', $fields, $requestId);
        }
        if (!$objectKey->belongsTo($trustedOrgId)) {
            return self::failure(403, ErrorCodeRegistry::PERMISSION_DENIED, '下载链接已过期或签名无效', [], $requestId);
        }
        if (!$signer->verify($key, $expires, $signature, new \DateTimeImmutable('now', new \DateTimeZone('UTC')))) {
            return self::failure(403, ErrorCodeRegistry::PERMISSION_DENIED, '下载链接已过期或签名无效', [], $requestId);
        }
        try {
            $record = $files->findByStorageKey($key);
            $stream = $storage->read($key);

            return [
                'status' => 200,
                'file' => [
                    'stream' => $stream,
                    'name' => $record->originalName,
                    'media_type' => $record->mediaType,
                ],
            ];
        } catch (FileException $error) {
            return self::failure($error->status, $error->errorCode, $error->getMessage(), $error->fields, $requestId);
        }
    }

    /** @param array<array-key, mixed> $query */
    private static function stringParam(array $query, string $name): ?string
    {
        $value = $query[$name] ?? null;

        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * @param array<string, list<string>> $fields
     * @return array{status: int, body: array<string, mixed>}
     */
    private static function failure(int $status, string $code, string $message, array $fields, string $requestId): array
    {
        return ApiOutcome::fail($status, $code, $message, $fields, $requestId);
    }
}
