<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Http;

use Sandadmin\Application\Error\ErrorText;
use Sandadmin\Contract\Generated\ErrorCodeRegistry;
use Sandadmin\Infra\Audit\AuditModuleOptions;
use Sandadmin\Module\Org\OrgException;
use Sandadmin\Module\Org\OrgSql;
use support\Request;
use support\Response;
use Throwable;

/** 登录日志、在线用户与操作审计的只读查询。 */
final class SecurityLogController
{
    private readonly RequestContextStore $contexts;

    public function __construct(?RequestContextStore $contexts = null)
    {
        $this->contexts = $contexts ?? new RequestContextStore();
    }

    public function loginLogs(Request $request): Response
    {
        return $this->run($request, function (BizKernel $kernel, Request $request, string $requestId): array {
            $actor = $this->requirePermission($kernel, $request, 'system:login-log:index');
            $all = $actor->can('system:login-log:all');
            [$page, $pageSize] = $this->pageQuery($request);
            $where = [];
            $params = [];
            if (!$all) {
                $where[] = 'l.user_id = ?';
                $params[] = $actor->userId;
            }
            $from = $this->queryString($request, 'login_time_from');
            if ($from !== null) {
                $where[] = 'l.login_time >= ?';
                $params[] = $from . ' 00:00:00';
            }
            $to = $this->queryString($request, 'login_time_to');
            if ($to !== null) {
                $where[] = 'l.login_time <= ?';
                $params[] = $to . ' 23:59:59.999999';
            }
            $result = $this->queryString($request, 'result');
            if ($result === 'succeeded') {
                $where[] = 'l.succeeded = true';
            } elseif ($result === 'failed') {
                $where[] = 'l.succeeded = false';
            }
            $condition = $where === [] ? '' : ' WHERE ' . implode(' AND ', $where);
            $total = OrgSql::int($kernel->connection->fetchOne('SELECT COUNT(*) FROM sand_system_login_log l' . $condition, $params));
            $rows = $kernel->connection->fetchAllAssociative(
                'SELECT l.id, l.username_input, u.nickname, l.succeeded, l.reason, l.ip, l.location, l.device_label, l.login_time FROM sand_system_login_log l LEFT JOIN sand_system_user u ON u.id = l.user_id' . $condition . ' ORDER BY l.login_time DESC, l.id DESC LIMIT ' . $pageSize . ' OFFSET ' . (($page - 1) * $pageSize),
                $params,
            );
            $items = [];
            foreach ($rows as $row) {
                $items[] = [
                    'id' => (string) OrgSql::int($row['id'] ?? null),
                    'username_input' => OrgSql::str($row['username_input'] ?? null),
                    'nickname' => is_string($row['nickname'] ?? null) ? $row['nickname'] : null,
                    'succeeded' => $this->truthy($row['succeeded'] ?? null),
                    'reason' => is_string($row['reason'] ?? null) ? $row['reason'] : null,
                    'ip' => OrgSql::str($row['ip'] ?? null),
                    'location' => OrgSql::str($row['location'] ?? null),
                    'device_label' => OrgSql::str($row['device_label'] ?? null),
                    'login_time' => OrgSql::time($row['login_time'] ?? null),
                ];
            }

            return ApiOutcome::ok(['items' => $items, 'total' => $total, 'page' => $page, 'page_size' => $pageSize, 'scope' => $all ? 'all' : 'self'], $requestId);
        });
    }

    public function onlineUsers(Request $request): Response
    {
        return $this->run($request, function (BizKernel $kernel, Request $request, string $requestId): array {
            $this->requirePermission($kernel, $request, 'system:online-user:index');
            $rows = $kernel->connection->fetchAllAssociative(
                'SELECT s.id, s.user_id, u.nickname, s.location, s.user_agent, s.create_time FROM sand_system_session s INNER JOIN sand_system_user u ON u.id = s.user_id AND u.delete_time IS NULL WHERE s.revoked_time IS NULL AND s.expire_time > CURRENT_TIMESTAMP ORDER BY s.last_active_time DESC, s.id DESC LIMIT 200'
            );
            $items = [];
            foreach ($rows as $row) {
                $agent = strtolower(OrgSql::str($row['user_agent'] ?? null));
                $type = str_contains($agent, 'ipad') || str_contains($agent, 'tablet') ? 'tablet' : (str_contains($agent, 'mobile') || str_contains($agent, 'iphone') || str_contains($agent, 'android') ? 'phone' : 'computer');
                $items[] = [
                    'id' => (string) OrgSql::int($row['id'] ?? null),
                    'user_id' => (string) OrgSql::int($row['user_id'] ?? null),
                    'nickname' => OrgSql::str($row['nickname'] ?? null),
                    'location' => OrgSql::str($row['location'] ?? null),
                    'device_type' => $type,
                    'create_time' => OrgSql::time($row['create_time'] ?? null),
                ];
            }

            return ApiOutcome::ok(['items' => $items], $requestId);
        });
    }

    public function auditModuleOptions(Request $request): Response
    {
        return $this->run($request, function (BizKernel $kernel, Request $request, string $requestId): array {
            $this->requirePermission($kernel, $request, 'system:audit-log:index');
            $items = [];
            foreach ((new AuditModuleOptions($kernel->connection))->options() as $option) {
                $items[] = ['key' => $option->key, 'name' => $option->name];
            }

            return ApiOutcome::ok(['items' => $items], $requestId);
        });
    }

    public function auditLogs(Request $request): Response
    {
        return $this->run($request, function (BizKernel $kernel, Request $request, string $requestId): array {
            $this->requirePermission($kernel, $request, 'system:audit-log:index');
            [$page, $pageSize] = $this->pageQuery($request);
            $where = [];
            $params = [];
            $from = $this->queryString($request, 'create_time_from');
            if ($from !== null) {
                $where[] = 'create_time >= ?';
                $params[] = $from . ' 00:00:00';
            }
            $to = $this->queryString($request, 'create_time_to');
            if ($to !== null) {
                $where[] = 'create_time <= ?';
                $params[] = $to . ' 23:59:59.999999';
            }
            $actor = $this->queryString($request, 'actor');
            if ($actor !== null) {
                $where[] = 'actor_name LIKE ?';
                $params[] = '%' . str_replace(['%', '_'], ['\\%', '\\_'], $actor) . '%';
            }
            $module = $this->queryString($request, 'module');
            if ($module !== null) {
                $where[] = 'module = ?';
                $params[] = $module;
            }
            $condition = $where === [] ? '' : ' WHERE ' . implode(' AND ', $where);
            $total = OrgSql::int($kernel->connection->fetchOne('SELECT COUNT(*) FROM sand_system_audit_log' . $condition, $params));
            $rows = $kernel->connection->fetchAllAssociative(
                'SELECT id, actor_name, module, action_text, target_label, succeeded, changes, ip, location, device_label, create_time FROM sand_system_audit_log' . $condition . ' ORDER BY create_time DESC, id DESC LIMIT ' . $pageSize . ' OFFSET ' . (($page - 1) * $pageSize),
                $params,
            );
            $items = [];
            foreach ($rows as $row) {
                $items[] = [
                    'id' => (string) OrgSql::int($row['id'] ?? null),
                    'actor_name' => OrgSql::str($row['actor_name'] ?? null),
                    'module' => OrgSql::str($row['module'] ?? null),
                    'action_text' => OrgSql::str($row['action_text'] ?? null),
                    'target_label' => OrgSql::str($row['target_label'] ?? null),
                    'succeeded' => $this->truthy($row['succeeded'] ?? null),
                    'changes' => $this->changes($row['changes'] ?? null),
                    'ip' => is_string($row['ip'] ?? null) ? $row['ip'] : null,
                    'location' => OrgSql::str($row['location'] ?? null),
                    'device_label' => OrgSql::str($row['device_label'] ?? null),
                    'create_time' => OrgSql::time($row['create_time'] ?? null),
                ];
            }

            return ApiOutcome::ok(['items' => $items, 'total' => $total, 'page' => $page, 'page_size' => $pageSize], $requestId);
        });
    }

    /** @return list<array{name: string, before: string, after: string}> */
    private function changes(mixed $raw): array
    {
        if (!is_string($raw) || trim($raw) === '') {
            return [];
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded) || array_is_list($decoded)) {
            return [];
        }
        $items = [];
        foreach ($decoded as $name => $change) {
            if (!is_string($name) || !is_array($change)) {
                continue;
            }
            $items[] = [
                'name' => $name,
                'before' => $this->changeText($change['before'] ?? null),
                'after' => $this->changeText($change['after'] ?? null),
            ];
        }

        return $items;
    }

    private function changeText(mixed $value): string
    {
        if ($value === null) {
            return '';
        }
        if (is_scalar($value)) {
            return (string) $value;
        }

        return (string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    private function actor(BizKernel $kernel, Request $request): \Sandadmin\Module\Org\OrgActor
    {
        $actor = $kernel->principal->resolve($request);
        if ($actor === null) {
            throw OrgException::unauthenticated();
        }

        return $actor;
    }

    private function requirePermission(BizKernel $kernel, Request $request, string $permission): \Sandadmin\Module\Org\OrgActor
    {
        $actor = $this->actor($kernel, $request);
        if (!$actor->can($permission)) {
            throw OrgException::denied();
        }

        return $actor;
    }

    /** @return array{int, int} */
    private function pageQuery(Request $request): array
    {
        $page = is_numeric($request->get('page')) ? max(1, (int) $request->get('page')) : 1;
        $size = is_numeric($request->get('page_size')) ? (int) $request->get('page_size') : 20;

        return [$page, min(100, max(1, $size))];
    }

    private function queryString(Request $request, string $key): ?string
    {
        $value = $request->get($key);

        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    private function truthy(mixed $value): bool
    {
        return $value === true || $value === 1 || $value === '1' || $value === 't' || $value === 'true';
    }

    /** @param \Closure(BizKernel, Request, string): array{status: int, body: array<string, mixed>} $work */
    private function run(Request $request, \Closure $work): Response
    {
        $requestId = $this->contexts->ensure($request)->requestId;
        try {
            $kernel = BizKernel::fromWebman();
            if ($kernel === null) {
                return $this->send(ApiOutcome::fail(500, ErrorCodeRegistry::INTERNAL_ERROR, ErrorText::forCode(ErrorCodeRegistry::INTERNAL_ERROR), [], $requestId));
            }

            /** @var array{status: int, body: array<string, mixed>} $outcome */
            $outcome = $work->__invoke($kernel, $request, $requestId);

            return $this->send($outcome);
        } catch (OrgException $error) {
            return $this->send(ApiOutcome::fail($error->status, $error->errorCode, $error->getMessage(), $error->fields, $requestId));
        } catch (Throwable $error) {
            error_log('SecurityLogController 异常 ' . $error::class . ': ' . $error->getMessage());

            return $this->send(ApiOutcome::fail(500, ErrorCodeRegistry::INTERNAL_ERROR, ErrorText::forCode(ErrorCodeRegistry::INTERNAL_ERROR), [], $requestId));
        }
    }

    /** @param array{status: int, body: array<string, mixed>} $outcome */
    private function send(array $outcome): Response
    {
        $requestId = $outcome['body']['request_id'] ?? '';

        return new Response(
            $outcome['status'],
            ['Content-Type' => 'application/json; charset=utf-8', 'X-Request-Id' => is_string($requestId) ? $requestId : ''],
            (string) json_encode($outcome['body'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        );
    }
}
