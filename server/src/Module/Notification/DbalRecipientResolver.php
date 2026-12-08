<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Notification;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;

/**
 * 基于宿主用户/角色表的定向解析。1.x 单组织部署只接受组织 1；
 * 其他组织号明确解析为空，不静默跨组织投递。
 */
final readonly class DbalRecipientResolver implements NotificationRecipientResolver
{
    private const SINGLE_ORG_ID = 1;

    public function __construct(private Connection $connection)
    {
    }

    public function resolve(NotificationTarget $target): array
    {
        if ($target->orgId !== null && $target->orgId !== self::SINGLE_ORG_ID) {
            return [];
        }
        $ids = [];
        if ($target->orgId !== null) {
            foreach ($this->enabledUsers([]) as $userId) {
                $ids[$userId] = true;
            }
        }
        if ($target->userIds !== []) {
            foreach ($this->enabledUsers($target->userIds) as $userId) {
                $ids[$userId] = true;
            }
        }
        if ($target->roleCodes !== []) {
            $roleUsers = $this->connection->fetchFirstColumn(
                'SELECT DISTINCT ur.user_id FROM sand_system_user_role ur'
                . ' INNER JOIN sand_system_role r ON r.id = ur.role_id'
                . ' INNER JOIN sand_system_user u ON u.id = ur.user_id'
                . ' WHERE r.code IN (:codes) AND r.status = 1'
                . ' AND u.status = 1 AND u.delete_time IS NULL',
                ['codes' => $target->roleCodes],
                ['codes' => ArrayParameterType::STRING],
            );
            foreach ($roleUsers as $userId) {
                if (is_numeric($userId)) {
                    $ids[(int) $userId] = true;
                }
            }
        }
        $result = array_map('intval', array_keys($ids));
        sort($result);

        return $result;
    }

    /**
     * @param list<int> $onlyIds 空数组表示不限定用户
     * @return list<int>
     */
    private function enabledUsers(array $onlyIds): array
    {
        $where = 'status = 1 AND delete_time IS NULL';
        $params = [];
        $types = [];
        if ($onlyIds !== []) {
            $where .= ' AND id IN (:ids)';
            $params['ids'] = $onlyIds;
            $types['ids'] = ArrayParameterType::INTEGER;
        }
        $rows = $this->connection->fetchFirstColumn(
            'SELECT id FROM sand_system_user WHERE ' . $where . ' ORDER BY id',
            $params,
            $types,
        );
        $ids = [];
        foreach ($rows as $row) {
            if (is_numeric($row)) {
                $ids[] = (int) $row;
            }
        }

        return $ids;
    }
}
