<?php

declare(strict_types=1);

// <contract-generated> 本文件由 tools/contract-build 生成，请勿手改；
// 改了会在契约一致性门禁（tools/contract-build --check）被打回。
// 源: contract/openapi.yaml
// 源哈希: sha256:92275278a367a78dfde9be9d25235f984dba6a091dd32acd2c5667472ed9f6ad
// 生成器: contract-build v1

namespace Sandadmin\Contract\Generated;

/**
 * 路由元数据注册表：与 route.generated.php 同一份契约源。
 * 查找在路由分发前完成；{} 参数段按单段通配匹配，不执行控制器。
 */
final class RouteMetadataRegistry
{
    /** @var list<array{method: string, path: string, operation_id: string, permission_kind: string, permission_codes: list<string>}> */
    public const OPERATIONS = [
        [
            'method' => 'GET',
            'path' => '/health/live',
            'operation_id' => 'healthLive',
            'permission_kind' => 'public',
            'permission_codes' => [

            ],
        ],
        [
            'method' => 'GET',
            'path' => '/health/ready',
            'operation_id' => 'healthReady',
            'permission_kind' => 'public',
            'permission_codes' => [

            ],
        ],
        [
            'method' => 'GET',
            'path' => '/health/release',
            'operation_id' => 'healthRelease',
            'permission_kind' => 'public',
            'permission_codes' => [

            ],
        ],
        [
            'method' => 'POST',
            'path' => '/api/admin/mcp',
            'operation_id' => 'mcpInvoke',
            'permission_kind' => 'public',
            'permission_codes' => [

            ],
        ],
        [
            'method' => 'GET',
            'path' => '/health/metrics',
            'operation_id' => 'metricsIndex',
            'permission_kind' => 'public',
            'permission_codes' => [

            ],
        ],
        [
            'method' => 'POST',
            'path' => '/api/admin/v1/files',
            'operation_id' => 'filesStore',
            'permission_kind' => 'authenticated',
            'permission_codes' => [

            ],
        ],
        [
            'method' => 'GET',
            'path' => '/api/admin/v1/files',
            'operation_id' => 'filesIndex',
            'permission_kind' => 'single',
            'permission_codes' => [
                'system:file:index',
            ],
        ],
        [
            'method' => 'POST',
            'path' => '/api/admin/v1/file-upload-sessions',
            'operation_id' => 'fileUploadSessionsStore',
            'permission_kind' => 'authenticated',
            'permission_codes' => [

            ],
        ],
        [
            'method' => 'GET',
            'path' => '/api/admin/v1/file-upload-sessions/{upload_session_id}',
            'operation_id' => 'fileUploadSessionsShow',
            'permission_kind' => 'authenticated',
            'permission_codes' => [

            ],
        ],
        [
            'method' => 'DELETE',
            'path' => '/api/admin/v1/file-upload-sessions/{upload_session_id}',
            'operation_id' => 'fileUploadSessionsAbort',
            'permission_kind' => 'authenticated',
            'permission_codes' => [

            ],
        ],
        [
            'method' => 'PUT',
            'path' => '/api/admin/v1/file-upload-sessions/{upload_session_id}/chunks/{chunk_index}',
            'operation_id' => 'fileUploadSessionsWriteChunk',
            'permission_kind' => 'authenticated',
            'permission_codes' => [

            ],
        ],
        [
            'method' => 'POST',
            'path' => '/api/admin/v1/file-upload-sessions/{upload_session_id}/complete',
            'operation_id' => 'fileUploadSessionsComplete',
            'permission_kind' => 'authenticated',
            'permission_codes' => [

            ],
        ],
        [
            'method' => 'GET',
            'path' => '/api/admin/v1/files/{file_id}',
            'operation_id' => 'filesShow',
            'permission_kind' => 'single',
            'permission_codes' => [
                'system:file:index',
            ],
        ],
        [
            'method' => 'DELETE',
            'path' => '/api/admin/v1/files/{file_id}',
            'operation_id' => 'filesDestroy',
            'permission_kind' => 'single',
            'permission_codes' => [
                'system:file:delete',
            ],
        ],
        [
            'method' => 'POST',
            'path' => '/api/admin/v1/files/{file_id}/temporary-url',
            'operation_id' => 'filesTemporaryUrl',
            'permission_kind' => 'authenticated',
            'permission_codes' => [

            ],
        ],
        [
            'method' => 'GET',
            'path' => '/api/admin/v1/file-objects/download',
            'operation_id' => 'fileObjectsDownload',
            'permission_kind' => 'public',
            'permission_codes' => [

            ],
        ],
        [
            'method' => 'GET',
            'path' => '/api/admin/v1/files/{file_id}/download',
            'operation_id' => 'filesDownload',
            'permission_kind' => 'authenticated',
            'permission_codes' => [

            ],
        ],
        [
            'method' => 'POST',
            'path' => '/api/admin/v1/files/cleanup',
            'operation_id' => 'filesCleanup',
            'permission_kind' => 'single',
            'permission_codes' => [
                'system:file:cleanup',
            ],
        ],
        [
            'method' => 'GET',
            'path' => '/api/admin/v1/tasks',
            'operation_id' => 'tasksIndex',
            'permission_kind' => 'authenticated',
            'permission_codes' => [

            ],
        ],
        [
            'method' => 'GET',
            'path' => '/api/admin/v1/tasks/{task_id}',
            'operation_id' => 'tasksShow',
            'permission_kind' => 'authenticated',
            'permission_codes' => [

            ],
        ],
        [
            'method' => 'GET',
            'path' => '/api/admin/v1/tasks/{task_id}/download',
            'operation_id' => 'tasksDownload',
            'permission_kind' => 'authenticated',
            'permission_codes' => [

            ],
        ],
        [
            'method' => 'GET',
            'path' => '/api/admin/v1/me/announcements/popup',
            'operation_id' => 'announcementsPopup',
            'permission_kind' => 'authenticated',
            'permission_codes' => [

            ],
        ],
        [
            'method' => 'GET',
            'path' => '/api/admin/v1/announcements',
            'operation_id' => 'announcementsIndex',
            'permission_kind' => 'single',
            'permission_codes' => [
                'system:announcement:index',
            ],
        ],
        [
            'method' => 'POST',
            'path' => '/api/admin/v1/announcements',
            'operation_id' => 'announcementsStore',
            'permission_kind' => 'single',
            'permission_codes' => [
                'system:announcement:create',
            ],
        ],
        [
            'method' => 'GET',
            'path' => '/api/admin/v1/announcements/{announcement_id}',
            'operation_id' => 'announcementsShow',
            'permission_kind' => 'single',
            'permission_codes' => [
                'system:announcement:index',
            ],
        ],
        [
            'method' => 'PUT',
            'path' => '/api/admin/v1/announcements/{announcement_id}',
            'operation_id' => 'announcementsUpdate',
            'permission_kind' => 'single',
            'permission_codes' => [
                'system:announcement:update',
            ],
        ],
        [
            'method' => 'DELETE',
            'path' => '/api/admin/v1/announcements/{announcement_id}',
            'operation_id' => 'announcementsDestroy',
            'permission_kind' => 'single',
            'permission_codes' => [
                'system:announcement:delete',
            ],
        ],
        [
            'method' => 'POST',
            'path' => '/api/admin/v1/announcements/{announcement_id}/publish',
            'operation_id' => 'announcementsPublish',
            'permission_kind' => 'single',
            'permission_codes' => [
                'system:announcement:publish',
            ],
        ],
        [
            'method' => 'POST',
            'path' => '/api/admin/v1/announcements/{announcement_id}/revoke',
            'operation_id' => 'announcementsRevoke',
            'permission_kind' => 'single',
            'permission_codes' => [
                'system:announcement:revoke',
            ],
        ],
        [
            'method' => 'POST',
            'path' => '/api/admin/v1/announcements/{announcement_id}/read',
            'operation_id' => 'announcementsMarkRead',
            'permission_kind' => 'authenticated',
            'permission_codes' => [

            ],
        ],
        [
            'method' => 'GET',
            'path' => '/api/admin/v1/announcements/{announcement_id}/read-stats',
            'operation_id' => 'announcementsReadStats',
            'permission_kind' => 'single',
            'permission_codes' => [
                'system:announcement:index',
            ],
        ],
        [
            'method' => 'GET',
            'path' => '/api/admin/v1/notifications/unread-count',
            'operation_id' => 'notificationsUnreadCount',
            'permission_kind' => 'authenticated',
            'permission_codes' => [

            ],
        ],
        [
            'method' => 'POST',
            'path' => '/api/admin/v1/notifications/read-all',
            'operation_id' => 'notificationsMarkAllRead',
            'permission_kind' => 'authenticated',
            'permission_codes' => [

            ],
        ],
        [
            'method' => 'POST',
            'path' => '/api/admin/v1/notifications/read',
            'operation_id' => 'notificationsMarkManyRead',
            'permission_kind' => 'authenticated',
            'permission_codes' => [

            ],
        ],
        [
            'method' => 'GET',
            'path' => '/api/admin/v1/notifications',
            'operation_id' => 'notificationsIndex',
            'permission_kind' => 'authenticated',
            'permission_codes' => [

            ],
        ],
        [
            'method' => 'POST',
            'path' => '/api/admin/v1/notifications/{notification_id}/read',
            'operation_id' => 'notificationsMarkRead',
            'permission_kind' => 'authenticated',
            'permission_codes' => [

            ],
        ],
        [
            'method' => 'GET',
            'path' => '/api/admin/v1/lifecycle-requests/{request_id}',
            'operation_id' => 'lifecycleShow',
            'permission_kind' => 'authenticated',
            'permission_codes' => [

            ],
        ],
        [
            'method' => 'GET',
            'path' => '/api/admin/v1/auth/recovery/capability',
            'operation_id' => 'authRecoveryCapability',
            'permission_kind' => 'public',
            'permission_codes' => [

            ],
        ],
        [
            'method' => 'POST',
            'path' => '/api/admin/v1/auth/recovery/email-links',
            'operation_id' => 'authRecoveryEmailLink',
            'permission_kind' => 'public',
            'permission_codes' => [

            ],
        ],
        [
            'method' => 'POST',
            'path' => '/api/admin/v1/auth/recovery/sms-codes',
            'operation_id' => 'authRecoverySmsCode',
            'permission_kind' => 'public',
            'permission_codes' => [

            ],
        ],
        [
            'method' => 'POST',
            'path' => '/api/admin/v1/auth/recovery/verifications',
            'operation_id' => 'authRecoveryVerification',
            'permission_kind' => 'public',
            'permission_codes' => [

            ],
        ],
        [
            'method' => 'POST',
            'path' => '/api/admin/v1/auth/recovery/password',
            'operation_id' => 'authRecoveryPassword',
            'permission_kind' => 'public',
            'permission_codes' => [

            ],
        ],
        [
            'method' => 'GET',
            'path' => '/api/admin/v1/me/mfa',
            'operation_id' => 'mfaStatus',
            'permission_kind' => 'authenticated',
            'permission_codes' => [

            ],
        ],
        [
            'method' => 'DELETE',
            'path' => '/api/admin/v1/me/mfa',
            'operation_id' => 'mfaDestroy',
            'permission_kind' => 'authenticated',
            'permission_codes' => [

            ],
        ],
        [
            'method' => 'POST',
            'path' => '/api/admin/v1/me/mfa/enrollments',
            'operation_id' => 'mfaEnrollmentStart',
            'permission_kind' => 'authenticated',
            'permission_codes' => [

            ],
        ],
        [
            'method' => 'POST',
            'path' => '/api/admin/v1/me/mfa/enrollments/confirm',
            'operation_id' => 'mfaEnrollmentConfirm',
            'permission_kind' => 'authenticated',
            'permission_codes' => [

            ],
        ],
        [
            'method' => 'POST',
            'path' => '/api/admin/v1/me/mfa/recovery-codes',
            'operation_id' => 'mfaRecoveryCodesReplace',
            'permission_kind' => 'authenticated',
            'permission_codes' => [

            ],
        ],
        [
            'method' => 'POST',
            'path' => '/api/admin/v1/auth/sudo',
            'operation_id' => 'authSudoVerify',
            'permission_kind' => 'authenticated',
            'permission_codes' => [

            ],
        ],
        [
            'method' => 'GET',
            'path' => '/api/admin/v1/auth/password-policy',
            'operation_id' => 'authPasswordPolicy',
            'permission_kind' => 'authenticated',
            'permission_codes' => [

            ],
        ],
        [
            'method' => 'POST',
            'path' => '/api/admin/v1/auth/password/change',
            'operation_id' => 'authChangePassword',
            'permission_kind' => 'authenticated',
            'permission_codes' => [

            ],
        ],
        [
            'method' => 'GET',
            'path' => '/api/admin/v1/me',
            'operation_id' => 'meShow',
            'permission_kind' => 'authenticated',
            'permission_codes' => [

            ],
        ],
        [
            'method' => 'GET',
            'path' => '/api/admin/v1/me/profile',
            'operation_id' => 'meProfile',
            'permission_kind' => 'authenticated',
            'permission_codes' => [

            ],
        ],
        [
            'method' => 'PUT',
            'path' => '/api/admin/v1/me/profile',
            'operation_id' => 'meUpdateProfile',
            'permission_kind' => 'authenticated',
            'permission_codes' => [

            ],
        ],
        [
            'method' => 'GET',
            'path' => '/api/admin/v1/me/menus',
            'operation_id' => 'meMenus',
            'permission_kind' => 'authenticated',
            'permission_codes' => [

            ],
        ],
        [
            'method' => 'GET',
            'path' => '/api/admin/v1/menus/tree',
            'operation_id' => 'menusTree',
            'permission_kind' => 'single',
            'permission_codes' => [
                'system:menu:index',
            ],
        ],
        [
            'method' => 'POST',
            'path' => '/api/admin/v1/menus/groups',
            'operation_id' => 'menusStoreGroup',
            'permission_kind' => 'single',
            'permission_codes' => [
                'system:menu:create',
            ],
        ],
        [
            'method' => 'POST',
            'path' => '/api/admin/v1/menus/links',
            'operation_id' => 'menusStoreLink',
            'permission_kind' => 'single',
            'permission_codes' => [
                'system:menu:create',
            ],
        ],
        [
            'method' => 'POST',
            'path' => '/api/admin/v1/menus/reset',
            'operation_id' => 'menusReset',
            'permission_kind' => 'single',
            'permission_codes' => [
                'system:menu:reset',
            ],
        ],
        [
            'method' => 'PATCH',
            'path' => '/api/admin/v1/menus/{menu_key}',
            'operation_id' => 'menusUpdate',
            'permission_kind' => 'single',
            'permission_codes' => [
                'system:menu:update',
            ],
        ],
        [
            'method' => 'DELETE',
            'path' => '/api/admin/v1/menus/{menu_key}',
            'operation_id' => 'menusDestroy',
            'permission_kind' => 'single',
            'permission_codes' => [
                'system:menu:delete',
            ],
        ],
        [
            'method' => 'POST',
            'path' => '/api/admin/v1/menus/{menu_key}/move',
            'operation_id' => 'menusMove',
            'permission_kind' => 'single',
            'permission_codes' => [
                'system:menu:update',
            ],
        ],
        [
            'method' => 'PUT',
            'path' => '/api/admin/v1/menus/{menu_key}/visible',
            'operation_id' => 'menusVisible',
            'permission_kind' => 'single',
            'permission_codes' => [
                'system:menu:update',
            ],
        ],
        [
            'method' => 'GET',
            'path' => '/api/admin/v1/dashboard/onboarding',
            'operation_id' => 'dashboardOnboarding',
            'permission_kind' => 'authenticated',
            'permission_codes' => [

            ],
        ],
        [
            'method' => 'GET',
            'path' => '/api/admin/v1/dashboard/summary',
            'operation_id' => 'dashboardSummary',
            'permission_kind' => 'authenticated',
            'permission_codes' => [

            ],
        ],
        [
            'method' => 'GET',
            'path' => '/api/admin/v1/dashboard/todos/all',
            'operation_id' => 'dashboardAllTodos',
            'permission_kind' => 'authenticated',
            'permission_codes' => [

            ],
        ],
        [
            'method' => 'GET',
            'path' => '/api/admin/v1/dashboard/todos',
            'operation_id' => 'dashboardTodos',
            'permission_kind' => 'authenticated',
            'permission_codes' => [

            ],
        ],
        [
            'method' => 'GET',
            'path' => '/api/admin/v1/dashboard/charts',
            'operation_id' => 'dashboardCharts',
            'permission_kind' => 'authenticated',
            'permission_codes' => [

            ],
        ],
        [
            'method' => 'GET',
            'path' => '/api/admin/v1/dashboard/activities',
            'operation_id' => 'dashboardActivities',
            'permission_kind' => 'authenticated',
            'permission_codes' => [

            ],
        ],
        [
            'method' => 'GET',
            'path' => '/api/admin/v1/dashboard/notices',
            'operation_id' => 'dashboardNotices',
            'permission_kind' => 'authenticated',
            'permission_codes' => [

            ],
        ],
        [
            'method' => 'GET',
            'path' => '/api/admin/v1/dashboard/shortcuts',
            'operation_id' => 'dashboardShortcuts',
            'permission_kind' => 'authenticated',
            'permission_codes' => [

            ],
        ],
        [
            'method' => 'GET',
            'path' => '/api/admin/v1/users',
            'operation_id' => 'usersIndex',
            'permission_kind' => 'single',
            'permission_codes' => [
                'system:user:index',
            ],
        ],
        [
            'method' => 'POST',
            'path' => '/api/admin/v1/users',
            'operation_id' => 'usersStore',
            'permission_kind' => 'single',
            'permission_codes' => [
                'system:user:create',
            ],
        ],
        [
            'method' => 'POST',
            'path' => '/api/admin/v1/users/export',
            'operation_id' => 'usersExport',
            'permission_kind' => 'single',
            'permission_codes' => [
                'system:user:export',
            ],
        ],
        [
            'method' => 'GET',
            'path' => '/api/admin/v1/users/{user_id}',
            'operation_id' => 'usersShow',
            'permission_kind' => 'single',
            'permission_codes' => [
                'system:user:index',
            ],
        ],
        [
            'method' => 'PUT',
            'path' => '/api/admin/v1/users/{user_id}',
            'operation_id' => 'usersUpdate',
            'permission_kind' => 'single',
            'permission_codes' => [
                'system:user:update',
            ],
        ],
        [
            'method' => 'DELETE',
            'path' => '/api/admin/v1/users/{user_id}',
            'operation_id' => 'usersDestroy',
            'permission_kind' => 'single',
            'permission_codes' => [
                'system:user:delete',
            ],
        ],
        [
            'method' => 'PUT',
            'path' => '/api/admin/v1/users/{user_id}/status',
            'operation_id' => 'usersStatus',
            'permission_kind' => 'single',
            'permission_codes' => [
                'system:user:update',
            ],
        ],
        [
            'method' => 'GET',
            'path' => '/api/admin/v1/users/{user_id}/disable-check',
            'operation_id' => 'usersDisableCheck',
            'permission_kind' => 'any_of',
            'permission_codes' => [
                'system:user:update',
                'system:user:delete',
            ],
        ],
        [
            'method' => 'POST',
            'path' => '/api/admin/v1/users/{user_id}/reset-password',
            'operation_id' => 'usersResetPassword',
            'permission_kind' => 'single',
            'permission_codes' => [
                'system:user:reset-password',
            ],
        ],
        [
            'method' => 'DELETE',
            'path' => '/api/admin/v1/users/{user_id}/mfa',
            'operation_id' => 'usersResetMfa',
            'permission_kind' => 'single',
            'permission_codes' => [
                'system:user:reset-mfa',
            ],
        ],
        [
            'method' => 'PUT',
            'path' => '/api/admin/v1/users/{user_id}/roles',
            'operation_id' => 'usersRoles',
            'permission_kind' => 'single',
            'permission_codes' => [
                'system:user:assign-role',
            ],
        ],
        [
            'method' => 'GET',
            'path' => '/api/admin/v1/org/user-options',
            'operation_id' => 'orgUserOptions',
            'permission_kind' => 'authenticated',
            'permission_codes' => [

            ],
        ],
        [
            'method' => 'GET',
            'path' => '/api/admin/v1/org/dept-options',
            'operation_id' => 'orgDeptOptions',
            'permission_kind' => 'authenticated',
            'permission_codes' => [

            ],
        ],
        [
            'method' => 'GET',
            'path' => '/api/admin/v1/depts/tree',
            'operation_id' => 'deptsTree',
            'permission_kind' => 'single',
            'permission_codes' => [
                'system:dept:index',
            ],
        ],
        [
            'method' => 'POST',
            'path' => '/api/admin/v1/depts',
            'operation_id' => 'deptsStore',
            'permission_kind' => 'single',
            'permission_codes' => [
                'system:dept:create',
            ],
        ],
        [
            'method' => 'PUT',
            'path' => '/api/admin/v1/depts/{dept_id}',
            'operation_id' => 'deptsUpdate',
            'permission_kind' => 'single',
            'permission_codes' => [
                'system:dept:update',
            ],
        ],
        [
            'method' => 'DELETE',
            'path' => '/api/admin/v1/depts/{dept_id}',
            'operation_id' => 'deptsDestroy',
            'permission_kind' => 'single',
            'permission_codes' => [
                'system:dept:delete',
            ],
        ],
        [
            'method' => 'GET',
            'path' => '/api/admin/v1/depts/{dept_id}/delete-check',
            'operation_id' => 'deptsDeleteCheck',
            'permission_kind' => 'single',
            'permission_codes' => [
                'system:dept:delete',
            ],
        ],
        [
            'method' => 'GET',
            'path' => '/api/admin/v1/roles',
            'operation_id' => 'rolesIndex',
            'permission_kind' => 'single',
            'permission_codes' => [
                'system:role:index',
            ],
        ],
        [
            'method' => 'POST',
            'path' => '/api/admin/v1/roles',
            'operation_id' => 'rolesStore',
            'permission_kind' => 'single',
            'permission_codes' => [
                'system:role:create',
            ],
        ],
        [
            'method' => 'GET',
            'path' => '/api/admin/v1/roles/{role_id}',
            'operation_id' => 'rolesShow',
            'permission_kind' => 'single',
            'permission_codes' => [
                'system:role:index',
            ],
        ],
        [
            'method' => 'PUT',
            'path' => '/api/admin/v1/roles/{role_id}',
            'operation_id' => 'rolesUpdate',
            'permission_kind' => 'single',
            'permission_codes' => [
                'system:role:update',
            ],
        ],
        [
            'method' => 'DELETE',
            'path' => '/api/admin/v1/roles/{role_id}',
            'operation_id' => 'rolesDestroy',
            'permission_kind' => 'single',
            'permission_codes' => [
                'system:role:delete',
            ],
        ],
        [
            'method' => 'POST',
            'path' => '/api/admin/v1/roles/{role_id}/copy',
            'operation_id' => 'rolesCopy',
            'permission_kind' => 'single',
            'permission_codes' => [
                'system:role:create',
            ],
        ],
        [
            'method' => 'PUT',
            'path' => '/api/admin/v1/roles/{role_id}/status',
            'operation_id' => 'rolesStatus',
            'permission_kind' => 'single',
            'permission_codes' => [
                'system:role:update',
            ],
        ],
        [
            'method' => 'GET',
            'path' => '/api/admin/v1/roles/{role_id}/permissions',
            'operation_id' => 'rolesPermissions',
            'permission_kind' => 'single',
            'permission_codes' => [
                'system:role:index',
            ],
        ],
        [
            'method' => 'PUT',
            'path' => '/api/admin/v1/roles/{role_id}/permissions',
            'operation_id' => 'rolesSavePermissions',
            'permission_kind' => 'single',
            'permission_codes' => [
                'system:role:permission:update',
            ],
        ],
        [
            'method' => 'GET',
            'path' => '/api/admin/v1/permission-tree',
            'operation_id' => 'rolesPermissionTree',
            'permission_kind' => 'single',
            'permission_codes' => [
                'system:role:index',
            ],
        ],
        [
            'method' => 'GET',
            'path' => '/api/admin/v1/posts',
            'operation_id' => 'postsIndex',
            'permission_kind' => 'single',
            'permission_codes' => [
                'system:post:index',
            ],
        ],
        [
            'method' => 'POST',
            'path' => '/api/admin/v1/posts',
            'operation_id' => 'postsStore',
            'permission_kind' => 'single',
            'permission_codes' => [
                'system:post:create',
            ],
        ],
        [
            'method' => 'PUT',
            'path' => '/api/admin/v1/posts/{post_id}',
            'operation_id' => 'postsUpdate',
            'permission_kind' => 'single',
            'permission_codes' => [
                'system:post:update',
            ],
        ],
        [
            'method' => 'DELETE',
            'path' => '/api/admin/v1/posts/{post_id}',
            'operation_id' => 'postsDestroy',
            'permission_kind' => 'single',
            'permission_codes' => [
                'system:post:delete',
            ],
        ],
        [
            'method' => 'GET',
            'path' => '/api/admin/v1/dicts',
            'operation_id' => 'dictsIndex',
            'permission_kind' => 'single',
            'permission_codes' => [
                'system:dict:index',
            ],
        ],
        [
            'method' => 'POST',
            'path' => '/api/admin/v1/dicts',
            'operation_id' => 'dictsStore',
            'permission_kind' => 'single',
            'permission_codes' => [
                'system:dict:create',
            ],
        ],
        [
            'method' => 'GET',
            'path' => '/api/admin/v1/dicts/{type_id}',
            'operation_id' => 'dictsShow',
            'permission_kind' => 'single',
            'permission_codes' => [
                'system:dict:index',
            ],
        ],
        [
            'method' => 'PUT',
            'path' => '/api/admin/v1/dicts/{type_id}',
            'operation_id' => 'dictsUpdate',
            'permission_kind' => 'single',
            'permission_codes' => [
                'system:dict:update',
            ],
        ],
        [
            'method' => 'DELETE',
            'path' => '/api/admin/v1/dicts/{type_id}',
            'operation_id' => 'dictsDestroy',
            'permission_kind' => 'single',
            'permission_codes' => [
                'system:dict:delete',
            ],
        ],
        [
            'method' => 'POST',
            'path' => '/api/admin/v1/dicts/{type_id}/items',
            'operation_id' => 'dictsStoreItem',
            'permission_kind' => 'single',
            'permission_codes' => [
                'system:dict:create',
            ],
        ],
        [
            'method' => 'PUT',
            'path' => '/api/admin/v1/dicts/items/sort',
            'operation_id' => 'dictsSortItems',
            'permission_kind' => 'single',
            'permission_codes' => [
                'system:dict:update',
            ],
        ],
        [
            'method' => 'PUT',
            'path' => '/api/admin/v1/dicts/items/{item_id}',
            'operation_id' => 'dictsUpdateItem',
            'permission_kind' => 'single',
            'permission_codes' => [
                'system:dict:update',
            ],
        ],
        [
            'method' => 'DELETE',
            'path' => '/api/admin/v1/dicts/items/{item_id}',
            'operation_id' => 'dictsDestroyItem',
            'permission_kind' => 'single',
            'permission_codes' => [
                'system:dict:delete',
            ],
        ],
        [
            'method' => 'PUT',
            'path' => '/api/admin/v1/dicts/items/{item_id}/status',
            'operation_id' => 'dictsItemStatus',
            'permission_kind' => 'single',
            'permission_codes' => [
                'system:dict:update',
            ],
        ],
        [
            'method' => 'GET',
            'path' => '/api/admin/v1/plugins/overview',
            'operation_id' => 'pluginsOverview',
            'permission_kind' => 'authenticated',
            'permission_codes' => [

            ],
        ],
        [
            'method' => 'GET',
            'path' => '/api/admin/v1/plugins/market',
            'operation_id' => 'pluginsMarket',
            'permission_kind' => 'authenticated',
            'permission_codes' => [

            ],
        ],
        [
            'method' => 'GET',
            'path' => '/api/admin/v1/plugins/installed',
            'operation_id' => 'pluginsInstalled',
            'permission_kind' => 'authenticated',
            'permission_codes' => [

            ],
        ],
        [
            'method' => 'POST',
            'path' => '/api/admin/v1/plugins/upgrade-all',
            'operation_id' => 'pluginsUpgradeAll',
            'permission_kind' => 'super',
            'permission_codes' => [

            ],
        ],
        [
            'method' => 'POST',
            'path' => '/api/admin/v1/plugins/upload',
            'operation_id' => 'pluginsUpload',
            'permission_kind' => 'super',
            'permission_codes' => [

            ],
        ],
        [
            'method' => 'GET',
            'path' => '/api/admin/v1/plugins/{plugin_code}',
            'operation_id' => 'pluginsShow',
            'permission_kind' => 'authenticated',
            'permission_codes' => [

            ],
        ],
        [
            'method' => 'POST',
            'path' => '/api/admin/v1/plugins/{plugin_code}/install',
            'operation_id' => 'pluginsInstall',
            'permission_kind' => 'super',
            'permission_codes' => [

            ],
        ],
        [
            'method' => 'POST',
            'path' => '/api/admin/v1/plugins/{plugin_code}/upgrade',
            'operation_id' => 'pluginsUpgrade',
            'permission_kind' => 'super',
            'permission_codes' => [

            ],
        ],
        [
            'method' => 'POST',
            'path' => '/api/admin/v1/plugins/{plugin_code}/uninstall',
            'operation_id' => 'pluginsUninstall',
            'permission_kind' => 'super',
            'permission_codes' => [

            ],
        ],
        [
            'method' => 'GET',
            'path' => '/api/admin/v1/system/update/status',
            'operation_id' => 'systemUpdateStatus',
            'permission_kind' => 'authenticated',
            'permission_codes' => [

            ],
        ],
        [
            'method' => 'POST',
            'path' => '/api/admin/v1/system/update/check',
            'operation_id' => 'systemUpdateCheck',
            'permission_kind' => 'authenticated',
            'permission_codes' => [

            ],
        ],
        [
            'method' => 'GET',
            'path' => '/api/admin/v1/system/update/probe',
            'operation_id' => 'systemUpdateProbe',
            'permission_kind' => 'public',
            'permission_codes' => [

            ],
        ],
        [
            'method' => 'POST',
            'path' => '/api/admin/v1/system/update/start',
            'operation_id' => 'systemUpdateStart',
            'permission_kind' => 'super',
            'permission_codes' => [

            ],
        ],
        [
            'method' => 'PUT',
            'path' => '/api/admin/v1/scheduled-tasks/{code}',
            'operation_id' => 'scheduledTasksUpdate',
            'permission_kind' => 'super',
            'permission_codes' => [

            ],
        ],
    ];

    /**
     * @return array{method: string, path: string, operation_id: string, permission_kind: string, permission_codes: list<string>}|null
     */
    public static function find(string $method, string $path): ?array
    {
        $method = strtoupper($method);
        foreach (self::OPERATIONS as $operation) {
            if ($operation['method'] === $method && self::pathMatches($operation['path'], $path)) {
                return $operation;
            }
        }

        return null;
    }

    private static function pathMatches(string $pattern, string $path): bool
    {
        if ($pattern === $path) {
            return true;
        }
        $expected = explode('/', trim($pattern, '/'));
        $actual = explode('/', trim($path, '/'));
        if (count($expected) !== count($actual)) {
            return false;
        }
        foreach ($expected as $index => $segment) {
            $isParameter = str_starts_with($segment, '{') && str_ends_with($segment, '}');
            if ($isParameter && ($actual[$index] ?? '') !== '') {
                continue;
            }
            if (($actual[$index] ?? null) !== $segment) {
                return false;
            }
        }

        return true;
    }
}
