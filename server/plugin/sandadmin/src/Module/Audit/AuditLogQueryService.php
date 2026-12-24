<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Audit;

use Doctrine\DBAL\Connection;
use Sandadmin\Application\Error\ErrorText;
use Sandadmin\Domain\Audit\AuditChangeRedactor;
use Sandadmin\Domain\Audit\AuditModuleOption;
use Sandadmin\Infra\Audit\AuditModuleOptions;
use Sandadmin\Infra\Db\Row;
use Sandadmin\Infra\Db\SqlDialect;
use Sandadmin\Module\Org\OrgSql;

/** 登录日志与操作审计日志只读查询；敏感输出在读取侧再次脱敏。 */
final class AuditLogQueryService
{
    private const TIME_INPUT_PATTERN = '/^\d{4}-\d{2}-\d{2}(?:[T ][0-2]\d:[0-5]\d(?::[0-5]\d)?(?:\.\d+)?(?:Z|[+-][0-2]\d:?\d{2})?)?$/';

    public function __construct(
        private readonly Connection $connection,
        private readonly AuditModuleOptions $moduleOptions,
    ) {
    }

    /**
     * @param array<string, mixed> $query
     *
     * @return array{items: list<array<string, mixed>>, total: int, page: int, page_size: int}
     */
    public function loginLogs(array $query, bool $allowMaskedAccountLookup = false): array
    {
        $filters = $this->commonFilters($query);
        $dialect = SqlDialect::fromConnection($this->connection);
        $where = [];
        $params = [];
        if ($filters['keyword'] !== '' && ($allowMaskedAccountLookup || self::ordinaryLoginKeywordUsable($filters['keyword']))) {
            // 普通读者只能精确查找展示时完全可见的普通账号；会触发脱敏的
            // 手机号/邮箱候选直接不参与过滤，避免 exact-match + total 变成账号 oracle。
            $where[] = 'lower(username_input) = lower(:keyword)';
            $params['keyword'] = $filters['keyword'];
        }
        if ($filters['result'] !== '') {
            $where[] = 'succeeded = :succeeded';
            $params['succeeded'] = (int) $dialect->booleanValue($filters['result'] === 'success');
        }
        if ($filters['start_time'] instanceof \DateTimeImmutable) {
            $where[] = 'login_time >= :start_time';
            $params['start_time'] = $dialect->formatTime($filters['start_time']);
        }
        if ($filters['end_time'] instanceof \DateTimeImmutable) {
            $where[] = 'login_time <= :end_time';
            $params['end_time'] = $dialect->formatTime($filters['end_time']);
        }
        $whereSql = $where === [] ? '' : ' WHERE ' . implode(' AND ', $where);
        $total = OrgSql::int($this->connection->fetchOne(
            'SELECT COUNT(*) FROM sand_system_login_log' . $whereSql,
            $params,
        ));
        $offset = ($filters['page'] - 1) * $filters['page_size'];
        $rows = $this->connection->fetchAllAssociative(
            'SELECT id, user_id, username_input, succeeded, reason, ip, location, device_label, user_agent, login_time'
            . ' FROM sand_system_login_log' . $whereSql
            . ' ORDER BY login_time DESC, id DESC LIMIT ' . $filters['page_size'] . ' OFFSET ' . $offset,
            $params,
        );

        return [
            'items' => array_map(fn (array $row): array => $this->loginItem($row), $rows),
            'total' => $total,
            'page' => $filters['page'],
            'page_size' => $filters['page_size'],
        ];
    }

    /**
     * @param array<string, mixed> $query
     *
     * @return array{items: list<array<string, mixed>>, total: int, page: int, page_size: int}
     */
    public function auditLogs(array $query): array
    {
        $filters = $this->commonFilters($query);
        $module = $this->optionalText($query, 'module', 64);
        if ($module === false || ($module !== null && $module !== '' && preg_match('/^[A-Za-z0-9][A-Za-z0-9_-]{0,63}$/', $module) !== 1)) {
            throw LogException::invalid(['module' => ErrorText::detail('log_module_invalid')]);
        }
        $dialect = SqlDialect::fromConnection($this->connection);
        $where = [];
        $params = [];
        if ($filters['keyword'] !== '') {
            $params['keyword'] = '%' . $dialect->escapeLike($filters['keyword']) . '%';
            $where[] = '(' . implode(' OR ', [
                $dialect->likeInsensitive('actor_name', ':keyword'),
                $dialect->likeInsensitive('action_text', ':keyword'),
                $dialect->likeInsensitive('target_label', ':keyword'),
                $dialect->likeInsensitive('target_id', ':keyword'),
                $dialect->likeInsensitive('request_id', ':keyword'),
            ]) . ')';
        }
        if ($module !== null && $module !== '') {
            $where[] = 'module = :module';
            $params['module'] = $module;
        }
        if ($filters['result'] !== '') {
            $where[] = 'succeeded = :succeeded';
            $params['succeeded'] = (int) $dialect->booleanValue($filters['result'] === 'success');
        }
        if ($filters['start_time'] instanceof \DateTimeImmutable) {
            $where[] = 'create_time >= :start_time';
            $params['start_time'] = $dialect->formatTime($filters['start_time']);
        }
        if ($filters['end_time'] instanceof \DateTimeImmutable) {
            $where[] = 'create_time <= :end_time';
            $params['end_time'] = $dialect->formatTime($filters['end_time']);
        }
        $whereSql = $where === [] ? '' : ' WHERE ' . implode(' AND ', $where);
        $total = OrgSql::int($this->connection->fetchOne(
            'SELECT COUNT(*) FROM sand_system_audit_log' . $whereSql,
            $params,
        ));
        $offset = ($filters['page'] - 1) * $filters['page_size'];
        $rows = $this->connection->fetchAllAssociative(
            'SELECT id, actor_type, actor_id, actor_name, module, action, action_text, target_type, target_id, target_label,'
            . ' succeeded, changes, ip, location, device_label, request_id, create_time'
            . ' FROM sand_system_audit_log' . $whereSql
            . ' ORDER BY create_time DESC, id DESC LIMIT ' . $filters['page_size'] . ' OFFSET ' . $offset,
            $params,
        );

        return [
            'items' => array_map(fn (array $row): array => $this->auditItem($row), $rows),
            'total' => $total,
            'page' => $filters['page'],
            'page_size' => $filters['page_size'],
        ];
    }

    /** @return array{items: list<AuditModuleOption>} */
    public function moduleOptions(): array
    {
        return ['items' => $this->moduleOptions->options()];
    }

    /**
     * @param array<string, mixed> $query
     *
     * @return array{keyword: string, result: string, start_time: ?\DateTimeImmutable, end_time: ?\DateTimeImmutable, page: int, page_size: int}
     */
    private function commonFilters(array $query): array
    {
        $errors = [];
        $keyword = $this->optionalText($query, 'keyword', 64);
        if ($keyword === false) {
            $errors['keyword'] = ErrorText::detail('query_keyword_max_64');
            $keyword = null;
        }
        $result = $this->optionalText($query, 'result', 16);
        if ($result === false) {
            $errors['result'] = ErrorText::detail('log_result_invalid');
            $result = null;
        } elseif ($result !== null && $result !== '' && !in_array($result, ['success', 'failed'], true)) {
            $errors['result'] = ErrorText::detail('log_result_invalid');
        }
        $page = $this->positiveInt($query, 'page', 1, 1000000);
        if ($page === null) {
            $errors['page'] = ErrorText::detail('page_invalid');
            $page = 1;
        }
        $pageSize = $this->positiveInt($query, 'page_size', 20, 100);
        if ($pageSize === null) {
            $errors['page_size'] = ErrorText::detail('log_page_size_range');
            $pageSize = 20;
        }
        $start = $this->timeValue($query, 'start_time', false);
        if ($start === false) {
            $errors['start_time'] = ErrorText::detail('log_start_time_invalid');
            $start = null;
        }
        $end = $this->timeValue($query, 'end_time', true);
        if ($end === false) {
            $errors['end_time'] = ErrorText::detail('log_end_time_invalid');
            $end = null;
        }
        if ($start instanceof \DateTimeImmutable && $end instanceof \DateTimeImmutable && $start > $end) {
            $errors['end_time'] = ErrorText::detail('log_end_before_start');
        }
        if ($errors !== []) {
            throw LogException::invalid($errors);
        }

        return [
            'keyword' => $keyword ?? '',
            'result' => $result ?? '',
            'start_time' => $start,
            'end_time' => $end,
            'page' => $page,
            'page_size' => $pageSize,
        ];
    }

    /** @param array<string, mixed> $query */
    private function positiveInt(array $query, string $key, int $default, int $max): ?int
    {
        if (!array_key_exists($key, $query) || $query[$key] === null || $query[$key] === '') {
            return $default;
        }
        $raw = $query[$key];
        if ((is_int($raw) || (is_string($raw) && ctype_digit($raw))) && (int) $raw >= 1 && (int) $raw <= $max) {
            return (int) $raw;
        }

        return null;
    }

    /**
     * @param array<string, mixed> $query
     *
     * @return string|null|false false 表示超长或形状非法
     */
    private function optionalText(array $query, string $key, int $maxLength): string|null|false
    {
        if (!array_key_exists($key, $query) || $query[$key] === null) {
            return null;
        }
        $raw = $query[$key];
        if (!is_scalar($raw)) {
            return false;
        }
        $value = trim((string) $raw);
        if (mb_strlen($value) > $maxLength) {
            return false;
        }

        return $value;
    }

    /** @param array<string, mixed> $query */
    private function timeValue(array $query, string $key, bool $endOfDate): \DateTimeImmutable|null|false
    {
        $text = $this->optionalText($query, $key, 64);
        if ($text === null || $text === '') {
            return null;
        }
        if ($text === false || preg_match(self::TIME_INPUT_PATTERN, $text) !== 1) {
            return false;
        }
        // PHP 会把 2026-02-30 这类日期顺推到 3 月；筛选条件必须先按真实日历拒绝。
        if (!checkdate((int) substr($text, 5, 2), (int) substr($text, 8, 2), (int) substr($text, 0, 4))) {
            return false;
        }
        try {
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $text) === 1) {
                $time = \DateTimeImmutable::createFromFormat('!Y-m-d', $text, new \DateTimeZone('UTC'));
                if (!$time instanceof \DateTimeImmutable) {
                    return false;
                }

                return $endOfDate ? $time->setTime(23, 59, 59) : $time;
            }

            return new \DateTimeImmutable($text);
        } catch (\Exception) {
            return false;
        }
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private function loginItem(array $row): array
    {
        return [
            'id' => (string) OrgSql::int($row['id'] ?? 0),
            'user_id' => ($row['user_id'] ?? null) === null ? null : (string) OrgSql::int($row['user_id']),
            'username_input' => self::maskIdentity(OrgSql::str($row['username_input'] ?? '')),
            'succeeded' => (new Row($row))->bool('succeeded'),
            'reason' => ($row['reason'] ?? null) === null ? null : OrgSql::str($row['reason']),
            'ip' => self::maskIp(($row['ip'] ?? null) === null ? null : OrgSql::str($row['ip'])),
            'location' => OrgSql::str($row['location'] ?? ''),
            'device_label' => OrgSql::str($row['device_label'] ?? ''),
            'user_agent' => OrgSql::str($row['user_agent'] ?? ''),
            'login_time' => OrgSql::time($row['login_time'] ?? null),
        ];
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private function auditItem(array $row): array
    {
        $module = OrgSql::str($row['module'] ?? '');
        $targetType = OrgSql::str($row['target_type'] ?? '');
        $changes = null;
        $rawChanges = $row['changes'] ?? null;
        if (is_string($rawChanges) && $rawChanges !== '') {
            $decoded = json_decode($rawChanges, true);
            if (is_array($decoded)) {
                $stringKeyed = [];
                foreach ($decoded as $key => $value) {
                    if (is_string($key)) {
                        $stringKeyed[$key] = $value;
                    }
                }
                $changes = AuditChangeRedactor::redact($module, $targetType, $stringKeyed);
            }
        }

        return [
            'id' => (string) OrgSql::int($row['id'] ?? 0),
            'actor_type' => OrgSql::str($row['actor_type'] ?? ''),
            'actor_id' => ($row['actor_id'] ?? null) === null ? null : (string) OrgSql::int($row['actor_id']),
            'actor_name' => OrgSql::str($row['actor_name'] ?? ''),
            'module' => $module,
            'action' => OrgSql::str($row['action'] ?? ''),
            'action_text' => OrgSql::str($row['action_text'] ?? ''),
            'target_type' => $targetType,
            'target_id' => OrgSql::str($row['target_id'] ?? ''),
            'target_label' => OrgSql::str($row['target_label'] ?? ''),
            'succeeded' => (new Row($row))->bool('succeeded'),
            'changes' => $changes,
            'ip' => self::maskIp(($row['ip'] ?? null) === null ? null : OrgSql::str($row['ip'])),
            'location' => OrgSql::str($row['location'] ?? ''),
            'device_label' => OrgSql::str($row['device_label'] ?? ''),
            'request_id' => OrgSql::str($row['request_id'] ?? ''),
            'create_time' => OrgSql::time($row['create_time'] ?? null),
        ];
    }

    public static function maskIp(?string $ip): ?string
    {
        if ($ip === null || $ip === '') {
            return null;
        }
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            $parts = explode('.', $ip);

            return $parts[0] . '.' . $parts[1] . '.*.*';
        }
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) {
            $parts = explode(':', $ip);
            $head = implode(':', array_slice($parts, 0, 2));

            return $head . '::*';
        }

        return '***';
    }

    /** 登录账号可能是邮箱或手机号；普通用户名保留，避免影响排查。 */
    public static function ordinaryLoginKeywordUsable(string $keyword): bool
    {
        return self::maskIdentity($keyword) === $keyword;
    }

    public static function maskIdentity(string $value): string
    {
        if ($value === '') {
            return '';
        }
        $at = strrpos($value, '@');
        if ($at !== false && $at > 0) {
            return mb_substr($value, 0, 1) . '***' . substr($value, $at);
        }
        $digits = preg_replace('/\D+/', '', $value);
        if (is_string($digits) && strlen($digits) >= 7 && preg_match('/^\+?[\d\s().-]+$/', $value) === 1) {
            return substr($digits, 0, 3) . '****' . substr($digits, -4);
        }

        return $value;
    }
}
