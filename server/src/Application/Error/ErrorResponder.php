<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Application\Error;

use Sandadmin\Contract\Generated\ErrorCodeRegistry;
use Sandadmin\Domain\Error\ErrorLogger;
use Sandadmin\Domain\Exception\DomainException;
use Sandadmin\Domain\Plugin\InvalidExtensionException;
use Sandadmin\Infra\Db\DatabaseFailure;
use Sandadmin\Infra\Db\Exception\InvalidQueryException;

/** 把异常映射为契约错误体。未知异常不把内部信息返回给调用方。 */
final class ErrorResponder
{
    public function __construct(private readonly ErrorLogger $logger)
    {
    }

    public function respond(\Throwable $error, string $requestId): ErrorBody
    {
        if ($requestId === '') {
            throw new \InvalidArgumentException('request_id 不能为空');
        }
        if ($error instanceof DatabaseFailure) {
            $this->logger->unexpected($error, $requestId);
            $message = $error->category === 'WRITE_OUTCOME_UNKNOWN'
                ? '写入结果暂时无法确认，请不要重复提交，稍后用原幂等键查询'
                : '数据库暂时不可用，请稍后再试';

            return new ErrorBody(503, $error->category, $message, [], $requestId);
        }
        if ($error instanceof InvalidQueryException) {
            return new ErrorBody(422, ErrorCodeRegistry::VALIDATION_FAILED, ErrorText::forCode(ErrorCodeRegistry::VALIDATION_FAILED), self::queryFieldMessages($error->fields), $requestId);
        }
        if ($error instanceof InvalidExtensionException && self::isScheduleError($error->fields)) {
            return new ErrorBody(422, ErrorCodeRegistry::TASK_SCHEDULE_INVALID, ErrorText::forCode(ErrorCodeRegistry::TASK_SCHEDULE_INVALID), ['schedule' => [ErrorText::forCode(ErrorCodeRegistry::TASK_SCHEDULE_INVALID)]], $requestId);
        }
        if ($error instanceof DomainException) {
            if ($error->httpStatus() >= 500) {
                $this->logger->unexpected($error, $requestId);
            }

            return new ErrorBody(
                $error->httpStatus(),
                $error->errorCode(),
                self::domainMessage($error),
                self::fieldMessages($error->fields()),
                $requestId,
            );
        }

        $this->logger->unexpected($error, $requestId);

        return new ErrorBody(500, ErrorCodeRegistry::INTERNAL_ERROR, ErrorText::forCode(ErrorCodeRegistry::INTERNAL_ERROR), [], $requestId);
    }

    /** 领域异常把错误码放在 message 时，默认文案在响应装配层按码解析。 */
    private static function domainMessage(DomainException $error): string
    {
        if ($error->getMessage() === $error->errorCode()) {
            return ErrorText::forCode($error->errorCode());
        }

        return $error->getMessage();
    }

    /**
     * 定时任务时间结构（J11）用专用码，不用笼统的 VALIDATION_FAILED。
     *
     * @param array<string, string> $fields
     */
    private static function isScheduleError(array $fields): bool
    {
        foreach (array_keys($fields) as $field) {
            if ($field === 'schedule' || str_starts_with($field, 'schedule.')) {
                return true;
            }
        }

        return false;
    }

    /**
     * 异常内字段错误是「字段 → 单条文案」；契约要求「字段 → 文案列表」。
     *
     * @param array<string, string> $fields
     * @return array<string, list<string>>
     */
    private static function fieldMessages(array $fields): array
    {
        $messages = [];
        foreach ($fields as $field => $message) {
            $messages[$field] = [$message];
        }

        return $messages;
    }

    /**
     * @param array<string, string> $fields 查询层机器码字段错误
     * @return array<string, list<string>>
     */
    private static function queryFieldMessages(array $fields): array
    {
        $normalized = [];
        foreach ($fields as $field => $raw) {
            $normalized[$field] = [self::queryFieldMessage($raw)];
        }

        return $normalized;
    }

    private static function queryFieldMessage(string $raw): string
    {
        if (preg_match('/^min:(\d+)$/', $raw, $matches) === 1) {
            return ErrorText::detail('min_value', ['min' => $matches[1]]);
        }
        if (preg_match('/^between:(\d+),(\d+)$/', $raw, $matches) === 1) {
            return ErrorText::detail('integer_between', ['min' => $matches[1], 'max' => $matches[2]]);
        }
        if (preg_match('/^enum:(.+)$/', $raw, $matches) === 1) {
            return ErrorText::detail('enum_values', ['values' => str_replace(',', ' / ', $matches[1])]);
        }
        return match ($raw) {
            'string' => ErrorText::detail('string_invalid'),
            'integer' => ErrorText::detail('integer_invalid'),
            'datetime' => ErrorText::detail('time_format_invalid'),
            'use_named_params' => ErrorText::detail('dynamic_filter_unsupported'),
            'like_not_allowed' => ErrorText::detail('like_not_allowed'),
            'not_allowed' => ErrorText::detail('query_field_not_allowed'),
            default => ErrorText::detail('field_invalid'),
        };
    }

}
