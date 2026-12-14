<?php

declare(strict_types=1);

// <contract-generated> 本文件由 tools/contract-build 生成，请勿手改；
// 改了会在契约一致性门禁（tools/contract-build --check）被打回。
// 源: contract/openapi.yaml
// 源哈希: sha256:438bec593a2c4282f6b18a7033322e9acea1a4ee028384d3bb04cc79ae7e9591
// 生成器: contract-build v1

namespace Sandadmin\Tests\Contract\Generated;

use PHPUnit\Framework\TestCase;
use Sandadmin\Contract\Generated\McpToolRegistry;
use Sandadmin\Tests\Contract\ContractAssertions;

/** 整表断言：契约可解析、零冲突、路由表完整、哨兵段完好、工具已登记。 */
final class ContractSurfaceTest extends TestCase
{
    public function testContractParsesClean(): void
    {
        $doc = ContractAssertions::parseHostDoc();
        self::assertSame([], $doc['problems'], implode("\n", $doc['problems']));
    }

    public function testNoConflicts(): void
    {
        $result = ContractAssertions::collectAllDocs();
        self::assertSame([], $result['problems'], implode("\n", $result['problems']));
        self::assertSame([], $result['conflicts'], implode("\n", $result['conflicts']));
    }

    public function testRouteTableComplete(): void
    {
        $expected = [
            'GET /health/live',
            'GET /health/ready',
            'GET /health/release',
            'POST /api/admin/mcp',
            'GET /health/metrics',
            'POST /api/admin/v1/files',
            'GET /api/admin/v1/files',
            'POST /api/admin/v1/file-upload-sessions',
            'GET /api/admin/v1/file-upload-sessions/{upload_session_id}',
            'DELETE /api/admin/v1/file-upload-sessions/{upload_session_id}',
            'PUT /api/admin/v1/file-upload-sessions/{upload_session_id}/chunks/{chunk_index}',
            'POST /api/admin/v1/file-upload-sessions/{upload_session_id}/complete',
            'GET /api/admin/v1/files/{file_id}',
            'DELETE /api/admin/v1/files/{file_id}',
            'POST /api/admin/v1/files/{file_id}/temporary-url',
            'GET /api/admin/v1/file-objects/download',
            'GET /api/admin/v1/files/{file_id}/download',
            'POST /api/admin/v1/files/cleanup',
            'GET /api/admin/v1/tasks',
            'GET /api/admin/v1/tasks/{task_id}',
            'GET /api/admin/v1/tasks/{task_id}/download',
            'GET /api/admin/v1/me/announcements/popup',
            'GET /api/admin/v1/announcements',
            'POST /api/admin/v1/announcements',
            'GET /api/admin/v1/announcements/{announcement_id}',
            'PUT /api/admin/v1/announcements/{announcement_id}',
            'DELETE /api/admin/v1/announcements/{announcement_id}',
            'POST /api/admin/v1/announcements/{announcement_id}/publish',
            'POST /api/admin/v1/announcements/{announcement_id}/revoke',
            'POST /api/admin/v1/announcements/{announcement_id}/read',
            'GET /api/admin/v1/announcements/{announcement_id}/read-stats',
            'GET /api/admin/v1/notifications/unread-count',
            'POST /api/admin/v1/notifications/read-all',
            'POST /api/admin/v1/notifications/read',
            'GET /api/admin/v1/notifications',
            'POST /api/admin/v1/notifications/{notification_id}/read',
            'GET /api/admin/v1/lifecycle-requests/{request_id}',
            'GET /api/admin/v1/auth/recovery/capability',
            'POST /api/admin/v1/auth/recovery/email-links',
            'POST /api/admin/v1/auth/recovery/sms-codes',
            'POST /api/admin/v1/auth/recovery/verifications',
            'POST /api/admin/v1/auth/recovery/password',
            'GET /api/auth/captcha',
            'POST /api/auth/captcha/verify',
            'POST /api/auth/login',
            'POST /api/auth/logout',
            'GET /api/auth/password/policy',
            'POST /api/auth/password/force-change',
            'GET /api/me/preferences',
            'PUT /api/me/preferences',
            'GET /api/admin/v1/auth/captcha',
            'POST /api/admin/v1/auth/captcha/verify',
            'POST /api/admin/v1/auth/login',
            'POST /api/admin/v1/auth/refresh',
            'POST /api/admin/v1/auth/logout',
            'GET /api/admin/v1/me/sessions',
            'DELETE /api/admin/v1/me/sessions',
            'DELETE /api/admin/v1/me/sessions/{session_id}',
            'GET /api/admin/v1/me/mfa',
            'DELETE /api/admin/v1/me/mfa',
            'POST /api/admin/v1/me/mfa/enrollments',
            'POST /api/admin/v1/me/mfa/enrollments/confirm',
            'POST /api/admin/v1/me/mfa/recovery-codes',
            'POST /api/admin/v1/auth/sudo',
            'GET /api/admin/v1/auth/password-policy',
            'POST /api/admin/v1/auth/password/change',
            'GET /api/admin/v1/me',
            'GET /api/admin/v1/me/profile',
            'PUT /api/admin/v1/me/profile',
            'GET /api/admin/v1/me/menus',
            'GET /api/admin/v1/menus/tree',
            'POST /api/admin/v1/menus/groups',
            'POST /api/admin/v1/menus/links',
            'POST /api/admin/v1/menus/reset',
            'PATCH /api/admin/v1/menus/{menu_key}',
            'DELETE /api/admin/v1/menus/{menu_key}',
            'POST /api/admin/v1/menus/{menu_key}/move',
            'PUT /api/admin/v1/menus/{menu_key}/visible',
            'GET /api/admin/v1/ai/conversations',
            'POST /api/admin/v1/ai/conversations',
            'GET /api/admin/v1/ai/conversations/{conversation_id}/messages',
            'POST /api/admin/v1/ai/conversations/{conversation_id}/messages/stream',
            'POST /api/admin/v1/ai/conversations/{conversation_id}/context/clear',
            'POST /api/admin/v1/ai/conversations/{conversation_id}/actions',
            'GET /api/admin/v1/ops/config-transfers/exports',
            'POST /api/admin/v1/ops/config-transfers/exports',
            'GET /api/admin/v1/ops/config-transfers/exports/{task_id}/download',
            'POST /api/admin/v1/ops/config-transfers/imports/precheck',
            'POST /api/admin/v1/ops/config-transfers/imports/{batch_id}/confirm',
            'GET /api/admin/v1/ops/plugins/installed',
            'GET /api/admin/v1/ops/plugins/dependency-matrix',
            'POST /api/admin/v1/ops/plugins/{code}/enable',
            'POST /api/admin/v1/ops/plugins/{code}/disable',
            'GET /api/admin/v1/ops/open-platform/api-keys',
            'POST /api/admin/v1/ops/open-platform/api-keys',
            'POST /api/admin/v1/ops/open-platform/api-keys/{key_id}/rotate',
            'POST /api/admin/v1/ops/open-platform/api-keys/{key_id}/revoke',
            'GET /api/admin/v1/ops/open-platform/webhook-deliveries',
            'GET /api/admin/v1/ops/task-runs',
            'GET /api/admin/v1/ops/task-runs/{task_id}/logs',
            'POST /api/admin/v1/ops/task-runs/{task_id}/retry',
            'GET /api/admin/v1/ops/schedules',
            'GET /api/admin/v1/schedules',
            'GET /api/admin/v1/schedules/{code}/runs',
            'GET /api/admin/v1/service-monitor',
            'GET /api/admin/v1/system/configs',
            'POST /api/admin/v1/system/configs',
            'GET /api/admin/v1/system/configs/{config_id}',
            'PUT /api/admin/v1/system/configs/{config_id}',
            'DELETE /api/admin/v1/system/configs/{config_id}',
            'GET /api/admin/v1/settings/appearance',
            'PUT /api/admin/v1/settings/appearance',
            'GET /api/admin/v1/login-logs',
            'GET /api/admin/v1/online-users',
            'GET /api/admin/v1/audit-logs',
            'GET /api/admin/v1/audit-logs/module-options',
            'GET /api/admin/v1/dashboard/onboarding',
            'GET /api/admin/v1/dashboard/summary',
            'GET /api/admin/v1/dashboard/todos/all',
            'GET /api/admin/v1/dashboard/todos',
            'GET /api/admin/v1/dashboard/charts',
            'GET /api/admin/v1/dashboard/activities',
            'GET /api/admin/v1/dashboard/notices',
            'POST /api/admin/v1/dashboard/notices/{notice_key}/dismiss',
            'POST /api/admin/v1/dashboard/visits',
            'GET /api/admin/v1/dashboard/shortcuts',
            'PUT /api/admin/v1/dashboard/shortcuts',
            'DELETE /api/admin/v1/dashboard/shortcuts',
            'GET /api/admin/v1/users',
            'POST /api/admin/v1/users',
            'POST /api/admin/v1/users/export',
            'GET /api/admin/v1/users/{user_id}',
            'PUT /api/admin/v1/users/{user_id}',
            'DELETE /api/admin/v1/users/{user_id}',
            'PUT /api/admin/v1/users/{user_id}/status',
            'GET /api/admin/v1/users/{user_id}/disable-check',
            'POST /api/admin/v1/users/{user_id}/reset-password',
            'DELETE /api/admin/v1/users/{user_id}/mfa',
            'PUT /api/admin/v1/users/{user_id}/roles',
            'POST /api/admin/v1/org/context',
            'GET /api/admin/v1/orgs',
            'POST /api/admin/v1/orgs',
            'GET /api/admin/v1/orgs/{org_id}',
            'PUT /api/admin/v1/orgs/{org_id}',
            'DELETE /api/admin/v1/orgs/{org_id}',
            'GET /api/admin/v1/orgs/{org_id}/members',
            'POST /api/admin/v1/orgs/{org_id}/members',
            'DELETE /api/admin/v1/orgs/{org_id}/members/{user_id}',
            'GET /api/admin/v1/org/user-options',
            'GET /api/admin/v1/org/dept-options',
            'GET /api/admin/v1/depts/tree',
            'POST /api/admin/v1/depts',
            'PUT /api/admin/v1/depts/{dept_id}',
            'DELETE /api/admin/v1/depts/{dept_id}',
            'GET /api/admin/v1/depts/{dept_id}/delete-check',
            'GET /api/admin/v1/roles',
            'POST /api/admin/v1/roles',
            'GET /api/admin/v1/roles/{role_id}',
            'PUT /api/admin/v1/roles/{role_id}',
            'DELETE /api/admin/v1/roles/{role_id}',
            'POST /api/admin/v1/roles/{role_id}/copy',
            'PUT /api/admin/v1/roles/{role_id}/status',
            'GET /api/admin/v1/roles/{role_id}/permissions',
            'PUT /api/admin/v1/roles/{role_id}/permissions',
            'GET /api/admin/v1/roles/{role_id}/members',
            'POST /api/admin/v1/roles/{role_id}/members',
            'DELETE /api/admin/v1/roles/{role_id}/members/{user_id}',
            'GET /api/admin/v1/permission-tree',
            'GET /api/admin/v1/posts',
            'POST /api/admin/v1/posts',
            'PUT /api/admin/v1/posts/{post_id}',
            'DELETE /api/admin/v1/posts/{post_id}',
            'GET /api/admin/v1/dicts',
            'POST /api/admin/v1/dicts',
            'GET /api/admin/v1/dicts/{type_id}',
            'PUT /api/admin/v1/dicts/{type_id}',
            'DELETE /api/admin/v1/dicts/{type_id}',
            'POST /api/admin/v1/dicts/{type_id}/items',
            'PUT /api/admin/v1/dicts/items/sort',
            'PUT /api/admin/v1/dicts/items/{item_id}',
            'DELETE /api/admin/v1/dicts/items/{item_id}',
            'PUT /api/admin/v1/dicts/items/{item_id}/status',
            'GET /api/admin/v1/plugins/overview',
            'GET /api/admin/v1/plugins/market',
            'GET /api/admin/v1/plugins/installed',
            'POST /api/admin/v1/plugins/upgrade-all',
            'POST /api/admin/v1/plugins/upload',
            'GET /api/admin/v1/plugins/{plugin_code}',
            'POST /api/admin/v1/plugins/{plugin_code}/install',
            'POST /api/admin/v1/plugins/{plugin_code}/upgrade',
            'POST /api/admin/v1/plugins/{plugin_code}/uninstall',
            'GET /api/admin/v1/system/update/status',
            'POST /api/admin/v1/system/update/upload',
            'POST /api/admin/v1/system/update/check',
            'GET /api/admin/v1/system/update/probe',
            'POST /api/admin/v1/system/update/start',
            'PUT /api/admin/v1/scheduled-tasks/{code}',
        ];
        $actual = ContractAssertions::listGeneratedRoutes();
        foreach ($expected as $route) {
            self::assertArrayHasKey($route, $actual, "路由 {$route} 不在 route.generated.php");
        }
        self::assertCount(count($expected), $actual, 'route.generated.php 路由数与契约不一致');
    }

    public function testRouteShellIntact(): void
    {
        // 哨兵结构断言归 tools/check-dev-refs.php（构建器不感知哨兵）
        require_once ContractAssertions::repoRoot() . '/tools/check-dev-refs.php';
        self::assertSame([], \checkRouteShell(ContractAssertions::repoRoot()));
    }

    public function testMcpToolsDeclared(): void
    {
        $names = [];
        foreach (McpToolRegistry::specs() as $spec) {
            $names[] = $spec['name'];
        }
        sort($names);
        $expected = [
            'dev_inspect_routes',
            'dev_recent_errors',
            'dev_run_phpunit',
            'dev_run_pre_merge',
        ];
        sort($expected);
        self::assertSame($expected, $names);
    }
}
