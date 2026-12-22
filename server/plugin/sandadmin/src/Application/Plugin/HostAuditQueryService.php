<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Application\Plugin;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Sandadmin\Domain\Plugin\HostAuditSummaryQueryInterface;
use Sandadmin\Domain\Plugin\PluginTrustedIdentityInterface;
use Sandadmin\Infra\Db\Connection\ConnectionAccessException;
use Sandadmin\Infra\Db\Connection\PluginConnectionIdentity;

/** 宿主受控审计摘要查询服务：参数边界钳制，只返回聚合采样与高频动作统计。 */
final readonly class HostAuditQueryService implements HostAuditSummaryQueryInterface
{
    private const MAX_HOURS = 168;

    private const MAX_LIMIT = 50;

    public function __construct(private Connection $connection)
    {
    }

    /**
     * @return array{
     *     hours: int,
     *     total_count: int,
     *     failed_count: int,
     *     top_actions: list<array{action: string, count: int}>,
     *     items: list<array{id: string, actor_name: string, module: string, action: string, action_text: string, succeeded: bool, create_time: string}>
     * }
     */
    public function summary(PluginTrustedIdentityInterface $identity, string $capability, int $hours = 24, int $limit = 10): array
    {
        $this->trustedIdentity($identity);
        if ($capability !== HostAuditSummaryQueryInterface::CAPABILITY_GLOBAL_READ) {
            throw new ConnectionAccessException('missing explicit capability for global audit summary');
        }
        $actorId = filter_var($identity->actorId(), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if (!is_int($actorId)
            || !(new HostPermissionProbeService($this->connection))->hasPermission(
                $identity->orgId(),
                $actorId,
                HostAuditSummaryQueryInterface::CAPABILITY_GLOBAL_READ,
            )
        ) {
            throw new ConnectionAccessException('trusted execution identity is not authorized for global audit summary');
        }
        $safeHours = max(1, min(self::MAX_HOURS, $hours));
        $safeLimit = max(1, min(self::MAX_LIMIT, $limit));
        $since = date('Y-m-d H:i:s', time() - $safeHours * 3600);
        $rows = $this->connection->fetchAllAssociative(
            'SELECT id, actor_name, module, action, action_text, succeeded, create_time'
            . ' FROM sand_system_audit_log WHERE create_time >= :since ORDER BY id DESC LIMIT :lim',
            ['since' => $since, 'lim' => $safeLimit],
            ['lim' => ParameterType::INTEGER],
        );
        $total = $this->connection->fetchOne(
            'SELECT COUNT(*) FROM sand_system_audit_log WHERE create_time >= :since',
            ['since' => $since],
        );
        $failed = $this->connection->fetchOne(
            'SELECT COUNT(*) FROM sand_system_audit_log WHERE create_time >= :since AND succeeded = FALSE',
            ['since' => $since],
        );
        $items = [];
        $actions = [];
        foreach ($rows as $row) {
            $action = self::str($row['action'] ?? '');
            $actions[$action] = ($actions[$action] ?? 0) + 1;
            $items[] = [
                'id' => self::strId($row['id'] ?? null),
                'actor_name' => self::str($row['actor_name'] ?? ''),
                'module' => self::str($row['module'] ?? ''),
                'action' => $action,
                'action_text' => self::str($row['action_text'] ?? ''),
                'succeeded' => self::bool($row['succeeded'] ?? false),
                'create_time' => self::str($row['create_time'] ?? ''),
            ];
        }
        arsort($actions);
        $topActions = [];
        foreach (array_slice($actions, 0, 5, true) as $name => $count) {
            $topActions[] = ['action' => $name, 'count' => $count];
        }

        return [
            'hours' => $safeHours,
            'total_count' => is_numeric($total) ? (int) $total : 0,
            'failed_count' => is_numeric($failed) ? (int) $failed : 0,
            'top_actions' => $topActions,
            'items' => $items,
        ];
    }

    private static function str(mixed $value): string
    {
        return is_string($value) ? $value : '';
    }

    private static function strId(mixed $value): string
    {
        return is_numeric($value) ? (string) $value : '';
    }

    private static function bool(mixed $value): bool
    {
        return $value === true || $value === 1 || $value === '1' || $value === 't' || $value === 'true';
    }
    private function trustedIdentity(PluginTrustedIdentityInterface $identity): PluginConnectionIdentity
    {
        if (!$identity instanceof PluginConnectionIdentity || !$identity->isCurrentExecution() || !$identity->isExecutable()) {
            throw new ConnectionAccessException('audit summary requires a current kernel-issued execution identity');
        }

        return $identity;
    }

}
