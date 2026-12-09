<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Audit;

/** 事件工厂：强脱敏在创建事件时完成，之后再进入常驻内存缓冲。 */
final readonly class AuditEventFactory
{
    public function __construct(
        private AuditRedactionPipeline $redactor,
        private AuditIdGeneratorInterface $idGenerator,
        private AuditClockInterface $clock,
    ) {
    }

    public function create(AuditEventDraft $draft): AuditEvent
    {
        AuditEventPolicy::assertAllowed($draft->kind, $draft->changes, $draft->metadata);
        $changes = self::stringKeyed($this->redactor->redactArray($draft->changes), '差异快照');
        $metadata = self::stringKeyed($this->redactor->redactArray($draft->metadata), '排障字段');
        $summary = $this->redactor->redactText($draft->summary);
        $actorName = $this->redactor->redactText($draft->actor->name);
        $resourceLabel = $this->redactor->redactText($draft->resource->label);
        AuditCanonicalJson::assertEncodable($changes);
        AuditCanonicalJson::assertEncodable($metadata);

        return new AuditEvent(
            $this->idGenerator->nextId(),
            $draft->kind,
            $draft->action,
            $summary,
            new AuditActor($draft->actor->type, $draft->actor->id, $actorName),
            $draft->orgId,
            $draft->traceId,
            $draft->ip,
            new AuditResource($draft->resource->type, $draft->resource->id, $resourceLabel),
            $this->clock->now()->setTimezone(new \DateTimeZone('UTC')),
            $changes,
            $metadata,
            $draft->succeeded,
            $draft->errorCode,
        );
    }

    /**
     * @param array<array-key, mixed> $payload
     *
     * @return array<string, mixed>
     */
    private static function stringKeyed(array $payload, string $label): array
    {
        $normalized = [];
        foreach ($payload as $key => $value) {
            if (!is_string($key)) {
                throw new \InvalidArgumentException('审计' . $label . '顶层键必须是字符串');
            }
            $normalized[$key] = $value;
        }

        return $normalized;
    }
}
