<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Id;

/** 发号控制证据的机检形状；引用仍由部署控制端和见证端审核，本类只做绑定与防伪格式。 */
final class IdControlEvidence
{
    /** @return array<string,string> */
    public static function parse(string $evidence): array
    {
        $trimmed = trim($evidence);
        if ($trimmed === '' || strlen($trimmed) > 1024 || preg_match('/[\x00-\x1F\x7F]/', $trimmed) === 1) {
            throw new SnowflakeUnavailableException(SnowflakeUnavailableReason::Conflict, '控制证据格式非法');
        }
        $parts = [];
        foreach (explode(';', $trimmed) as $piece) {
            $pair = explode('=', trim($piece), 2);
            if (count($pair) !== 2 || trim($pair[0]) === '' || trim($pair[1]) === '') {
                throw new SnowflakeUnavailableException(SnowflakeUnavailableReason::Conflict, '控制证据字段必须是 key=value');
            }
            $key = trim($pair[0]);
            if (isset($parts[$key])) {
                throw new SnowflakeUnavailableException(SnowflakeUnavailableReason::Conflict, '控制证据字段重复');
            }
            $parts[$key] = trim($pair[1]);
        }

        return $parts;
    }

    /**
     * @param list<string> $references
     * @return array<string,string>
     */
    public static function boundFields(string $evidence, IdNodeTarget $target, string $domainKey, array $references, ?string $deploymentKey = null, ?int $rangeStart = null, ?int $rangeEnd = null): array
    {
        $parts = self::parse($evidence);
        foreach (array_merge(['target', 'domain'], $references) as $field) {
            if (($parts[$field] ?? '') === '') {
                throw new SnowflakeUnavailableException(SnowflakeUnavailableReason::Conflict, '控制证据缺少 ' . $field . ' 绑定');
            }
        }
        if ($parts['target'] !== $target->digest()) {
            throw new SnowflakeUnavailableException(SnowflakeUnavailableReason::PrimaryUnavailable, '控制证据未绑定当前权威写主物理身份');
        }
        if ($parts['domain'] !== $domainKey) {
            throw new SnowflakeUnavailableException(SnowflakeUnavailableReason::Conflict, '控制证据未绑定当前发号域');
        }
        foreach ($references as $field) {
            self::reference($parts[$field], $field);
        }
        if ($deploymentKey !== null || $rangeStart !== null || $rangeEnd !== null) {
            if (($parts['deployment'] ?? '') !== $deploymentKey || ($parts['range'] ?? '') !== $rangeStart . '-' . $rangeEnd) {
                throw new SnowflakeUnavailableException(SnowflakeUnavailableReason::Conflict, '控制证据未绑定当前部署号段');
            }
        }

        return $parts;
    }

    /** 生产启用准入：独立见证、旧写主隔离与清白号段三项缺一不可。 */
    public static function assertProductionAdmission(string $evidence, IdNodeTarget $target, SnowflakeConfig $config): void
    {
        self::boundFields(
            $evidence,
            $target,
            $config->domainKey,
            ['independent_witness', 'old_primary_isolation', 'clean_range', 'approval'],
            $config->deploymentKey,
            $config->rangeStart,
            $config->rangeEnd,
        );
    }

    public static function assertRegistration(string $evidence, IdNodeTarget $target, SnowflakeConfig $config): void
    {
        self::assertProductionAdmission($evidence, $target, $config);
    }

    public static function assertRecovery(string $evidence, IdNodeTarget $target, string $domainKey): void
    {
        self::boundFields($evidence, $target, $domainKey, ['old_primary_isolation', 'recovery', 'approval']);
    }

    public static function assertFreeze(string $evidence, IdNodeTarget $target, string $domainKey): void
    {
        self::boundFields($evidence, $target, $domainKey, ['independent_witness', 'freeze', 'approval']);
    }

    private static function reference(string $value, string $field): void
    {
        if (preg_match('/^[A-Za-z0-9][A-Za-z0-9._:\/-]{7,159}$/', $value) !== 1 || str_contains($value, '..') || str_contains($value, '://')) {
            throw new SnowflakeUnavailableException(SnowflakeUnavailableReason::Conflict, '控制证据 ' . $field . ' 引用格式非法');
        }
    }
}
