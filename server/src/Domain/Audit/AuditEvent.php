<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Audit;

/**
 * 已脱敏、可入队的不变审计事件。buffer 只许持有本对象，不许持有请求、
 * 连接、会话或原始输入对象，防止常驻内存跨请求泄漏。
 */
final readonly class AuditEvent
{
    public const MAX_PAYLOAD_BYTES = 131072;

    /**
     * @param array<string, mixed> $changes 已脱敏差异快照
     * @param array<string, mixed> $metadata 已脱敏排障字段
     */
    public function __construct(
        public string $id,
        public AuditEventKind $kind,
        public string $action,
        public string $summary,
        public AuditActor $actor,
        public int $orgId,
        public string $traceId,
        public ?string $ip,
        public AuditResource $resource,
        public \DateTimeImmutable $eventTime,
        public array $changes,
        public array $metadata,
        public bool $succeeded,
        public ?string $errorCode,
    ) {
        $idValue = filter_var($this->id, FILTER_VALIDATE_INT);
        if (ctype_digit($this->id) !== true || !is_int($idValue) || $idValue < 1 || (strlen($this->id) > 1 && str_starts_with($this->id, '0'))) {
            throw new \InvalidArgumentException('审计事件号必须是正 64 位雪花十进制字符串');
        }
        AuditEventDraft::assertContext($this->action, $this->orgId, $this->traceId, $this->ip, $this->errorCode);
        if ($this->actor->type !== AuditActorType::System && $this->ip === null) {
            throw new \InvalidArgumentException('请求发起的审计事件必须带来源 IP');
        }
        AuditText::requirePresent($this->summary, '审计摘要', 255);
        AuditEventPolicy::assertAllowed($this->kind, $this->changes, $this->metadata);
        AuditCanonicalJson::assertEncodable($this->changes);
        AuditCanonicalJson::assertEncodable($this->metadata);
        $this->assertRedacted();
        if (strlen(AuditCanonicalJson::encode($this->canonicalPayload())) > self::MAX_PAYLOAD_BYTES) {
            throw new \InvalidArgumentException('审计 canonical payload 超过 128 KiB 上限');
        }
    }

    /** 不变事件本身是最后防线：即使绕过 factory 直接构造，疑似明文秘密也拒绝入队。 */
    private function assertRedacted(): void
    {
        $pipeline = AuditRedactionPipeline::strict();
        if ($pipeline->redactArray($this->changes) !== $this->changes) {
            throw new \InvalidArgumentException('审计差异快照含未脱敏敏感内容');
        }
        if ($pipeline->redactArray($this->metadata) !== $this->metadata) {
            throw new \InvalidArgumentException('审计排障字段含未脱敏敏感内容');
        }
        if ($pipeline->redactText($this->summary) !== $this->summary) {
            throw new \InvalidArgumentException('审计摘要含未脱敏敏感内容或原始换行');
        }
        if ($pipeline->redactText($this->actor->name) !== $this->actor->name) {
            throw new \InvalidArgumentException('审计操作人名称含未脱敏敏感内容或原始换行');
        }
        if ($pipeline->redactText($this->resource->label) !== $this->resource->label) {
            throw new \InvalidArgumentException('审计资源名称含未脱敏敏感内容或原始换行');
        }
    }


    /**
     * 从持久出箱保存的 canonical payload 还原事件。字段形状在此重验，
     * 构造器仍会再跑完整审计约束与脱敏防线。
     *
     * @param array<string, mixed> $payload
     */
    public static function fromCanonicalPayload(array $payload): self
    {
        if (($payload['schema'] ?? null) !== 1) {
            throw new \InvalidArgumentException('审计出箱 payload schema 不正确');
        }
        $kindValue = self::stringField($payload, 'kind');
        $kind = AuditEventKind::tryFrom($kindValue);
        if (!$kind instanceof AuditEventKind) {
            throw new \InvalidArgumentException('审计出箱事件类型不正确');
        }
        $actorPayload = self::arrayField($payload, 'actor');
        $actorTypeValue = self::stringField($actorPayload, 'type');
        $actorType = AuditActorType::tryFrom($actorTypeValue);
        if (!$actorType instanceof AuditActorType) {
            throw new \InvalidArgumentException('审计出箱操作人类型不正确');
        }
        $resourcePayload = self::arrayField($payload, 'resource');
        $timeText = self::stringField($payload, 'event_time');
        $eventTime = \DateTimeImmutable::createFromFormat('Y-m-d\\TH:i:s.u\\Z', $timeText, new \DateTimeZone('UTC'));
        if (!$eventTime instanceof \DateTimeImmutable) {
            throw new \InvalidArgumentException('审计出箱事件时间不正确');
        }

        return new self(
            self::stringField($payload, 'id'),
            $kind,
            self::stringField($payload, 'action'),
            self::stringField($payload, 'summary'),
            new AuditActor(
                $actorType,
                self::nullableStringField($actorPayload, 'id'),
                self::stringField($actorPayload, 'name'),
            ),
            self::intField($payload, 'org_id'),
            self::stringField($payload, 'trace_id'),
            self::nullableStringField($payload, 'ip'),
            new AuditResource(
                self::stringField($resourcePayload, 'type'),
                self::stringField($resourcePayload, 'id'),
                self::stringField($resourcePayload, 'label'),
            ),
            $eventTime,
            self::arrayField($payload, 'changes'),
            self::arrayField($payload, 'metadata'),
            self::boolField($payload, 'succeeded'),
            self::nullableStringField($payload, 'error_code'),
        );
    }

    /** @param array<string, mixed> $payload */
    private static function stringField(array $payload, string $key): string
    {
        $value = $payload[$key] ?? null;
        if (!is_string($value)) {
            throw new \InvalidArgumentException('审计出箱字段形状不正确');
        }

        return $value;
    }

    /** @param array<string, mixed> $payload */
    private static function nullableStringField(array $payload, string $key): ?string
    {
        $value = $payload[$key] ?? null;
        if ($value !== null && !is_string($value)) {
            throw new \InvalidArgumentException('审计出箱字段形状不正确');
        }

        return $value;
    }

    /** @param array<string, mixed> $payload */
    private static function intField(array $payload, string $key): int
    {
        $value = $payload[$key] ?? null;
        if (!is_int($value)) {
            throw new \InvalidArgumentException('审计出箱字段形状不正确');
        }

        return $value;
    }

    /** @param array<string, mixed> $payload */
    private static function boolField(array $payload, string $key): bool
    {
        $value = $payload[$key] ?? null;
        if (!is_bool($value)) {
            throw new \InvalidArgumentException('审计出箱字段形状不正确');
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private static function arrayField(array $payload, string $key): array
    {
        $value = $payload[$key] ?? null;
        if (!is_array($value)) {
            throw new \InvalidArgumentException('审计出箱字段形状不正确');
        }
        $result = [];
        foreach ($value as $itemKey => $item) {
            if (!is_string($itemKey)) {
                throw new \InvalidArgumentException('审计出箱对象键形状不正确');
            }
            $result[$itemKey] = $item;
        }

        return $result;
    }

    /** 1.x 单组织部署链仍按组织隔离，将来多租户启用后不用改链键形状。 */
    public function chainKey(): string
    {
        return 'org:' . $this->orgId;
    }

    /** @return array<string, mixed> 哈希链 canonical payload 的稳定字段顺序由编码器负责 */
    public function canonicalPayload(): array
    {
        return [
            'schema' => 1,
            'id' => $this->id,
            'kind' => $this->kind->value,
            'action' => $this->action,
            'summary' => $this->summary,
            'actor' => [
                'type' => $this->actor->type->value,
                'id' => $this->actor->id,
                'name' => $this->actor->name,
            ],
            'org_id' => $this->orgId,
            'trace_id' => $this->traceId,
            'ip' => $this->ip,
            'resource' => [
                'type' => $this->resource->type,
                'id' => $this->resource->id,
                'label' => $this->resource->label,
            ],
            'event_time' => $this->eventTime->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\\TH:i:s.u\\Z'),
            'succeeded' => $this->succeeded,
            'error_code' => $this->errorCode,
            'changes' => $this->changes,
            'metadata' => $this->metadata,
        ];
    }
}
