<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Package;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;
use Sandadmin\Domain\Audit\AuditChangeRedactor;
use Sandadmin\Infra\Id\LegacyIdPolicy;

/** 生命周期启停审计写入；调用方负责把它放在业务状态变化的同一事务里。 */
final class LifecycleAuditWriter
{
    private ?bool $auditSchema = null;

    private ?LegacyIdPolicy $idPolicy = null;

    public function __construct(private readonly Connection $connection)
    {
    }

    public function recordTerminal(LifecycleTask $task, ?string $state = null): void
    {
        $terminalState = $state ?? $task->state;
        if (!in_array($task->kind, ['plugin_enable', 'plugin_disable'], true)
            || !in_array($terminalState, [LifecycleTask::STATE_SUCCEEDED, LifecycleTask::STATE_FAILED, LifecycleTask::STATE_CANCELLED], true)
            || !$this->hasAuditSchema()) {
            return;
        }

        $actorId = null;
        $actorName = mb_substr($task->actorRef !== '' ? $task->actorRef : 'system', 0, 20);
        if ($task->actorType === 'user' && preg_match('/\A[0-9]+\z/', $task->actorRef) === 1) {
            $candidateId = (int) $task->actorRef;
            try {
                $name = $this->connection->fetchOne(
                    'SELECT nickname FROM sand_system_user WHERE id = ? LIMIT 1',
                    [$candidateId],
                );
                if (is_string($name) && $name !== '') {
                    $actorId = $candidateId;
                    $actorName = mb_substr($name, 0, 20);
                }
            } catch (\Throwable) {
                // actor_ref 已保底落审计；姓名只是冗余展示字段。
            }
        }

        $changes = [
            'lifecycle_request_id' => $task->publicId,
            'actor_ref' => $task->actorRef,
            'request_hash' => $task->requestHash,
            'state' => $terminalState,
            'from_version' => $task->fromVersion,
            'to_version' => $task->toVersion,
            'reason' => $task->reason,
            'approval_id' => $task->approvalId,
            'error_code' => $task->errorCode,
        ];
        foreach ($changes as $key => $value) {
            if ($value === null) {
                unset($changes[$key]);
            }
        }
        $encoded = json_encode(
            AuditChangeRedactor::redact('plugin', 'plugin', $changes),
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
        );
        if (!is_string($encoded)) {
            throw new \RuntimeException(PackageText::message('lifecycle_audit_encode_failed'));
        }
        $actionText = PackageText::message(
            $task->kind === 'plugin_enable' ? 'lifecycle_audit_enable' : 'lifecycle_audit_disable',
            ['app' => $task->targetCode],
        );
        $row = [
            'actor_type' => $task->actorType === 'user' ? 'user' : 'system',
            'actor_id' => $actorId,
            'actor_name' => $actorName,
            'module' => 'plugin',
            'action' => $task->kind,
            'action_text' => mb_substr($actionText, 0, 255),
            'target_type' => 'plugin',
            'target_id' => mb_substr($task->targetCode, 0, 64),
            'target_label' => mb_substr($task->targetCode, 0, 128),
            'succeeded' => $terminalState === LifecycleTask::STATE_SUCCEEDED,
            'changes' => $encoded,
            'ip' => null,
            'location' => '',
            'device_label' => 'lifecycle-worker',
            'request_id' => mb_substr($task->requestId !== '' ? $task->requestId : $task->publicId, 0, 64),
        ];
        if ($this->resolveIdPolicy()->useExplicitId(LegacyIdPolicy::TABLE_AUDIT_LOG, 'Sandadmin\\Module\\Package\\LifecycleAuditWriter::recordTerminal')) {
            $row['id'] = $this->resolveIdPolicy()->nextFor(LegacyIdPolicy::TABLE_AUDIT_LOG, 'Sandadmin\\Module\\Package\\LifecycleAuditWriter::recordTerminal');
        }
        $this->connection->insert('sand_system_audit_log', $row, [
            'succeeded' => Types::BOOLEAN,
        ]);
    }

    private function hasAuditSchema(): bool
    {
        if ($this->auditSchema !== null) {
            return $this->auditSchema;
        }
        try {
            $columns = $this->connection->createSchemaManager()->listTableColumns('sand_system_audit_log');
            $this->auditSchema = array_key_exists('actor_type', $columns) && array_key_exists('changes', $columns);
        } catch (\Throwable) {
            $this->auditSchema = false;
        }

        return $this->auditSchema;
    }

    private function resolveIdPolicy(): LegacyIdPolicy
    {
        return $this->idPolicy ??= LegacyIdPolicy::current();
    }
}
