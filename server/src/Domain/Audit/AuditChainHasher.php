<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Audit;

/** 前序哈希链计算；只接受 canonical payload，跨进程与跨库结果一致。 */
final class AuditChainHasher
{
    public const GENESIS_HASH = '0000000000000000000000000000000000000000000000000000000000000000';

    public function hashEvent(AuditEvent $event, string $previousHash, int $sequence): string
    {
        return $this->hashPayload(AuditCanonicalJson::encode($event->canonicalPayload()), $previousHash, $sequence);
    }

    public function hashPayload(string $payloadJson, string $previousHash, int $sequence): string
    {
        $previousHash = self::normalizeHash($previousHash);
        if ($sequence < 1) {
            throw new \InvalidArgumentException('链序号必须从 1 开始');
        }
        $payload = json_decode($payloadJson, true);
        if (!is_array($payload)) {
            throw new \InvalidArgumentException('审计 canonical payload 不是 JSON 对象');
        }

        return hash('sha256', AuditCanonicalJson::encode([
            'schema' => 1,
            'chain_seq' => $sequence,
            'previous_hash' => $previousHash,
            'payload' => $payload,
        ]));
    }

    public static function normalizeHash(string $hash): string
    {
        $normalized = strtolower($hash);
        if (preg_match('/^[0-9a-f]{64}$/', $normalized) !== 1) {
            throw new \InvalidArgumentException('审计哈希必须是 64 位十六进制');
        }

        return $normalized;
    }
}
