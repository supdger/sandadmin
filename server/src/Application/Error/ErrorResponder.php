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
            return new ErrorBody(422, ErrorCodeRegistry::VALIDATION_FAILED, $error->getMessage(), self::fieldMessages($error->fields), $requestId);
        }
        if ($error instanceof InvalidExtensionException && self::isScheduleError($error->fields)) {
            return new ErrorBody(422, ErrorCodeRegistry::TASK_SCHEDULE_INVALID, '执行时间填写不正确', ['schedule' => ['执行时间填写不正确']], $requestId);
        }
        if ($error instanceof DomainException) {
            if ($error->httpStatus() >= 500) {
                $this->logger->unexpected($error, $requestId);
            }

            return new ErrorBody(
                $error->httpStatus(),
                $error->errorCode(),
                $error->getMessage(),
                self::fieldMessages($error->fields()),
                $requestId,
            );
        }

        $this->logger->unexpected($error, $requestId);

        return new ErrorBody(500, ErrorCodeRegistry::INTERNAL_ERROR, '系统出了点问题，请稍后再试', [], $requestId);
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
}
