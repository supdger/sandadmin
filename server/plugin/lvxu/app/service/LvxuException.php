<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace plugin\lvxu\app\service;

/** 律序接口业务错误；fields 按统一信封交给前端逐项提示。 */
final class LvxuException extends \RuntimeException
{
    /** @param array<string, list<string>> $fields */
    public function __construct(
        public readonly int $status,
        public readonly string $errorCode,
        string $message,
        public readonly array $fields = [],
    ) {
        parent::__construct($message);
    }

    /** @param array<string, list<string>> $fields */
    public static function invalid(array $fields): self
    {
        return new self(422, 'VALIDATION_FAILED', '请求内容有误，请按提示修改', $fields);
    }

    public static function denied(): self
    {
        return new self(403, 'PERMISSION_DENIED', '你没有权限做这个操作');
    }

    public static function unauthenticated(): self
    {
        return new self(401, 'UNAUTHENTICATED', '请先登录');
    }

    public static function notFound(string $message = '要找的内容不存在或已被删除'): self
    {
        return new self(404, 'NOT_FOUND', $message);
    }
}
