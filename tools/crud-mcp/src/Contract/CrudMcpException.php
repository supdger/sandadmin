<?php

declare(strict_types=1);

namespace Sandadmin\CrudMcp\Contract;

use RuntimeException;
use Throwable;

/**
 * CRUD MCP 统一受检异常，携带冻结错误码与结构化上下文。
 */
final class CrudMcpException extends RuntimeException
{
    /**
     * @param array<string, mixed> $context
     */
    public function __construct(
        public readonly ErrorCode $errorCode,
        string $message,
        public readonly array $context = [],
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }

    /**
     * @return array{code: string, message: string, context: array<string, mixed>}
     */
    public function toArray(): array
    {
        return [
            'code' => $this->errorCode->value,
            'message' => $this->getMessage(),
            'context' => $this->context,
        ];
    }
}
