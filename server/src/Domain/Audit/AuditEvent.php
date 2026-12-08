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
