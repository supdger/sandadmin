<?php

declare(strict_types=1);

// <contract-generated> 本文件由 tools/contract-build 生成，请勿手改；
// 改了会在契约一致性门禁（tools/contract-build --check）被打回。
// 源: contract/openapi.yaml
// 源哈希: sha256:92275278a367a78dfde9be9d25235f984dba6a091dd32acd2c5667472ed9f6ad
// 生成器: contract-build v1

use Sandadmin\Http\AnnouncementController;
use Sandadmin\Http\AuthRecoveryController;
use Sandadmin\Http\DashboardController;
use Sandadmin\Http\DictController;
use Sandadmin\Http\HealthController;
use Sandadmin\Http\HostReadController;
use Sandadmin\Http\LifecycleController;
use Sandadmin\Http\McpController;
use Sandadmin\Http\MeController;
use Sandadmin\Http\MenuController;
use Sandadmin\Http\MetricsController;
use Sandadmin\Http\NotificationController;
use Sandadmin\Http\OrgController;
use Sandadmin\Http\PackageController;
use Sandadmin\Http\SecurityController;
use Sandadmin\Http\TaskController;
use Sandadmin\Http\UpdateProbeController;
use app\controller\FileController;
use Sandadmin\Http\Middleware\AuthMiddleware;
use Sandadmin\Http\Middleware\SudoMiddleware;
use Webman\Route;

// Config::loadFromDir 会按 *.php 误包本表（只排除基名 route.php）：
// 那时无 FastRoute collector，直接注册会致命。装载标记只由
// config/route.php 在 Route::load 回调内定义，缺席即返回空数组、
// 无害并入配置树。
if (!defined('SAND_CONTRACT_ROUTE_LOAD')) {
    return [];
}

Route::get('/health/live', [HealthController::class, 'live']);
Route::get('/health/ready', [HealthController::class, 'ready']);
Route::get('/health/release', [HealthController::class, 'release']);
Route::post('/api/admin/mcp', [McpController::class, 'handle']);
Route::get('/health/metrics', [MetricsController::class, 'index']);
Route::post('/api/admin/v1/files', [FileController::class, 'store']);
Route::get('/api/admin/v1/files', [FileController::class, 'index']);
Route::post('/api/admin/v1/file-upload-sessions', [FileController::class, 'storeUploadSession']);
Route::get('/api/admin/v1/file-upload-sessions/{upload_session_id}', [FileController::class, 'showUploadSession']);
Route::delete('/api/admin/v1/file-upload-sessions/{upload_session_id}', [FileController::class, 'abortUploadSession']);
Route::put('/api/admin/v1/file-upload-sessions/{upload_session_id}/chunks/{chunk_index}', [FileController::class, 'writeUploadChunk']);
Route::post('/api/admin/v1/file-upload-sessions/{upload_session_id}/complete', [FileController::class, 'completeUploadSession']);
Route::get('/api/admin/v1/files/{file_id}', [FileController::class, 'show']);
Route::delete('/api/admin/v1/files/{file_id}', [FileController::class, 'destroy']);
Route::post('/api/admin/v1/files/{file_id}/temporary-url', [FileController::class, 'temporaryUrl']);
Route::get('/api/admin/v1/file-objects/download', [FileController::class, 'downloadObject']);
Route::get('/api/admin/v1/files/{file_id}/download', [FileController::class, 'download']);
Route::post('/api/admin/v1/files/cleanup', [FileController::class, 'cleanup']);
Route::get('/api/admin/v1/tasks', [TaskController::class, 'index']);
Route::get('/api/admin/v1/tasks/{task_id}', [TaskController::class, 'show']);
Route::get('/api/admin/v1/tasks/{task_id}/download', [TaskController::class, 'download']);
Route::get('/api/admin/v1/me/announcements/popup', [AnnouncementController::class, 'popup']);
Route::get('/api/admin/v1/announcements', [AnnouncementController::class, 'index']);
Route::post('/api/admin/v1/announcements', [AnnouncementController::class, 'store']);
Route::get('/api/admin/v1/announcements/{announcement_id}', [AnnouncementController::class, 'show']);
Route::put('/api/admin/v1/announcements/{announcement_id}', [AnnouncementController::class, 'update']);
Route::delete('/api/admin/v1/announcements/{announcement_id}', [AnnouncementController::class, 'destroy']);
Route::post('/api/admin/v1/announcements/{announcement_id}/publish', [AnnouncementController::class, 'publish']);
Route::post('/api/admin/v1/announcements/{announcement_id}/revoke', [AnnouncementController::class, 'revoke']);
Route::post('/api/admin/v1/announcements/{announcement_id}/read', [AnnouncementController::class, 'markRead']);
Route::get('/api/admin/v1/announcements/{announcement_id}/read-stats', [AnnouncementController::class, 'readStats']);
Route::get('/api/admin/v1/notifications/unread-count', [NotificationController::class, 'unreadCount']);
Route::post('/api/admin/v1/notifications/read-all', [NotificationController::class, 'markAllRead']);
Route::post('/api/admin/v1/notifications/read', [NotificationController::class, 'markManyRead']);
Route::get('/api/admin/v1/notifications', [NotificationController::class, 'index']);
Route::post('/api/admin/v1/notifications/{notification_id}/read', [NotificationController::class, 'markRead']);
Route::get('/api/admin/v1/lifecycle-requests/{request_id}', [LifecycleController::class, 'show']);
Route::get('/api/admin/v1/auth/recovery/capability', [AuthRecoveryController::class, 'capability']);
Route::post('/api/admin/v1/auth/recovery/email-links', [AuthRecoveryController::class, 'emailLink']);
Route::post('/api/admin/v1/auth/recovery/sms-codes', [AuthRecoveryController::class, 'smsCode']);
Route::post('/api/admin/v1/auth/recovery/verifications', [AuthRecoveryController::class, 'verify']);
Route::post('/api/admin/v1/auth/recovery/password', [AuthRecoveryController::class, 'resetPassword']);
Route::get('/api/admin/v1/me/mfa', [SecurityController::class, 'mfaStatus'])->middleware([AuthMiddleware::class]);
Route::delete('/api/admin/v1/me/mfa', [SecurityController::class, 'destroyMfa'])->middleware([AuthMiddleware::class, SudoMiddleware::class]);
Route::post('/api/admin/v1/me/mfa/enrollments', [SecurityController::class, 'startMfaEnrollment'])->middleware([AuthMiddleware::class]);
Route::post('/api/admin/v1/me/mfa/enrollments/confirm', [SecurityController::class, 'confirmMfaEnrollment'])->middleware([AuthMiddleware::class]);
Route::post('/api/admin/v1/me/mfa/recovery-codes', [SecurityController::class, 'replaceRecoveryCodes'])->middleware([AuthMiddleware::class, SudoMiddleware::class]);
Route::post('/api/admin/v1/auth/sudo', [SecurityController::class, 'verifySudo'])->middleware([AuthMiddleware::class]);
Route::get('/api/admin/v1/auth/password-policy', [MeController::class, 'passwordPolicy']);
Route::post('/api/admin/v1/auth/password/change', [MeController::class, 'changePassword']);
Route::get('/api/admin/v1/me', [MeController::class, 'me']);
Route::get('/api/admin/v1/me/profile', [MeController::class, 'profile']);
Route::put('/api/admin/v1/me/profile', [MeController::class, 'updateProfile'])->middleware([AuthMiddleware::class, SudoMiddleware::class]);
Route::get('/api/admin/v1/me/menus', [MeController::class, 'menus']);
Route::get('/api/admin/v1/menus/tree', [MenuController::class, 'tree']);
Route::post('/api/admin/v1/menus/groups', [MenuController::class, 'storeGroup']);
Route::post('/api/admin/v1/menus/links', [MenuController::class, 'storeLink']);
Route::post('/api/admin/v1/menus/reset', [MenuController::class, 'reset']);
Route::patch('/api/admin/v1/menus/{menu_key}', [MenuController::class, 'update']);
Route::delete('/api/admin/v1/menus/{menu_key}', [MenuController::class, 'destroy']);
Route::post('/api/admin/v1/menus/{menu_key}/move', [MenuController::class, 'move']);
Route::put('/api/admin/v1/menus/{menu_key}/visible', [MenuController::class, 'visible']);
Route::get('/api/admin/v1/dashboard/onboarding', [DashboardController::class, 'onboarding']);
Route::get('/api/admin/v1/dashboard/summary', [DashboardController::class, 'summary']);
Route::get('/api/admin/v1/dashboard/todos/all', [DashboardController::class, 'allTodos']);
Route::get('/api/admin/v1/dashboard/todos', [DashboardController::class, 'todos']);
Route::get('/api/admin/v1/dashboard/charts', [DashboardController::class, 'charts']);
Route::get('/api/admin/v1/dashboard/activities', [DashboardController::class, 'activities']);
Route::get('/api/admin/v1/dashboard/notices', [DashboardController::class, 'notices']);
Route::get('/api/admin/v1/dashboard/shortcuts', [DashboardController::class, 'shortcuts']);
Route::get('/api/admin/v1/users', [OrgController::class, 'usersIndex']);
Route::post('/api/admin/v1/users', [OrgController::class, 'usersStore'])->middleware([AuthMiddleware::class, SudoMiddleware::class]);
Route::post('/api/admin/v1/users/export', [OrgController::class, 'usersExport'])->middleware([AuthMiddleware::class, SudoMiddleware::class]);
Route::get('/api/admin/v1/users/{user_id}', [OrgController::class, 'usersShow']);
Route::put('/api/admin/v1/users/{user_id}', [OrgController::class, 'usersUpdate'])->middleware([AuthMiddleware::class, SudoMiddleware::class]);
Route::delete('/api/admin/v1/users/{user_id}', [OrgController::class, 'usersDestroy'])->middleware([AuthMiddleware::class, SudoMiddleware::class]);
Route::put('/api/admin/v1/users/{user_id}/status', [OrgController::class, 'usersStatus'])->middleware([AuthMiddleware::class, SudoMiddleware::class]);
Route::get('/api/admin/v1/users/{user_id}/disable-check', [OrgController::class, 'usersDisableCheck']);
Route::post('/api/admin/v1/users/{user_id}/reset-password', [OrgController::class, 'usersResetPassword'])->middleware([AuthMiddleware::class, SudoMiddleware::class]);
Route::delete('/api/admin/v1/users/{user_id}/mfa', [SecurityController::class, 'resetUserMfa'])->middleware([AuthMiddleware::class, SudoMiddleware::class]);
Route::put('/api/admin/v1/users/{user_id}/roles', [OrgController::class, 'usersRoles'])->middleware([AuthMiddleware::class, SudoMiddleware::class]);
Route::get('/api/admin/v1/org/user-options', [OrgController::class, 'userOptions']);
Route::get('/api/admin/v1/org/dept-options', [OrgController::class, 'deptOptions']);
Route::get('/api/admin/v1/depts/tree', [OrgController::class, 'deptsTree']);
Route::post('/api/admin/v1/depts', [OrgController::class, 'deptsStore']);
Route::put('/api/admin/v1/depts/{dept_id}', [OrgController::class, 'deptsUpdate']);
Route::delete('/api/admin/v1/depts/{dept_id}', [OrgController::class, 'deptsDestroy']);
Route::get('/api/admin/v1/depts/{dept_id}/delete-check', [OrgController::class, 'deptsDeleteCheck']);
Route::get('/api/admin/v1/roles', [OrgController::class, 'rolesIndex']);
Route::post('/api/admin/v1/roles', [OrgController::class, 'rolesStore'])->middleware([AuthMiddleware::class, SudoMiddleware::class]);
Route::get('/api/admin/v1/roles/{role_id}', [OrgController::class, 'rolesShow']);
Route::put('/api/admin/v1/roles/{role_id}', [OrgController::class, 'rolesUpdate'])->middleware([AuthMiddleware::class, SudoMiddleware::class]);
Route::delete('/api/admin/v1/roles/{role_id}', [OrgController::class, 'rolesDestroy'])->middleware([AuthMiddleware::class, SudoMiddleware::class]);
Route::post('/api/admin/v1/roles/{role_id}/copy', [OrgController::class, 'rolesCopy'])->middleware([AuthMiddleware::class, SudoMiddleware::class]);
Route::put('/api/admin/v1/roles/{role_id}/status', [OrgController::class, 'rolesStatus'])->middleware([AuthMiddleware::class, SudoMiddleware::class]);
Route::get('/api/admin/v1/roles/{role_id}/permissions', [OrgController::class, 'rolesPermissions']);
Route::put('/api/admin/v1/roles/{role_id}/permissions', [OrgController::class, 'rolesSavePermissions'])->middleware([AuthMiddleware::class, SudoMiddleware::class]);
Route::get('/api/admin/v1/permission-tree', [OrgController::class, 'permissionTree']);
Route::get('/api/admin/v1/posts', [OrgController::class, 'postsIndex']);
Route::post('/api/admin/v1/posts', [OrgController::class, 'postsStore']);
Route::put('/api/admin/v1/posts/{post_id}', [OrgController::class, 'postsUpdate']);
Route::delete('/api/admin/v1/posts/{post_id}', [OrgController::class, 'postsDestroy']);
Route::get('/api/admin/v1/dicts', [DictController::class, 'index']);
Route::post('/api/admin/v1/dicts', [DictController::class, 'store']);
Route::get('/api/admin/v1/dicts/{type_id}', [DictController::class, 'show']);
Route::put('/api/admin/v1/dicts/{type_id}', [DictController::class, 'update']);
Route::delete('/api/admin/v1/dicts/{type_id}', [DictController::class, 'destroy']);
Route::post('/api/admin/v1/dicts/{type_id}/items', [DictController::class, 'storeItem']);
Route::put('/api/admin/v1/dicts/items/sort', [DictController::class, 'sortItems']);
Route::put('/api/admin/v1/dicts/items/{item_id}', [DictController::class, 'updateItem']);
Route::delete('/api/admin/v1/dicts/items/{item_id}', [DictController::class, 'destroyItem']);
Route::put('/api/admin/v1/dicts/items/{item_id}/status', [DictController::class, 'itemStatus']);
Route::get('/api/admin/v1/plugins/overview', [HostReadController::class, 'pluginsOverview']);
Route::get('/api/admin/v1/plugins/market', [HostReadController::class, 'pluginsMarket']);
Route::get('/api/admin/v1/plugins/installed', [HostReadController::class, 'pluginsInstalled']);
Route::post('/api/admin/v1/plugins/upgrade-all', [PackageController::class, 'upgradeAll'])->middleware([AuthMiddleware::class, SudoMiddleware::class]);
Route::post('/api/admin/v1/plugins/upload', [PackageController::class, 'upload'])->middleware([AuthMiddleware::class, SudoMiddleware::class]);
Route::get('/api/admin/v1/plugins/{plugin_code}', [PackageController::class, 'show']);
Route::post('/api/admin/v1/plugins/{plugin_code}/install', [PackageController::class, 'install'])->middleware([AuthMiddleware::class, SudoMiddleware::class]);
Route::post('/api/admin/v1/plugins/{plugin_code}/upgrade', [PackageController::class, 'upgrade'])->middleware([AuthMiddleware::class, SudoMiddleware::class]);
Route::post('/api/admin/v1/plugins/{plugin_code}/uninstall', [PackageController::class, 'uninstall'])->middleware([AuthMiddleware::class, SudoMiddleware::class]);
Route::get('/api/admin/v1/system/update/status', [HostReadController::class, 'updateStatus']);
Route::post('/api/admin/v1/system/update/check', [HostReadController::class, 'updateCheck']);
Route::get('/api/admin/v1/system/update/probe', [UpdateProbeController::class, 'probe']);
Route::post('/api/admin/v1/system/update/start', [PackageController::class, 'startUpdate'])->middleware([AuthMiddleware::class, SudoMiddleware::class]);
Route::put('/api/admin/v1/scheduled-tasks/{code}', [HostReadController::class, 'scheduledTaskUpdate']);
