<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Notification;

use Sandadmin\Application\Error\ErrorText;
use Sandadmin\Contract\Generated\ErrorCodeRegistry;
use Sandadmin\Http\ApiOutcome;
use Sandadmin\Module\Announcement\AnnouncementActor;

/** 消息中心 HTTP 装配。登录即可，不另设权限码。 */
final class NotificationHttp
{
    private const ID_PATTERN = '/^[1-9][0-9]{0,17}$/';

    private const IDEMPOTENCY_PATTERN = '/^[A-Za-z0-9._~-]{8,128}$/';

    /** @return array{status: int, body: array<string, mixed>} */
    public static function unreadCount(NotificationRepository $inbox, ?AnnouncementActor $actor, string $requestId): array
    {
        $actor = self::requireActor($actor);

        return ApiOutcome::ok(
            ['count' => $inbox->countUnread($actor->userId, $actor->deptId, new \DateTimeImmutable())],
            $requestId,
        );
    }

    /**
     * @param array<array-key, mixed> $query
     *
     * @return array{status: int, body: array<string, mixed>}
     */
    public static function index(NotificationRepository $inbox, ?AnnouncementActor $actor, array $query, string $requestId): array
    {
        $actor = self::requireActor($actor);
        $page = self::positiveInt($query['page'] ?? null, 1);
        $unreadOnly = ($query['unread_only'] ?? null) === true
            || ($query['unread_only'] ?? null) === 'true'
            || ($query['unread_only'] ?? null) === '1';
        $pagination = is_string($query['pagination'] ?? null) ? strtolower((string) $query['pagination']) : null;
        if ($pagination === 'cursor') {
            foreach (['page', 'page_size', 'sort'] as $legacyKey) {
                if (array_key_exists($legacyKey, $query)) {
                    return self::failure(422, ErrorCodeRegistry::VALIDATION_FAILED, ErrorText::forCode(ErrorCodeRegistry::VALIDATION_FAILED), [$legacyKey => [ErrorText::detail('cursor_legacy_param')]], $requestId);
                }
            }
            $limitRaw = $query['limit'] ?? 20;
            $limit = filter_var($limitRaw, FILTER_VALIDATE_INT);
            if (!is_int($limit) || $limit < 1 || $limit > 100) {
                return self::failure(422, ErrorCodeRegistry::VALIDATION_FAILED, ErrorText::forCode(ErrorCodeRegistry::VALIDATION_FAILED), ['limit' => [ErrorText::detail('integer_between', ['min' => '1', 'max' => '100'])]], $requestId);
            }
            $cursor = is_string($query['cursor'] ?? null) ? (string) $query['cursor'] : '';
            try {
                $page = $inbox->listInboxCursor($actor->userId, $actor->deptId, $unreadOnly, $limit, new \DateTimeImmutable('now', new \DateTimeZone('UTC')), $cursor);
            } catch (\InvalidArgumentException) {
                return self::failure(422, ErrorCodeRegistry::VALIDATION_FAILED, ErrorText::forCode(ErrorCodeRegistry::VALIDATION_FAILED), ['cursor' => [ErrorText::detail('cursor_invalid')]], $requestId);
            } catch (\RuntimeException) {
                return self::failure(503, ErrorCodeRegistry::DEPENDENCY_UNAVAILABLE, ErrorText::detail('cursor_not_configured'), [], $requestId);
            }

            return ApiOutcome::ok([
                'items' => $page->items,
                'next_cursor' => $page->nextCursor,
                'has_more' => $page->hasMore,
            ], $requestId);
        }
        if ($pagination !== null && $pagination !== 'offset') {
            return self::failure(422, ErrorCodeRegistry::VALIDATION_FAILED, ErrorText::forCode(ErrorCodeRegistry::VALIDATION_FAILED), ['pagination' => [ErrorText::detail('pagination_invalid')]], $requestId);
        }

        $pageSize = self::positiveInt($query['page_size'] ?? null, 20);
        if ($pageSize > 100) {
            $pageSize = 100;
        }
        if (($page - 1) * $pageSize > 1000) {
            return self::failure(422, ErrorCodeRegistry::VALIDATION_FAILED, ErrorText::forCode(ErrorCodeRegistry::VALIDATION_FAILED), ['page' => [ErrorText::detail('page_too_deep_use_cursor')]], $requestId);
        }
        $pageResult = $inbox->listInbox(
            $actor->userId,
            $actor->deptId,
            $unreadOnly,
            $page,
            $pageSize,
            new \DateTimeImmutable(),
        );

        return ApiOutcome::ok([
            'items' => $pageResult['items'],
            'total' => $pageResult['total'],
            'page' => $page,
            'page_size' => $pageSize,
        ], $requestId);
    }

    /** @return array{status: int, body: array<string, mixed>} */
    public static function markRead(NotificationRepository $inbox, ?AnnouncementActor $actor, string $notificationId, ?string $idempotencyKey, string $requestId): array
    {
        $actor = self::requireActor($actor);
        self::checkKey($idempotencyKey);
        $id = self::id($notificationId);
        $found = $inbox->markOneRead($actor->userId, $id, new \DateTimeImmutable());
        if (!$found) {
            throw NotificationException::notFound();
        }

        return ApiOutcome::ok(new \stdClass(), $requestId);
    }

    /** @return array{status: int, body: array<string, mixed>} */
    public static function markAllRead(NotificationRepository $inbox, ?AnnouncementActor $actor, ?string $idempotencyKey, string $requestId): array
    {
        $actor = self::requireActor($actor);
        self::checkKey($idempotencyKey);
        $inbox->markAllRead($actor->userId, $actor->deptId, new \DateTimeImmutable());

        return ApiOutcome::ok(new \stdClass(), $requestId);
    }

    /**
     * 指定多条本人通知批量已读；空数组、越界编号、重复编号在入库前收敛。
     *
     * @param array<array-key, mixed> $body
     * @return array{status: int, body: array<string, mixed>}
     */
    public static function markManyRead(
        NotificationRepository $inbox,
        ?AnnouncementActor $actor,
        array $body,
        ?string $idempotencyKey,
        string $requestId,
    ): array {
        $actor = self::requireActor($actor);
        self::checkKey($idempotencyKey);
        $raw = $body['notification_ids'] ?? null;
        if (!is_array($raw) || $raw === [] || count($raw) > 200) {
            throw NotificationException::invalid(['notification_ids' => [ErrorText::detail('notification_id_list_invalid')]]);
        }
        $ids = [];
        foreach ($raw as $value) {
            if (is_int($value)) {
                $id = $value;
            } elseif (is_string($value) && preg_match(self::ID_PATTERN, $value) === 1) {
                $id = (int) $value;
            } else {
                throw NotificationException::invalid(['notification_ids' => [ErrorText::detail('notification_id_list_invalid')]]);
            }
            if ($id < 1 || $id > 999999999999999999 || in_array($id, $ids, true)) {
                throw NotificationException::invalid(['notification_ids' => [ErrorText::detail('notification_id_list_invalid')]]);
            }
            $ids[] = $id;
        }
        if (!$inbox->ownsNotifications($actor->userId, $ids)) {
            throw NotificationException::notFound();
        }
        $count = $inbox->markManyRead($actor->userId, $ids, new \DateTimeImmutable());

        return ApiOutcome::ok(['marked' => $count], $requestId);
    }

    /**
     * @param array<string, list<string>> $fields
     *
     * @return array{status: int, body: array<string, mixed>}
     */
    public static function failure(int $status, string $code, string $message, array $fields, string $requestId): array
    {
        return ApiOutcome::fail($status, $code, $message, $fields, $requestId);
    }

    private static function requireActor(?AnnouncementActor $actor): AnnouncementActor
    {
        if ($actor === null || $actor->userId <= 0) {
            throw NotificationException::unauthenticated();
        }

        return $actor;
    }

    private static function checkKey(?string $key): void
    {
        if ($key !== null && preg_match(self::IDEMPOTENCY_PATTERN, $key) !== 1) {
            throw NotificationException::invalid(['idempotency_key' => [ErrorText::detail('idempotency_key_invalid')]]);
        }
    }

    private static function id(string $raw): int
    {
        if (preg_match(self::ID_PATTERN, $raw) !== 1) {
            throw NotificationException::invalid(['notification_id' => [ErrorText::detail('notification_id_invalid')]]);
        }

        return (int) $raw;
    }

    private static function positiveInt(mixed $raw, int $fallback): int
    {
        if (!is_numeric($raw)) {
            return $fallback;
        }
        $value = (int) $raw;

        return $value > 0 ? $value : $fallback;
    }
}