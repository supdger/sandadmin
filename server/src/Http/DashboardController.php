<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Http;

use Sandadmin\Application\Error\ErrorText;
use Sandadmin\Contract\Generated\ErrorCodeRegistry;
use Sandadmin\Module\Org\OrgActor;
use Sandadmin\Module\Org\OrgException;
use Sandadmin\Module\Org\OrgSql;
use Sandadmin\Infra\Db\SqlDialect;
use support\Request;
use support\Response;
use Throwable;

/** 工作台读写在真实业务表上聚合；没有来源的数据保持空列表。 */
final class DashboardController
{
    private readonly RequestContextStore $contexts;

    public function __construct(?RequestContextStore $contexts = null)
    {
        $this->contexts = $contexts ?? new RequestContextStore();
    }

    public function onboarding(Request $request): Response
    {
        return $this->run($request, function (BizKernel $kernel, Request $request, string $requestId): array {
            $actor = $this->actor($kernel, $request);
            if (!$actor->isSuper && !$actor->can('system:user:index')) {
                return ApiOutcome::ok(['done' => true, 'steps' => []], $requestId);
            }
            $userCount = OrgSql::int($kernel->connection->fetchOne('SELECT COUNT(*) FROM sand_system_user WHERE delete_time IS NULL'));
            $roleCount = OrgSql::int($kernel->connection->fetchOne('SELECT COUNT(*) FROM sand_system_role WHERE delete_time IS NULL'));
            $aiReady = false;
            $orgId = $this->contexts->get()?->orgId;
            if ($orgId !== null) {
                try {
                    $aiReady = OrgSql::int($kernel->connection->fetchOne('SELECT COUNT(*) FROM sand_ai_org_config WHERE org_id = ? AND enabled = true', [$orgId])) > 0;
                } catch (Throwable) {
                    $aiReady = false;
                }
            }
            $steps = [
                ['key' => 'add_user', 'done' => $userCount > 1],
                ['key' => 'set_roles', 'done' => $roleCount > 1],
                ['key' => 'connect_ai', 'done' => $aiReady],
            ];
            $done = true;
            foreach ($steps as $step) {
                $done = $done && $step['done'];
            }

            return ApiOutcome::ok(['done' => $done, 'steps' => $steps], $requestId);
        });
    }

    public function summary(Request $request): Response
    {
        return $this->run($request, function (BizKernel $kernel, Request $request, string $requestId): array {
            $actor = $this->actor($kernel, $request);
            $cards = [];
            $mysql = SqlDialect::fromConnection($kernel->connection)->isMysql();
            $monthStart = $mysql ? "DATE_FORMAT(CURRENT_DATE, '%Y-%m-01')" : "DATE_TRUNC('month', CURRENT_DATE)";
            if ($actor->can('system:user:index')) {
                $total = OrgSql::int($kernel->connection->fetchOne('SELECT COUNT(*) FROM sand_system_user WHERE delete_time IS NULL'));
                $monthly = OrgSql::int($kernel->connection->fetchOne('SELECT COUNT(*) FROM sand_system_user WHERE delete_time IS NULL AND create_time >= ' . $monthStart));
                $cards[] = [
                    'key' => 'users',
                    'value' => $total,
                    'unit' => ErrorText::detail('dashboard_unit_person'),
                    'sub' => ['text' => ErrorText::detail('dashboard_users_new', ['count' => (string) $monthly]), 'tone' => 'plain'],
                    'link' => '/system/user',
                    'error' => null,
                ];
            }
            if ($actor->can('system:login-log:index')) {
                $today = OrgSql::int($kernel->connection->fetchOne('SELECT COUNT(DISTINCT user_id) FROM sand_system_login_log WHERE succeeded = true AND login_time >= CURRENT_DATE'));
                $yesterdayStart = $mysql ? 'CURRENT_DATE - INTERVAL 1 DAY' : "CURRENT_DATE - INTERVAL '1 day'";
                $yesterday = OrgSql::int($kernel->connection->fetchOne('SELECT COUNT(DISTINCT user_id) FROM sand_system_login_log WHERE succeeded = true AND login_time >= ' . $yesterdayStart . ' AND login_time < CURRENT_DATE'));
                $diff = $today - $yesterday;
                if ($diff > 0) {
                    $sub = ['text' => ErrorText::detail('dashboard_logins_compare_up', ['count' => (string) $diff]), 'tone' => 'up'];
                } elseif ($diff < 0) {
                    $sub = ['text' => ErrorText::detail('dashboard_logins_compare_down', ['count' => (string) abs($diff)]), 'tone' => 'down'];
                } else {
                    $sub = ['text' => ErrorText::detail('dashboard_logins_compare_same'), 'tone' => 'plain'];
                }
                $cards[] = [
                    'key' => 'logins_today',
                    'value' => $today,
                    'unit' => ErrorText::detail('dashboard_unit_person'),
                    'sub' => $sub,
                    'link' => '/system/login-log',
                    'error' => null,
                ];
            }

            return ApiOutcome::ok(['cards' => $cards], $requestId);
        });
    }

    public function todos(Request $request): Response
    {
        return $this->run($request, function (BizKernel $kernel, Request $request, string $requestId): array {
            $actor = $this->actor($kernel, $request);
            $limit = is_numeric($request->get('limit')) ? min(50, max(1, (int) $request->get('limit'))) : 5;
            $items = $this->todoItems($kernel, $actor);

            return ApiOutcome::ok(['items' => array_slice($items, 0, $limit), 'total' => count($items)], $requestId);
        });
    }

    public function allTodos(Request $request): Response
    {
        return $this->run($request, function (BizKernel $kernel, Request $request, string $requestId): array {
            $actor = $this->actor($kernel, $request);
            [$page, $pageSize] = $this->pageQuery($request);
            $items = $this->todoItems($kernel, $actor);
            $offset = ($page - 1) * $pageSize;

            return ApiOutcome::ok(['items' => array_slice($items, $offset, $pageSize), 'total' => count($items), 'page' => $page, 'page_size' => $pageSize], $requestId);
        });
    }

    public function charts(Request $request): Response
    {
        return $this->run($request, function (BizKernel $kernel, Request $request, string $requestId): array {
            $actor = $this->actor($kernel, $request);
            $range = $request->get('range');
            $days = $range === '90d' ? 90 : ($range === '30d' ? 30 : 7);
            $charts = [];
            if ($actor->can('system:login-log:index')) {
                $start = (new \DateTimeImmutable('today'))->modify('-' . ($days - 1) . ' days');
                $rows = $kernel->connection->fetchAllAssociative(
                    'SELECT DATE(login_time) AS day, COUNT(DISTINCT user_id) AS value FROM sand_system_login_log WHERE succeeded = true AND login_time >= ? GROUP BY DATE(login_time)',
                    [$start->format('Y-m-d 00:00:00')],
                );
                $counts = [];
                foreach ($rows as $row) {
                    $day = $this->day($row['day'] ?? null);
                    if ($day !== null) {
                        $counts[$day] = OrgSql::int($row['value'] ?? null);
                    }
                }
                $points = [];
                for ($index = 0; $index < $days; $index++) {
                    $day = $start->modify('+' . $index . ' days')->format('Y-m-d');
                    $points[] = ['day' => $day, 'value' => $counts[$day] ?? 0];
                }
                $charts[] = ['key' => 'login_trend', 'unit' => ErrorText::detail('dashboard_unit_person'), 'points' => $points];
            }

            return ApiOutcome::ok(['charts' => $charts], $requestId);
        });
    }

    public function activities(Request $request): Response
    {
        return $this->run($request, function (BizKernel $kernel, Request $request, string $requestId): array {
            $actor = $this->actor($kernel, $request);
            if (!$actor->can('system:audit-log:index')) {
                return ApiOutcome::ok(['items' => []], $requestId);
            }
            $limit = is_numeric($request->get('limit')) ? min(50, max(1, (int) $request->get('limit'))) : 10;
            $rows = $kernel->connection->fetchAllAssociative(
                'SELECT actor_name, action_text, target_label, create_time FROM sand_system_audit_log ORDER BY create_time DESC, id DESC LIMIT ?',
                [$limit],
            );
            $items = [];
            foreach ($rows as $row) {
                $items[] = [
                    'actor_name' => OrgSql::str($row['actor_name'] ?? null),
                    'action_text' => OrgSql::str($row['action_text'] ?? null),
                    'target_label' => is_string($row['target_label'] ?? null) && $row['target_label'] !== '' ? $row['target_label'] : null,
                    'create_time' => OrgSql::time($row['create_time'] ?? null),
                ];
            }

            return ApiOutcome::ok(['items' => $items], $requestId);
        });
    }

    public function notices(Request $request): Response
    {
        return $this->run($request, function (BizKernel $kernel, Request $request, string $requestId): array {
            $actor = $this->actor($kernel, $request);
            $dismissed = $this->dismissedNotices($kernel, $actor);
            $items = [];
            if (!in_array('ai-provider-missing', $dismissed, true) && $actor->can('sand_ai:provider:index')) {
                $orgId = $this->contexts->get()?->orgId;
                try {
                    $configured = $orgId === null || OrgSql::int($kernel->connection->fetchOne('SELECT COUNT(*) FROM sand_ai_org_config WHERE org_id = ? AND enabled = true', [$orgId])) > 0;
                } catch (Throwable) {
                    $configured = true;
                }
                if (!$configured) {
                    $items[] = [
                        'notice_key' => 'ai-provider-missing',
                        'level' => 'info',
                        'text_key' => 'aiProviderMissing',
                        'params' => null,
                        'action' => ['label_key' => 'goConnect', 'link' => '/plugin/sand-ai/provider'],
                    ];
                }
            }

            return ApiOutcome::ok(['items' => $items], $requestId);
        });
    }

    public function dismissNotice(Request $request, string $notice_key): Response
    {
        return $this->run($request, function (BizKernel $kernel, Request $request, string $requestId) use ($notice_key): array {
            $actor = $this->actor($kernel, $request);
            if (preg_match('/^[a-z0-9-]{1,64}$/', $notice_key) !== 1) {
                throw OrgException::invalid(['notice_key' => [ErrorText::detail('field_invalid')]]);
            }
            $dismissed = $this->dismissedNotices($kernel, $actor);
            if (!in_array($notice_key, $dismissed, true)) {
                $dismissed[] = $notice_key;
                $kernel->users->updatePreferences($actor->userId, ['dashboard_dismissed_notices' => $dismissed]);
            }

            return ApiOutcome::ok(['dismissed' => true], $requestId);
        });
    }

    public function shortcuts(Request $request): Response
    {
        return $this->run($request, function (BizKernel $kernel, Request $request, string $requestId): array {
            $actor = $this->actor($kernel, $request);

            return ApiOutcome::ok($this->shortcutPayload($kernel, $actor), $requestId);
        });
    }

    public function saveShortcuts(Request $request): Response
    {
        return $this->run($request, function (BizKernel $kernel, Request $request, string $requestId): array {
            $actor = $this->actor($kernel, $request);
            $body = RequestBody::parse($request);
            $raw = $body['menu_keys'] ?? [];
            if (!is_array($raw) || count($raw) > 8) {
                throw OrgException::invalid(['menu_keys' => [ErrorText::detail('field_invalid')]]);
            }
            $keys = [];
            foreach ($raw as $value) {
                if (!is_string($value) || preg_match('/^[a-z0-9:_-]{1,128}$/', $value) !== 1 || in_array($value, $keys, true)) {
                    throw OrgException::invalid(['menu_keys' => [ErrorText::detail('field_invalid')]]);
                }
                $keys[] = $value;
            }
            $map = $this->menuMap($kernel);
            foreach ($keys as $key) {
                if (!isset($map[$key])) {
                    throw OrgException::invalid(['menu_keys' => [ErrorText::detail('field_invalid')]]);
                }
            }
            $kernel->connection->transactional(function () use ($kernel, $actor, $keys): void {
                $kernel->connection->executeStatement('DELETE FROM sand_system_user_shortcut WHERE user_id = ?', [$actor->userId]);
                foreach ($keys as $sort => $key) {
                    $kernel->connection->executeStatement(
                        'INSERT INTO sand_system_user_shortcut (user_id, menu_key, sort) VALUES (?, ?, ?)',
                        [$actor->userId, $key, $sort],
                    );
                }
            });

            return ApiOutcome::ok($this->shortcutPayload($kernel, $actor), $requestId);
        });
    }

    public function resetShortcuts(Request $request): Response
    {
        return $this->run($request, function (BizKernel $kernel, Request $request, string $requestId): array {
            $actor = $this->actor($kernel, $request);
            $kernel->connection->executeStatement('DELETE FROM sand_system_user_shortcut WHERE user_id = ?', [$actor->userId]);

            return ApiOutcome::ok($this->shortcutPayload($kernel, $actor), $requestId);
        });
    }

    public function reportVisits(Request $request): Response
    {
        return $this->run($request, function (BizKernel $kernel, Request $request, string $requestId): array {
            $actor = $this->actor($kernel, $request);
            $body = RequestBody::parse($request);
            $raw = $body['menu_keys'] ?? [];
            if (!is_array($raw)) {
                throw OrgException::invalid(['menu_keys' => [ErrorText::detail('field_invalid')]]);
            }
            $keys = [];
            foreach ($raw as $value) {
                if (is_string($value) && preg_match('/^[a-z0-9:_-]{1,128}$/', $value) === 1 && !in_array($value, $keys, true)) {
                    $keys[] = $value;
                }
            }
            $mysql = SqlDialect::fromConnection($kernel->connection)->isMysql();
            foreach (array_slice($keys, 0, 20) as $key) {
                if ($mysql) {
                    $kernel->connection->executeStatement(
                        'INSERT INTO sand_system_page_visit_daily (user_id, menu_key, visit_date, visit_count) VALUES (?, ?, CURRENT_DATE, 1) AS new ON DUPLICATE KEY UPDATE visit_count = visit_count + 1',
                        [$actor->userId, $key],
                    );
                } else {
                    $kernel->connection->executeStatement(
                        'INSERT INTO sand_system_page_visit_daily (user_id, menu_key, visit_date, visit_count) VALUES (?, ?, CURRENT_DATE, 1) ON CONFLICT (user_id, menu_key, visit_date) DO UPDATE SET visit_count = sand_system_page_visit_daily.visit_count + 1',
                        [$actor->userId, $key],
                    );
                }
            }

            return ApiOutcome::ok(['recorded' => true], $requestId);
        });
    }

    /** @return list<array<string, mixed>> */
    private function todoItems(BizKernel $kernel, OrgActor $actor): array
    {
        if (!$actor->can('system:task:index')) {
            return [];
        }
        $items = [];
        $failed = OrgSql::int($kernel->connection->fetchOne("SELECT COUNT(*) FROM sand_system_task_run WHERE state = 'failed'"));
        if ($failed > 0) {
            $items[] = [
                'source_key' => 'task',
                'source_label' => ErrorText::detail('dashboard_source_task'),
                'title' => ErrorText::detail('dashboard_todo_failed_tasks', ['count' => (string) $failed]),
                'create_time' => (new \DateTimeImmutable())->format(DATE_ATOM),
                'overdue' => true,
                'link' => '/ops/task-center',
            ];
        }
        $queued = OrgSql::int($kernel->connection->fetchOne("SELECT COUNT(*) FROM sand_system_task_run WHERE state = 'queued'"));
        if ($queued > 0) {
            $items[] = [
                'source_key' => 'task',
                'source_label' => ErrorText::detail('dashboard_source_task'),
                'title' => ErrorText::detail('dashboard_todo_queued_tasks', ['count' => (string) $queued]),
                'create_time' => (new \DateTimeImmutable())->format(DATE_ATOM),
                'overdue' => false,
                'link' => '/ops/task-center',
            ];
        }

        return $items;
    }

    /** @return array{mode: string, items: list<array<string, mixed>>} */
    private function shortcutPayload(BizKernel $kernel, OrgActor $actor): array
    {
        $map = $this->menuMap($kernel);
        $manual = $kernel->connection->fetchFirstColumn(
            'SELECT menu_key FROM sand_system_user_shortcut WHERE user_id = ? ORDER BY sort, menu_key',
            [$actor->userId],
        );
        if ($manual !== []) {
            $items = [];
            foreach ($manual as $key) {
                if (is_string($key) && isset($map[$key])) {
                    $items[] = $map[$key];
                }
            }

            return ['mode' => 'manual', 'items' => $items];
        }
        $visitStart = SqlDialect::fromConnection($kernel->connection)->isMysql() ? 'CURRENT_DATE - INTERVAL 35 DAY' : "CURRENT_DATE - INTERVAL '35 days'";
        $keys = $kernel->connection->fetchFirstColumn(
            'SELECT menu_key FROM sand_system_page_visit_daily WHERE user_id = ? AND visit_date >= ' . $visitStart . ' GROUP BY menu_key ORDER BY SUM(visit_count) DESC, menu_key LIMIT 8',
            [$actor->userId],
        );
        if ($keys === []) {
            $keys = array_slice(array_keys($map), 0, 8);
        }
        $items = [];
        foreach ($keys as $key) {
            if (is_string($key) && isset($map[$key])) {
                $items[] = $map[$key];
                if (count($items) >= 8) {
                    break;
                }
            }
        }

        return ['mode' => 'auto', 'items' => $items];
    }

    /** @return array<string, array{menu_key: string, title: string, icon: ?string, link: string}> */
    private function menuMap(BizKernel $kernel): array
    {
        $map = [];
        $walk = function (array $nodes) use (&$walk, &$map): void {
            foreach ($nodes as $node) {
                if (!is_array($node)) {
                    continue;
                }
                $key = $node['key'] ?? null;
                if (is_string($key)) {
                    $path = is_string($node['path'] ?? null) ? $node['path'] : null;
                    $url = is_string($node['url'] ?? null) ? $node['url'] : null;
                    if ($path !== null || $url !== null) {
                        $map[$key] = [
                            'menu_key' => $key,
                            'title' => is_string($node['title'] ?? null) ? $node['title'] : $key,
                            'icon' => is_string($node['icon'] ?? null) ? $node['icon'] : null,
                            'link' => $path !== null ? $path : (string) $url,
                        ];
                    }
                }
                $children = $node['children'] ?? [];
                if (is_array($children)) {
                    $walk->__invoke($children);
                }
            }
        };
        $walk->__invoke($kernel->menus->loadTree(null, null)['items']);

        return $map;
    }

    /** @return list<string> */
    private function dismissedNotices(BizKernel $kernel, OrgActor $actor): array
    {
        $preferences = $kernel->users->preferences($actor->userId);
        $raw = $preferences['dashboard_dismissed_notices'] ?? [];
        if (!is_array($raw)) {
            return [];
        }
        $items = [];
        foreach ($raw as $value) {
            if (is_string($value) && preg_match('/^[a-z0-9-]{1,64}$/', $value) === 1) {
                $items[] = $value;
            }
        }

        return array_values(array_unique($items));
    }

    private function actor(BizKernel $kernel, Request $request): OrgActor
    {
        $actor = $kernel->principal->resolve($request);
        if ($actor === null) {
            throw OrgException::unauthenticated();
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

    private function day(mixed $value): ?string
    {
        if ($value instanceof \DateTimeInterface) {
            return $value->format('Y-m-d');
        }
        if (!is_string($value) || $value === '') {
            return null;
        }

        return substr($value, 0, 10);
    }

    /** @param \Closure(BizKernel, Request, string): array{status: int, body: array<string, mixed>} $work */
    private function run(Request $request, \Closure $work): Response
    {
        $requestId = $this->contexts->ensure($request)->requestId;
        try {
            $kernel = BizKernel::fromWebman();
            if ($kernel === null) {
                return $this->send(ApiOutcome::fail(500, ErrorCodeRegistry::INTERNAL_ERROR, '系统出了点问题，请稍后再试', [], $requestId));
            }

            /** @var array{status: int, body: array<string, mixed>} $outcome */
            $outcome = $work->__invoke($kernel, $request, $requestId);

            return $this->send($outcome);
        } catch (OrgException $error) {
            return $this->send(ApiOutcome::fail($error->status, $error->errorCode, $error->getMessage(), $error->fields, $requestId));
        } catch (Throwable $error) {
            error_log('DashboardController 异常 ' . $error::class . ': ' . $error->getMessage());

            return $this->send(ApiOutcome::fail(500, ErrorCodeRegistry::INTERNAL_ERROR, '系统出了点问题，请稍后再试', [], $requestId));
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
