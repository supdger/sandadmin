<?php

declare(strict_types=1);

// <contract-generated> 本文件由 tools/contract-build 生成，请勿手改；
// 改了会在契约一致性门禁（tools/contract-build --check）被打回。
// 源: contract/openapi.yaml
// 源哈希: sha256:438bec593a2c4282f6b18a7033322e9acea1a4ee028384d3bb04cc79ae7e9591
// 生成器: contract-build v1

namespace Sandadmin\Contract\Generated;

/** 错误码注册表：码常量、HTTP 状态映射、全集清单。 */
final class ErrorCodeRegistry
{
    /** 成功码：成功信封固定返回 code=OK */
    public const OK = 'OK';

    public const ANNOUNCEMENT_NOT_FOUND = 'ANNOUNCEMENT_NOT_FOUND';
    public const AUTH_UNAVAILABLE = 'AUTH_UNAVAILABLE';
    public const CAPTCHA_INVALID = 'CAPTCHA_INVALID';
    public const CREDENTIAL_INVALID = 'CREDENTIAL_INVALID';
    public const CSRF_REJECTED = 'CSRF_REJECTED';
    public const DATA_SCOPE_INVALID = 'DATA_SCOPE_INVALID';
    public const DEPT_NAME_TAKEN = 'DEPT_NAME_TAKEN';
    public const DEPT_NOT_EMPTY = 'DEPT_NOT_EMPTY';
    public const DEPT_NOT_FOUND = 'DEPT_NOT_FOUND';
    public const DEPT_REQUIRED = 'DEPT_REQUIRED';
    public const DICT_ITEM_TAKEN = 'DICT_ITEM_TAKEN';
    public const DICT_TYPE_TAKEN = 'DICT_TYPE_TAKEN';
    public const FILE_NOT_FOUND = 'FILE_NOT_FOUND';
    public const FILE_TOO_LARGE = 'FILE_TOO_LARGE';
    public const FILE_TYPE_NOT_ALLOWED = 'FILE_TYPE_NOT_ALLOWED';
    public const IDEMPOTENCY_KEY_REUSED = 'IDEMPOTENCY_KEY_REUSED';
    public const INTERNAL_ERROR = 'INTERNAL_ERROR';
    public const LAST_ADMIN = 'LAST_ADMIN';
    public const LIFECYCLE_REQUEST_NOT_FOUND = 'LIFECYCLE_REQUEST_NOT_FOUND';
    public const MCP_BAD_ARGUMENT = 'MCP_BAD_ARGUMENT';
    public const MCP_FORBIDDEN = 'MCP_FORBIDDEN';
    public const MCP_GATE_MISSING = 'MCP_GATE_MISSING';
    /** 线上错误码为 MCP_HIGH_RISK_NOT_OPEN，常量名按 4 词上限取短名 */
    public const MCP_HIGH_RISK_CLOSED = 'MCP_HIGH_RISK_NOT_OPEN';
    public const MCP_IDEMPOTENCY_REQUIRED = 'MCP_IDEMPOTENCY_REQUIRED';
    public const MCP_ORIGIN_REJECTED = 'MCP_ORIGIN_REJECTED';
    public const MCP_RATE_LIMITED = 'MCP_RATE_LIMITED';
    public const MCP_TARGET_REJECTED = 'MCP_TARGET_REJECTED';
    public const MCP_TOOL_FAILED = 'MCP_TOOL_FAILED';
    public const MCP_UNAUTHORIZED = 'MCP_UNAUTHORIZED';
    public const MENU_DEPTH_EXCEEDED = 'MENU_DEPTH_EXCEEDED';
    public const MENU_LOCKED = 'MENU_LOCKED';
    public const MENU_NOT_FOUND = 'MENU_NOT_FOUND';
    public const MENU_URL_INVALID = 'MENU_URL_INVALID';
    public const MFA_ALREADY_ENABLED = 'MFA_ALREADY_ENABLED';
    public const MFA_CODE_INVALID = 'MFA_CODE_INVALID';
    public const MFA_ENROLLMENT_REQUIRED = 'MFA_ENROLLMENT_REQUIRED';
    public const MFA_NOT_ENABLED = 'MFA_NOT_ENABLED';
    public const MFA_REQUIRED = 'MFA_REQUIRED';
    public const NOT_FOUND = 'NOT_FOUND';
    public const ORG_CONTEXT_DISABLED = 'ORG_CONTEXT_DISABLED';
    public const ORG_CONTEXT_FORBIDDEN = 'ORG_CONTEXT_FORBIDDEN';
    public const ORG_CONTEXT_INVALID = 'ORG_CONTEXT_INVALID';
    public const ORG_CONTEXT_REQUIRED = 'ORG_CONTEXT_REQUIRED';
    public const ORG_CONTEXT_UNAVAILABLE = 'ORG_CONTEXT_UNAVAILABLE';
    public const PERMISSION_DENIED = 'PERMISSION_DENIED';
    public const PLUGIN_ALREADY_INSTALLED = 'PLUGIN_ALREADY_INSTALLED';
    public const PLUGIN_BUSY = 'PLUGIN_BUSY';
    public const PLUGIN_CONTRACT_CONFLICT = 'PLUGIN_CONTRACT_CONFLICT';
    public const PLUGIN_MIGRATIONS_FORBIDDEN = 'PLUGIN_MIGRATIONS_FORBIDDEN';
    public const PLUGIN_NOT_FOUND = 'PLUGIN_NOT_FOUND';
    public const PLUGIN_NOT_INSTALLED = 'PLUGIN_NOT_INSTALLED';
    public const PLUGIN_OPERATION_FORBIDDEN = 'PLUGIN_OPERATION_FORBIDDEN';
    public const PLUGIN_PACKAGE_INVALID = 'PLUGIN_PACKAGE_INVALID';
    public const PLUGIN_STATE_INVALID = 'PLUGIN_STATE_INVALID';
    public const PLUGIN_VERSION_INCOMPATIBLE = 'PLUGIN_VERSION_INCOMPATIBLE';
    public const POST_NAME_TAKEN = 'POST_NAME_TAKEN';
    public const POST_NOT_FOUND = 'POST_NOT_FOUND';
    public const RATE_LIMITED = 'RATE_LIMITED';
    public const RECOVERY_TOKEN_INVALID = 'RECOVERY_TOKEN_INVALID';
    public const RECOVERY_UNAVAILABLE = 'RECOVERY_UNAVAILABLE';
    public const ROLE_NAME_TAKEN = 'ROLE_NAME_TAKEN';
    public const SELF_LOCKOUT = 'SELF_LOCKOUT';
    public const SESSION_EXPIRED = 'SESSION_EXPIRED';
    public const STALE_VERSION = 'STALE_VERSION';
    public const STREAM_AUTHZ_REVOKED = 'STREAM_AUTHZ_REVOKED';
    public const STREAM_DURATION_LIMIT = 'STREAM_DURATION_LIMIT';
    public const STREAM_IDLE_TIMEOUT = 'STREAM_IDLE_TIMEOUT';
    public const STREAM_LIMIT_REACHED = 'STREAM_LIMIT_REACHED';
    public const SUDO_REQUIRED = 'SUDO_REQUIRED';
    public const SUDO_VERIFICATION_FAILED = 'SUDO_VERIFICATION_FAILED';
    public const SYSTEM_ROLE_READONLY = 'SYSTEM_ROLE_READONLY';
    public const SYSTEM_UPDATE_OPERATION_FORBIDDEN = 'SYSTEM_UPDATE_OPERATION_FORBIDDEN';
    public const TASK_NOT_FOUND = 'TASK_NOT_FOUND';
    public const TASK_RUN_NOT_DOWNLOADABLE = 'TASK_RUN_NOT_DOWNLOADABLE';
    public const TASK_RUN_NOT_FOUND = 'TASK_RUN_NOT_FOUND';
    public const TASK_SCHEDULE_INVALID = 'TASK_SCHEDULE_INVALID';
    public const TRANSFER_BATCH_NOT_FOUND = 'TRANSFER_BATCH_NOT_FOUND';
    public const UNAUTHENTICATED = 'UNAUTHENTICATED';
    public const UPDATE_NOT_AVAILABLE = 'UPDATE_NOT_AVAILABLE';
    public const USERNAME_TAKEN = 'USERNAME_TAKEN';
    public const USER_DISABLE_BLOCKED = 'USER_DISABLE_BLOCKED';
    public const USER_NOT_FOUND = 'USER_NOT_FOUND';
    public const VALIDATION_FAILED = 'VALIDATION_FAILED';

    /** @var array<string, int> code => HTTP 状态 */
    public const HTTP_STATUS = [
        'ANNOUNCEMENT_NOT_FOUND' => 404,
        'AUTH_UNAVAILABLE' => 503,
        'CAPTCHA_INVALID' => 422,
        'CREDENTIAL_INVALID' => 401,
        'CSRF_REJECTED' => 403,
        'DATA_SCOPE_INVALID' => 422,
        'DEPT_NAME_TAKEN' => 409,
        'DEPT_NOT_EMPTY' => 409,
        'DEPT_NOT_FOUND' => 404,
        'DEPT_REQUIRED' => 422,
        'DICT_ITEM_TAKEN' => 409,
        'DICT_TYPE_TAKEN' => 409,
        'FILE_NOT_FOUND' => 404,
        'FILE_TOO_LARGE' => 413,
        'FILE_TYPE_NOT_ALLOWED' => 422,
        'IDEMPOTENCY_KEY_REUSED' => 409,
        'INTERNAL_ERROR' => 500,
        'LAST_ADMIN' => 409,
        'LIFECYCLE_REQUEST_NOT_FOUND' => 404,
        'MCP_BAD_ARGUMENT' => 400,
        'MCP_FORBIDDEN' => 403,
        'MCP_GATE_MISSING' => 500,
        'MCP_HIGH_RISK_NOT_OPEN' => 403,
        'MCP_IDEMPOTENCY_REQUIRED' => 400,
        'MCP_ORIGIN_REJECTED' => 403,
        'MCP_RATE_LIMITED' => 429,
        'MCP_TARGET_REJECTED' => 403,
        'MCP_TOOL_FAILED' => 500,
        'MCP_UNAUTHORIZED' => 401,
        'MENU_DEPTH_EXCEEDED' => 422,
        'MENU_LOCKED' => 409,
        'MENU_NOT_FOUND' => 404,
        'MENU_URL_INVALID' => 422,
        'MFA_ALREADY_ENABLED' => 409,
        'MFA_CODE_INVALID' => 422,
        'MFA_ENROLLMENT_REQUIRED' => 403,
        'MFA_NOT_ENABLED' => 409,
        'MFA_REQUIRED' => 403,
        'NOT_FOUND' => 404,
        'ORG_CONTEXT_DISABLED' => 403,
        'ORG_CONTEXT_FORBIDDEN' => 403,
        'ORG_CONTEXT_INVALID' => 422,
        'ORG_CONTEXT_REQUIRED' => 400,
        'ORG_CONTEXT_UNAVAILABLE' => 503,
        'PERMISSION_DENIED' => 403,
        'PLUGIN_ALREADY_INSTALLED' => 409,
        'PLUGIN_BUSY' => 409,
        'PLUGIN_CONTRACT_CONFLICT' => 409,
        'PLUGIN_MIGRATIONS_FORBIDDEN' => 422,
        'PLUGIN_NOT_FOUND' => 404,
        'PLUGIN_NOT_INSTALLED' => 409,
        'PLUGIN_OPERATION_FORBIDDEN' => 403,
        'PLUGIN_PACKAGE_INVALID' => 422,
        'PLUGIN_STATE_INVALID' => 409,
        'PLUGIN_VERSION_INCOMPATIBLE' => 409,
        'POST_NAME_TAKEN' => 409,
        'POST_NOT_FOUND' => 404,
        'RATE_LIMITED' => 429,
        'RECOVERY_TOKEN_INVALID' => 422,
        'RECOVERY_UNAVAILABLE' => 403,
        'ROLE_NAME_TAKEN' => 409,
        'SELF_LOCKOUT' => 403,
        'SESSION_EXPIRED' => 401,
        'STALE_VERSION' => 409,
        'STREAM_AUTHZ_REVOKED' => 403,
        'STREAM_DURATION_LIMIT' => 408,
        'STREAM_IDLE_TIMEOUT' => 408,
        'STREAM_LIMIT_REACHED' => 429,
        'SUDO_REQUIRED' => 403,
        'SUDO_VERIFICATION_FAILED' => 403,
        'SYSTEM_ROLE_READONLY' => 403,
        'SYSTEM_UPDATE_OPERATION_FORBIDDEN' => 403,
        'TASK_NOT_FOUND' => 404,
        'TASK_RUN_NOT_DOWNLOADABLE' => 409,
        'TASK_RUN_NOT_FOUND' => 404,
        'TASK_SCHEDULE_INVALID' => 422,
        'TRANSFER_BATCH_NOT_FOUND' => 404,
        'UNAUTHENTICATED' => 401,
        'UPDATE_NOT_AVAILABLE' => 409,
        'USERNAME_TAKEN' => 409,
        'USER_DISABLE_BLOCKED' => 409,
        'USER_NOT_FOUND' => 404,
        'VALIDATION_FAILED' => 422,
    ];

    /** @var list<string> 契约声明的全部错误码 */
    public const ALL = ['ANNOUNCEMENT_NOT_FOUND', 'AUTH_UNAVAILABLE', 'CAPTCHA_INVALID', 'CREDENTIAL_INVALID', 'CSRF_REJECTED', 'DATA_SCOPE_INVALID', 'DEPT_NAME_TAKEN', 'DEPT_NOT_EMPTY', 'DEPT_NOT_FOUND', 'DEPT_REQUIRED', 'DICT_ITEM_TAKEN', 'DICT_TYPE_TAKEN', 'FILE_NOT_FOUND', 'FILE_TOO_LARGE', 'FILE_TYPE_NOT_ALLOWED', 'IDEMPOTENCY_KEY_REUSED', 'INTERNAL_ERROR', 'LAST_ADMIN', 'LIFECYCLE_REQUEST_NOT_FOUND', 'MCP_BAD_ARGUMENT', 'MCP_FORBIDDEN', 'MCP_GATE_MISSING', 'MCP_HIGH_RISK_NOT_OPEN', 'MCP_IDEMPOTENCY_REQUIRED', 'MCP_ORIGIN_REJECTED', 'MCP_RATE_LIMITED', 'MCP_TARGET_REJECTED', 'MCP_TOOL_FAILED', 'MCP_UNAUTHORIZED', 'MENU_DEPTH_EXCEEDED', 'MENU_LOCKED', 'MENU_NOT_FOUND', 'MENU_URL_INVALID', 'MFA_ALREADY_ENABLED', 'MFA_CODE_INVALID', 'MFA_ENROLLMENT_REQUIRED', 'MFA_NOT_ENABLED', 'MFA_REQUIRED', 'NOT_FOUND', 'ORG_CONTEXT_DISABLED', 'ORG_CONTEXT_FORBIDDEN', 'ORG_CONTEXT_INVALID', 'ORG_CONTEXT_REQUIRED', 'ORG_CONTEXT_UNAVAILABLE', 'PERMISSION_DENIED', 'PLUGIN_ALREADY_INSTALLED', 'PLUGIN_BUSY', 'PLUGIN_CONTRACT_CONFLICT', 'PLUGIN_MIGRATIONS_FORBIDDEN', 'PLUGIN_NOT_FOUND', 'PLUGIN_NOT_INSTALLED', 'PLUGIN_OPERATION_FORBIDDEN', 'PLUGIN_PACKAGE_INVALID', 'PLUGIN_STATE_INVALID', 'PLUGIN_VERSION_INCOMPATIBLE', 'POST_NAME_TAKEN', 'POST_NOT_FOUND', 'RATE_LIMITED', 'RECOVERY_TOKEN_INVALID', 'RECOVERY_UNAVAILABLE', 'ROLE_NAME_TAKEN', 'SELF_LOCKOUT', 'SESSION_EXPIRED', 'STALE_VERSION', 'STREAM_AUTHZ_REVOKED', 'STREAM_DURATION_LIMIT', 'STREAM_IDLE_TIMEOUT', 'STREAM_LIMIT_REACHED', 'SUDO_REQUIRED', 'SUDO_VERIFICATION_FAILED', 'SYSTEM_ROLE_READONLY', 'SYSTEM_UPDATE_OPERATION_FORBIDDEN', 'TASK_NOT_FOUND', 'TASK_RUN_NOT_DOWNLOADABLE', 'TASK_RUN_NOT_FOUND', 'TASK_SCHEDULE_INVALID', 'TRANSFER_BATCH_NOT_FOUND', 'UNAUTHENTICATED', 'UPDATE_NOT_AVAILABLE', 'USERNAME_TAKEN', 'USER_DISABLE_BLOCKED', 'USER_NOT_FOUND', 'VALIDATION_FAILED'];

    /** @var array<string, string> code => zh_CN/error.php 里的文案 key */
    public const MESSAGE_KEYS = [
        'ANNOUNCEMENT_NOT_FOUND' => 'announcement_not_found',
        'AUTH_UNAVAILABLE' => 'auth_unavailable',
        'CAPTCHA_INVALID' => 'captcha_invalid',
        'CREDENTIAL_INVALID' => 'credential_invalid',
        'CSRF_REJECTED' => 'csrf_rejected',
        'DATA_SCOPE_INVALID' => 'data_scope_invalid',
        'DEPT_NAME_TAKEN' => 'dept_name_taken',
        'DEPT_NOT_EMPTY' => 'dept_not_empty',
        'DEPT_NOT_FOUND' => 'dept_not_found',
        'DEPT_REQUIRED' => 'dept_required',
        'DICT_ITEM_TAKEN' => 'dict_item_taken',
        'DICT_TYPE_TAKEN' => 'dict_type_taken',
        'FILE_NOT_FOUND' => 'file_not_found',
        'FILE_TOO_LARGE' => 'file_too_large',
        'FILE_TYPE_NOT_ALLOWED' => 'file_type_not_allowed',
        'IDEMPOTENCY_KEY_REUSED' => 'idempotency_key_reused',
        'INTERNAL_ERROR' => 'internal_error',
        'LAST_ADMIN' => 'last_admin',
        'LIFECYCLE_REQUEST_NOT_FOUND' => 'lifecycle_request_not_found',
        'MCP_BAD_ARGUMENT' => 'mcp_bad_argument',
        'MCP_FORBIDDEN' => 'mcp_forbidden',
        'MCP_GATE_MISSING' => 'mcp_gate_missing',
        'MCP_HIGH_RISK_NOT_OPEN' => 'mcp_high_risk_not_open',
        'MCP_IDEMPOTENCY_REQUIRED' => 'mcp_idempotency_required',
        'MCP_ORIGIN_REJECTED' => 'mcp_origin_rejected',
        'MCP_RATE_LIMITED' => 'mcp_rate_limited',
        'MCP_TARGET_REJECTED' => 'mcp_target_rejected',
        'MCP_TOOL_FAILED' => 'mcp_tool_failed',
        'MCP_UNAUTHORIZED' => 'mcp_unauthorized',
        'MENU_DEPTH_EXCEEDED' => 'menu_depth_exceeded',
        'MENU_LOCKED' => 'menu_locked',
        'MENU_NOT_FOUND' => 'menu_not_found',
        'MENU_URL_INVALID' => 'menu_url_invalid',
        'MFA_ALREADY_ENABLED' => 'mfa_already_enabled',
        'MFA_CODE_INVALID' => 'mfa_code_invalid',
        'MFA_ENROLLMENT_REQUIRED' => 'mfa_enrollment_required',
        'MFA_NOT_ENABLED' => 'mfa_not_enabled',
        'MFA_REQUIRED' => 'mfa_required',
        'NOT_FOUND' => 'not_found',
        'ORG_CONTEXT_DISABLED' => 'org_context_disabled',
        'ORG_CONTEXT_FORBIDDEN' => 'org_context_forbidden',
        'ORG_CONTEXT_INVALID' => 'org_context_invalid',
        'ORG_CONTEXT_REQUIRED' => 'org_context_required',
        'ORG_CONTEXT_UNAVAILABLE' => 'org_context_unavailable',
        'PERMISSION_DENIED' => 'permission_denied',
        'PLUGIN_ALREADY_INSTALLED' => 'plugin_already_installed',
        'PLUGIN_BUSY' => 'plugin_busy',
        'PLUGIN_CONTRACT_CONFLICT' => 'plugin_contract_conflict',
        'PLUGIN_MIGRATIONS_FORBIDDEN' => 'plugin_migrations_forbidden',
        'PLUGIN_NOT_FOUND' => 'plugin_not_found',
        'PLUGIN_NOT_INSTALLED' => 'plugin_not_installed',
        'PLUGIN_OPERATION_FORBIDDEN' => 'plugin_operation_forbidden',
        'PLUGIN_PACKAGE_INVALID' => 'plugin_package_invalid',
        'PLUGIN_STATE_INVALID' => 'plugin_state_invalid',
        'PLUGIN_VERSION_INCOMPATIBLE' => 'plugin_version_incompatible',
        'POST_NAME_TAKEN' => 'post_name_taken',
        'POST_NOT_FOUND' => 'post_not_found',
        'RATE_LIMITED' => 'rate_limited',
        'RECOVERY_TOKEN_INVALID' => 'recovery_token_invalid',
        'RECOVERY_UNAVAILABLE' => 'recovery_unavailable',
        'ROLE_NAME_TAKEN' => 'role_name_taken',
        'SELF_LOCKOUT' => 'self_lockout',
        'SESSION_EXPIRED' => 'session_expired',
        'STALE_VERSION' => 'stale_version',
        'STREAM_AUTHZ_REVOKED' => 'stream_authz_revoked',
        'STREAM_DURATION_LIMIT' => 'stream_duration_limit',
        'STREAM_IDLE_TIMEOUT' => 'stream_idle_timeout',
        'STREAM_LIMIT_REACHED' => 'stream_limit_reached',
        'SUDO_REQUIRED' => 'sudo_required',
        'SUDO_VERIFICATION_FAILED' => 'sudo_verification_failed',
        'SYSTEM_ROLE_READONLY' => 'system_role_readonly',
        'SYSTEM_UPDATE_OPERATION_FORBIDDEN' => 'system_update_operation_forbidden',
        'TASK_NOT_FOUND' => 'task_not_found',
        'TASK_RUN_NOT_DOWNLOADABLE' => 'task_run_not_downloadable',
        'TASK_RUN_NOT_FOUND' => 'task_run_not_found',
        'TASK_SCHEDULE_INVALID' => 'task_schedule_invalid',
        'TRANSFER_BATCH_NOT_FOUND' => 'transfer_batch_not_found',
        'UNAUTHENTICATED' => 'unauthenticated',
        'UPDATE_NOT_AVAILABLE' => 'update_not_available',
        'USERNAME_TAKEN' => 'username_taken',
        'USER_DISABLE_BLOCKED' => 'user_disable_blocked',
        'USER_NOT_FOUND' => 'user_not_found',
        'VALIDATION_FAILED' => 'validation_failed',
    ];

    /** @var list<string> 通用码：接口不必逐个声明 */
    public const COMMON = ['AUTH_UNAVAILABLE', 'CSRF_REJECTED', 'INTERNAL_ERROR', 'ORG_CONTEXT_DISABLED', 'ORG_CONTEXT_FORBIDDEN', 'ORG_CONTEXT_INVALID', 'ORG_CONTEXT_REQUIRED', 'ORG_CONTEXT_UNAVAILABLE', 'PERMISSION_DENIED', 'RATE_LIMITED', 'SUDO_REQUIRED', 'UNAUTHENTICATED', 'VALIDATION_FAILED'];

    public static function httpStatus(string $code): int
    {
        return self::HTTP_STATUS[$code] ?? 500;
    }

    public static function isDeclared(string $code): bool
    {
        return in_array($code, self::ALL, true);
    }

    public static function messageKey(string $code): string
    {
        return self::MESSAGE_KEYS[$code] ?? strtolower($code);
    }
}
