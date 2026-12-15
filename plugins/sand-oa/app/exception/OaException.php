<?php

declare(strict_types=1);

namespace plugin\sandoa\app\exception;

/** 插件业务错误：code 对外稳定，fields 交给契约信封。 */
final class OaException extends \RuntimeException
{
    /** @param array<string, list<string>> $fields */
    public function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly int $httpStatus = 422,
        public readonly array $fields = [],
    ) {
        parent::__construct($message);
    }

    /** @param array<string, list<string>> $fields */
    public static function invalid(array $fields, string $message = '请求内容有误，请按提示修改'): self
    {
        return new self('VALIDATION_FAILED', $message, 422, $fields);
    }

    public static function notFound(string $what = '内容'): self
    {
        return new self('NOT_FOUND', $what . '不存在或已被删除', 404);
    }

    public static function permissionDenied(): self
    {
        return new self('PERMISSION_DENIED', '你没有权限做这个操作', 403);
    }

    public static function conflict(string $code, string $message): self
    {
        return new self($code, $message, 409);
    }
}
