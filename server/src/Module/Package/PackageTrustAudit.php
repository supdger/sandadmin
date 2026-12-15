<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Package;

use Doctrine\DBAL\Connection;
use Sandadmin\Domain\Audit\AuditChangeRedactor;
use Sandadmin\Infra\Id\LegacyIdPolicy;

/**
 * 部署方公钥白名单审计。CLI 操作人不是后台用户表用户，固定 actor_type=system、
 * actor_id=null；actor_name 只记录部署方显式传入或操作系统用户名，不记录连接串与密钥材料。
 */
final class PackageTrustAudit
{
    private ?LegacyIdPolicy $idPolicy = null;

    public function __construct(
        private readonly Connection $connection,
        private readonly string $actorName,
    ) {
    }

    public static function resolveCliActor(): string
    {
        $name = getenv('SAND_PACKAGE_OPS_ACTOR');
        if (!is_string($name) || trim($name) === '') {
            $name = getenv('USER');
        }
        if (!is_string($name) || trim($name) === '') {
            $name = getenv('USERNAME');
        }
        if (!is_string($name) || trim($name) === '') {
            return 'system';
        }
        $cleaned = preg_replace('/\s+/', ' ', trim($name));

        return mb_substr(is_string($cleaned) ? $cleaned : 'system', 0, 20);
    }

    public function recordAdd(string $kid, string $fingerprint): void
    {
        $changes = [
            'action' => 'package_trust_add',
            'kid' => $kid,
            'fingerprint' => $fingerprint,
            'time' => gmdate('Y-m-d\TH:i:s\Z'),
        ];
        // fingerprint 是公钥摘要、属证据链字段；redactor 按凭据核心词切词匹配，
        // fingerprint/kid 不含核心词，不会被误伤。
        $encoded = json_encode(
            AuditChangeRedactor::redact('plugin', 'package_trust_key', $changes),
            JSON_UNESCAPED_SLASHES,
        );
        if (!is_string($encoded)) {
            throw new \RuntimeException('audit changes encode failed');
        }
        $row = [
            'actor_type' => 'system',
            'actor_id' => null,
            'actor_name' => mb_substr($this->actorName, 0, 20),
            'module' => 'plugin',
            'action' => 'package_trust_add',
            'action_text' => mb_substr(PackageText::message('trust_audit_add', ['kid' => $kid]), 0, 255),
            'target_type' => 'package_trust_key',
            'target_id' => $kid,
            'target_label' => $fingerprint,
            'succeeded' => true,
            'changes' => $encoded,
            'ip' => null,
            'location' => '',
            'device_label' => 'cli',
            'request_id' => 'package-trust-' . bin2hex(random_bytes(8)),
        ];
        if ($this->resolveIdPolicy()->useExplicitId(LegacyIdPolicy::TABLE_AUDIT_LOG, 'Sandadmin\\Module\\Package\\PackageTrustAudit::recordAdd')) {
            $row['id'] = $this->resolveIdPolicy()->nextFor(LegacyIdPolicy::TABLE_AUDIT_LOG, 'Sandadmin\\Module\\Package\\PackageTrustAudit::recordAdd');
        }
        $this->connection->insert('sand_system_audit_log', $row);
    }

    private function resolveIdPolicy(): LegacyIdPolicy
    {
        return $this->idPolicy ??= LegacyIdPolicy::current();
    }
}
