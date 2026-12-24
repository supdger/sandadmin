<?php

declare(strict_types=1);

// <contract-generated> 本文件由 tools/contract-build 生成，请勿手改；
// 改了会在契约一致性门禁（tools/contract-build --check）被打回。
// 源: contract/openapi.yaml
// 源哈希: sha256:fa07a6492c08167b5c0c796668b8962e86b4e99434b6cdfdf5ca825b8567b3ae
// 生成器: contract-build v1

namespace Sandadmin\Contract\Generated;

/** 错误码注册表：码常量、HTTP 状态映射、全集清单。 */
final class ErrorCodeRegistry
{
    /** 成功码：成功信封固定返回 code=OK */
    public const OK = 'OK';

    public const ANNOUNCEMENT_NOT_FOUND = 'ANNOUNCEMENT_NOT_FOUND';
    public const ASSEMBLY_INTEGRITY_FAILED = 'ASSEMBLY_INTEGRITY_FAILED';
    public const ASSEMBLY_MISMATCH = 'ASSEMBLY_MISMATCH';
    public const CAPTCHA_INVALID = 'CAPTCHA_INVALID';
    public const CONNECTION_BUDGET_EXCEEDED = 'CONNECTION_BUDGET_EXCEEDED';
    public const CREDENTIAL_INVALID = 'CREDENTIAL_INVALID';
    public const CSRF_REJECTED = 'CSRF_REJECTED';
    public const DATA_SCOPE_INVALID = 'DATA_SCOPE_INVALID';
    public const DB_CONNECTION_FAILED = 'DB_CONNECTION_FAILED';
    public const DEPENDENCY_UNAVAILABLE = 'DEPENDENCY_UNAVAILABLE';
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
    public const LIFECYCLE_LEASE_LOST = 'LIFECYCLE_LEASE_LOST';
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
    public const MIGRATION_BRIDGE_REQUIRED = 'MIGRATION_BRIDGE_REQUIRED';
    public const MIGRATION_CHECKSUM_MISMATCH = 'MIGRATION_CHECKSUM_MISMATCH';
    public const NETWORK_BOUNDARY_REJECTED = 'NETWORK_BOUNDARY_REJECTED';
    public const NOT_FOUND = 'NOT_FOUND';
    public const PERMISSION_DENIED = 'PERMISSION_DENIED';
    public const PLUGIN_ALREADY_DISABLED = 'PLUGIN_ALREADY_DISABLED';
    public const PLUGIN_ALREADY_ENABLED = 'PLUGIN_ALREADY_ENABLED';
    public const PLUGIN_ALREADY_INSTALLED = 'PLUGIN_ALREADY_INSTALLED';
    public const PLUGIN_BROKEN = 'PLUGIN_BROKEN';
    public const PLUGIN_BUSY = 'PLUGIN_BUSY';
    public const PLUGIN_CONTRACT_CONFLICT = 'PLUGIN_CONTRACT_CONFLICT';
    /** 线上错误码为 PLUGIN_DB_EXTENSION_MISSING，常量名按 4 词上限取短名 */
    public const PLUGIN_DB_EXT_MISSING = 'PLUGIN_DB_EXTENSION_MISSING';
    public const PLUGIN_DB_INCOMPATIBLE = 'PLUGIN_DB_INCOMPATIBLE';
    public const PLUGIN_DEPENDENCY_BLOCKED = 'PLUGIN_DEPENDENCY_BLOCKED';
    public const PLUGIN_DEPENDENCY_MISSING = 'PLUGIN_DEPENDENCY_MISSING';
    public const PLUGIN_DISABLED = 'PLUGIN_DISABLED';
    public const PLUGIN_DOWNGRADE_FORBIDDEN = 'PLUGIN_DOWNGRADE_FORBIDDEN';
    public const PLUGIN_FILES_MISSING = 'PLUGIN_FILES_MISSING';
    public const PLUGIN_MIGRATIONS_FORBIDDEN = 'PLUGIN_MIGRATIONS_FORBIDDEN';
    public const PLUGIN_NAMESPACE_RESERVED = 'PLUGIN_NAMESPACE_RESERVED';
    public const PLUGIN_NOT_FOUND = 'PLUGIN_NOT_FOUND';
    public const PLUGIN_NOT_INSTALLED = 'PLUGIN_NOT_INSTALLED';
    public const PLUGIN_OPERATION_FORBIDDEN = 'PLUGIN_OPERATION_FORBIDDEN';
    public const PLUGIN_OWNERSHIP_VIOLATION = 'PLUGIN_OWNERSHIP_VIOLATION';
    public const PLUGIN_PACKAGE_INVALID = 'PLUGIN_PACKAGE_INVALID';
    public const PLUGIN_PURGE_FORBIDDEN = 'PLUGIN_PURGE_FORBIDDEN';
    public const PLUGIN_RECOVERY_REQUIRED = 'PLUGIN_RECOVERY_REQUIRED';
    public const PLUGIN_SIGNATURE_INVALID = 'PLUGIN_SIGNATURE_INVALID';
    /** 线上错误码为 PLUGIN_STATE_TRANSITION_INVALID，常量名按 4 词上限取短名 */
    public const PLUGIN_STATE_INVALID = 'PLUGIN_STATE_TRANSITION_INVALID';
    public const PLUGIN_VERSION_INCOMPATIBLE = 'PLUGIN_VERSION_INCOMPATIBLE';
    public const POST_NAME_TAKEN = 'POST_NAME_TAKEN';
    public const POST_NOT_FOUND = 'POST_NOT_FOUND';
    public const RATE_LIMITED = 'RATE_LIMITED';
    public const ROLE_NAME_TAKEN = 'ROLE_NAME_TAKEN';
    public const SELF_LOCKOUT = 'SELF_LOCKOUT';
    public const SESSION_EXPIRED = 'SESSION_EXPIRED';
    public const SETUP_ALREADY_INSTALLED = 'SETUP_ALREADY_INSTALLED';
    public const SETUP_IN_PROGRESS = 'SETUP_IN_PROGRESS';
    public const SETUP_TOKEN_INVALID = 'SETUP_TOKEN_INVALID';
    public const STALE_VERSION = 'STALE_VERSION';
    public const STREAM_AUTHZ_REVOKED = 'STREAM_AUTHZ_REVOKED';
    public const STREAM_DURATION_LIMIT = 'STREAM_DURATION_LIMIT';
    public const STREAM_IDLE_TIMEOUT = 'STREAM_IDLE_TIMEOUT';
    public const STREAM_LIMIT_REACHED = 'STREAM_LIMIT_REACHED';
    public const SUDO_CHALLENGE_CONSUMED = 'SUDO_CHALLENGE_CONSUMED';
    public const SUDO_CHALLENGE_INVALID = 'SUDO_CHALLENGE_INVALID';
    public const SUDO_REQUIRED = 'SUDO_REQUIRED';
    public const SYSTEM_ROLE_READONLY = 'SYSTEM_ROLE_READONLY';
    public const SYSTEM_UPDATE_OPERATION_FORBIDDEN = 'SYSTEM_UPDATE_OPERATION_FORBIDDEN';
    public const TASK_NOT_FOUND = 'TASK_NOT_FOUND';
    public const TASK_RUN_NOT_DOWNLOADABLE = 'TASK_RUN_NOT_DOWNLOADABLE';
    public const TASK_RUN_NOT_FOUND = 'TASK_RUN_NOT_FOUND';
    public const TASK_SCHEDULE_INVALID = 'TASK_SCHEDULE_INVALID';
    public const UNAUTHENTICATED = 'UNAUTHENTICATED';
    public const UPDATE_NOT_AVAILABLE = 'UPDATE_NOT_AVAILABLE';
    public const USERNAME_TAKEN = 'USERNAME_TAKEN';
    public const USER_DISABLE_BLOCKED = 'USER_DISABLE_BLOCKED';
    public const USER_NOT_FOUND = 'USER_NOT_FOUND';
    public const VALIDATION_FAILED = 'VALIDATION_FAILED';
    public const WEB_CHANNEL_DISABLED = 'WEB_CHANNEL_DISABLED';
    public const WRITE_OUTCOME_UNKNOWN = 'WRITE_OUTCOME_UNKNOWN';

    /** @var array<string, int> code => HTTP 状态 */
    public const HTTP_STATUS = [
        'ANNOUNCEMENT_NOT_FOUND' => 404,
        'ASSEMBLY_INTEGRITY_FAILED' => 503,
        'ASSEMBLY_MISMATCH' => 409,
        'CAPTCHA_INVALID' => 422,
        'CONNECTION_BUDGET_EXCEEDED' => 409,
        'CREDENTIAL_INVALID' => 401,
        'CSRF_REJECTED' => 403,
        'DATA_SCOPE_INVALID' => 422,
        'DB_CONNECTION_FAILED' => 422,
        'DEPENDENCY_UNAVAILABLE' => 503,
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
        'LIFECYCLE_LEASE_LOST' => 409,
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
        'MIGRATION_BRIDGE_REQUIRED' => 409,
        'MIGRATION_CHECKSUM_MISMATCH' => 409,
        'NETWORK_BOUNDARY_REJECTED' => 403,
        'NOT_FOUND' => 404,
        'PERMISSION_DENIED' => 403,
        'PLUGIN_ALREADY_DISABLED' => 409,
        'PLUGIN_ALREADY_ENABLED' => 409,
        'PLUGIN_ALREADY_INSTALLED' => 409,
        'PLUGIN_BROKEN' => 503,
        'PLUGIN_BUSY' => 409,
        'PLUGIN_CONTRACT_CONFLICT' => 409,
        'PLUGIN_DB_EXTENSION_MISSING' => 422,
        'PLUGIN_DB_INCOMPATIBLE' => 422,
        'PLUGIN_DEPENDENCY_BLOCKED' => 409,
        'PLUGIN_DEPENDENCY_MISSING' => 409,
        'PLUGIN_DISABLED' => 403,
        'PLUGIN_DOWNGRADE_FORBIDDEN' => 409,
        'PLUGIN_FILES_MISSING' => 503,
        'PLUGIN_MIGRATIONS_FORBIDDEN' => 422,
        'PLUGIN_NAMESPACE_RESERVED' => 422,
        'PLUGIN_NOT_FOUND' => 404,
        'PLUGIN_NOT_INSTALLED' => 409,
        'PLUGIN_OPERATION_FORBIDDEN' => 403,
        'PLUGIN_OWNERSHIP_VIOLATION' => 403,
        'PLUGIN_PACKAGE_INVALID' => 422,
        'PLUGIN_PURGE_FORBIDDEN' => 422,
        'PLUGIN_RECOVERY_REQUIRED' => 409,
        'PLUGIN_SIGNATURE_INVALID' => 422,
        'PLUGIN_STATE_TRANSITION_INVALID' => 409,
        'PLUGIN_VERSION_INCOMPATIBLE' => 409,
        'POST_NAME_TAKEN' => 409,
        'POST_NOT_FOUND' => 404,
        'RATE_LIMITED' => 429,
        'ROLE_NAME_TAKEN' => 409,
        'SELF_LOCKOUT' => 403,
        'SESSION_EXPIRED' => 401,
        'SETUP_ALREADY_INSTALLED' => 409,
        'SETUP_IN_PROGRESS' => 409,
        'SETUP_TOKEN_INVALID' => 403,
        'STALE_VERSION' => 409,
        'STREAM_AUTHZ_REVOKED' => 403,
        'STREAM_DURATION_LIMIT' => 408,
        'STREAM_IDLE_TIMEOUT' => 408,
        'STREAM_LIMIT_REACHED' => 429,
        'SUDO_CHALLENGE_CONSUMED' => 409,
        'SUDO_CHALLENGE_INVALID' => 422,
        'SUDO_REQUIRED' => 403,
        'SYSTEM_ROLE_READONLY' => 403,
        'SYSTEM_UPDATE_OPERATION_FORBIDDEN' => 403,
        'TASK_NOT_FOUND' => 404,
        'TASK_RUN_NOT_DOWNLOADABLE' => 409,
        'TASK_RUN_NOT_FOUND' => 404,
        'TASK_SCHEDULE_INVALID' => 422,
        'UNAUTHENTICATED' => 401,
        'UPDATE_NOT_AVAILABLE' => 409,
        'USERNAME_TAKEN' => 409,
        'USER_DISABLE_BLOCKED' => 409,
        'USER_NOT_FOUND' => 404,
        'VALIDATION_FAILED' => 422,
        'WEB_CHANNEL_DISABLED' => 403,
        'WRITE_OUTCOME_UNKNOWN' => 503,
    ];

    /** @var list<string> 契约声明的全部错误码 */
    public const ALL = ['ANNOUNCEMENT_NOT_FOUND', 'ASSEMBLY_INTEGRITY_FAILED', 'ASSEMBLY_MISMATCH', 'CAPTCHA_INVALID', 'CONNECTION_BUDGET_EXCEEDED', 'CREDENTIAL_INVALID', 'CSRF_REJECTED', 'DATA_SCOPE_INVALID', 'DB_CONNECTION_FAILED', 'DEPENDENCY_UNAVAILABLE', 'DEPT_NAME_TAKEN', 'DEPT_NOT_EMPTY', 'DEPT_NOT_FOUND', 'DEPT_REQUIRED', 'DICT_ITEM_TAKEN', 'DICT_TYPE_TAKEN', 'FILE_NOT_FOUND', 'FILE_TOO_LARGE', 'FILE_TYPE_NOT_ALLOWED', 'IDEMPOTENCY_KEY_REUSED', 'INTERNAL_ERROR', 'LAST_ADMIN', 'LIFECYCLE_LEASE_LOST', 'LIFECYCLE_REQUEST_NOT_FOUND', 'MCP_BAD_ARGUMENT', 'MCP_FORBIDDEN', 'MCP_GATE_MISSING', 'MCP_HIGH_RISK_NOT_OPEN', 'MCP_IDEMPOTENCY_REQUIRED', 'MCP_ORIGIN_REJECTED', 'MCP_RATE_LIMITED', 'MCP_TARGET_REJECTED', 'MCP_TOOL_FAILED', 'MCP_UNAUTHORIZED', 'MENU_DEPTH_EXCEEDED', 'MENU_LOCKED', 'MENU_NOT_FOUND', 'MENU_URL_INVALID', 'MIGRATION_BRIDGE_REQUIRED', 'MIGRATION_CHECKSUM_MISMATCH', 'NETWORK_BOUNDARY_REJECTED', 'NOT_FOUND', 'PERMISSION_DENIED', 'PLUGIN_ALREADY_DISABLED', 'PLUGIN_ALREADY_ENABLED', 'PLUGIN_ALREADY_INSTALLED', 'PLUGIN_BROKEN', 'PLUGIN_BUSY', 'PLUGIN_CONTRACT_CONFLICT', 'PLUGIN_DB_EXTENSION_MISSING', 'PLUGIN_DB_INCOMPATIBLE', 'PLUGIN_DEPENDENCY_BLOCKED', 'PLUGIN_DEPENDENCY_MISSING', 'PLUGIN_DISABLED', 'PLUGIN_DOWNGRADE_FORBIDDEN', 'PLUGIN_FILES_MISSING', 'PLUGIN_MIGRATIONS_FORBIDDEN', 'PLUGIN_NAMESPACE_RESERVED', 'PLUGIN_NOT_FOUND', 'PLUGIN_NOT_INSTALLED', 'PLUGIN_OPERATION_FORBIDDEN', 'PLUGIN_OWNERSHIP_VIOLATION', 'PLUGIN_PACKAGE_INVALID', 'PLUGIN_PURGE_FORBIDDEN', 'PLUGIN_RECOVERY_REQUIRED', 'PLUGIN_SIGNATURE_INVALID', 'PLUGIN_STATE_TRANSITION_INVALID', 'PLUGIN_VERSION_INCOMPATIBLE', 'POST_NAME_TAKEN', 'POST_NOT_FOUND', 'RATE_LIMITED', 'ROLE_NAME_TAKEN', 'SELF_LOCKOUT', 'SESSION_EXPIRED', 'SETUP_ALREADY_INSTALLED', 'SETUP_IN_PROGRESS', 'SETUP_TOKEN_INVALID', 'STALE_VERSION', 'STREAM_AUTHZ_REVOKED', 'STREAM_DURATION_LIMIT', 'STREAM_IDLE_TIMEOUT', 'STREAM_LIMIT_REACHED', 'SUDO_CHALLENGE_CONSUMED', 'SUDO_CHALLENGE_INVALID', 'SUDO_REQUIRED', 'SYSTEM_ROLE_READONLY', 'SYSTEM_UPDATE_OPERATION_FORBIDDEN', 'TASK_NOT_FOUND', 'TASK_RUN_NOT_DOWNLOADABLE', 'TASK_RUN_NOT_FOUND', 'TASK_SCHEDULE_INVALID', 'UNAUTHENTICATED', 'UPDATE_NOT_AVAILABLE', 'USERNAME_TAKEN', 'USER_DISABLE_BLOCKED', 'USER_NOT_FOUND', 'VALIDATION_FAILED', 'WEB_CHANNEL_DISABLED', 'WRITE_OUTCOME_UNKNOWN'];

    /** @var array<string, string> code => zh_CN/error.php 里的文案 key */
    public const MESSAGE_KEYS = [
        'ANNOUNCEMENT_NOT_FOUND' => 'announcement_not_found',
        'ASSEMBLY_INTEGRITY_FAILED' => 'assembly_integrity_failed',
        'ASSEMBLY_MISMATCH' => 'assembly_mismatch',
        'CAPTCHA_INVALID' => 'captcha_invalid',
        'CONNECTION_BUDGET_EXCEEDED' => 'connection_budget_exceeded',
        'CREDENTIAL_INVALID' => 'credential_invalid',
        'CSRF_REJECTED' => 'csrf_rejected',
        'DATA_SCOPE_INVALID' => 'data_scope_invalid',
        'DB_CONNECTION_FAILED' => 'db_connection_failed',
        'DEPENDENCY_UNAVAILABLE' => 'dependency_unavailable',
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
        'LIFECYCLE_LEASE_LOST' => 'lifecycle_lease_lost',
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
        'MIGRATION_BRIDGE_REQUIRED' => 'migration_bridge_required',
        'MIGRATION_CHECKSUM_MISMATCH' => 'migration_checksum_mismatch',
        'NETWORK_BOUNDARY_REJECTED' => 'network_boundary_rejected',
        'NOT_FOUND' => 'not_found',
        'PERMISSION_DENIED' => 'permission_denied',
        'PLUGIN_ALREADY_DISABLED' => 'plugin_already_disabled',
        'PLUGIN_ALREADY_ENABLED' => 'plugin_already_enabled',
        'PLUGIN_ALREADY_INSTALLED' => 'plugin_already_installed',
        'PLUGIN_BROKEN' => 'plugin_broken',
        'PLUGIN_BUSY' => 'plugin_busy',
        'PLUGIN_CONTRACT_CONFLICT' => 'plugin_contract_conflict',
        'PLUGIN_DB_EXTENSION_MISSING' => 'plugin_db_extension_missing',
        'PLUGIN_DB_INCOMPATIBLE' => 'plugin_db_incompatible',
        'PLUGIN_DEPENDENCY_BLOCKED' => 'plugin_dependency_blocked',
        'PLUGIN_DEPENDENCY_MISSING' => 'plugin_dependency_missing',
        'PLUGIN_DISABLED' => 'plugin_disabled',
        'PLUGIN_DOWNGRADE_FORBIDDEN' => 'plugin_downgrade_forbidden',
        'PLUGIN_FILES_MISSING' => 'plugin_files_missing',
        'PLUGIN_MIGRATIONS_FORBIDDEN' => 'plugin_migrations_forbidden',
        'PLUGIN_NAMESPACE_RESERVED' => 'plugin_namespace_reserved',
        'PLUGIN_NOT_FOUND' => 'plugin_not_found',
        'PLUGIN_NOT_INSTALLED' => 'plugin_not_installed',
        'PLUGIN_OPERATION_FORBIDDEN' => 'plugin_operation_forbidden',
        'PLUGIN_OWNERSHIP_VIOLATION' => 'plugin_ownership_violation',
        'PLUGIN_PACKAGE_INVALID' => 'plugin_package_invalid',
        'PLUGIN_PURGE_FORBIDDEN' => 'plugin_purge_forbidden',
        'PLUGIN_RECOVERY_REQUIRED' => 'plugin_recovery_required',
        'PLUGIN_SIGNATURE_INVALID' => 'plugin_signature_invalid',
        'PLUGIN_STATE_TRANSITION_INVALID' => 'plugin_state_transition_invalid',
        'PLUGIN_VERSION_INCOMPATIBLE' => 'plugin_version_incompatible',
        'POST_NAME_TAKEN' => 'post_name_taken',
        'POST_NOT_FOUND' => 'post_not_found',
        'RATE_LIMITED' => 'rate_limited',
        'ROLE_NAME_TAKEN' => 'role_name_taken',
        'SELF_LOCKOUT' => 'self_lockout',
        'SESSION_EXPIRED' => 'session_expired',
        'SETUP_ALREADY_INSTALLED' => 'setup_already_installed',
        'SETUP_IN_PROGRESS' => 'setup_in_progress',
        'SETUP_TOKEN_INVALID' => 'setup_token_invalid',
        'STALE_VERSION' => 'stale_version',
        'STREAM_AUTHZ_REVOKED' => 'stream_authz_revoked',
        'STREAM_DURATION_LIMIT' => 'stream_duration_limit',
        'STREAM_IDLE_TIMEOUT' => 'stream_idle_timeout',
        'STREAM_LIMIT_REACHED' => 'stream_limit_reached',
        'SUDO_CHALLENGE_CONSUMED' => 'sudo_challenge_consumed',
        'SUDO_CHALLENGE_INVALID' => 'sudo_challenge_invalid',
        'SUDO_REQUIRED' => 'sudo_required',
        'SYSTEM_ROLE_READONLY' => 'system_role_readonly',
        'SYSTEM_UPDATE_OPERATION_FORBIDDEN' => 'system_update_operation_forbidden',
        'TASK_NOT_FOUND' => 'task_not_found',
        'TASK_RUN_NOT_DOWNLOADABLE' => 'task_run_not_downloadable',
        'TASK_RUN_NOT_FOUND' => 'task_run_not_found',
        'TASK_SCHEDULE_INVALID' => 'task_schedule_invalid',
        'UNAUTHENTICATED' => 'unauthenticated',
        'UPDATE_NOT_AVAILABLE' => 'update_not_available',
        'USERNAME_TAKEN' => 'username_taken',
        'USER_DISABLE_BLOCKED' => 'user_disable_blocked',
        'USER_NOT_FOUND' => 'user_not_found',
        'VALIDATION_FAILED' => 'validation_failed',
        'WEB_CHANNEL_DISABLED' => 'web_channel_disabled',
        'WRITE_OUTCOME_UNKNOWN' => 'write_outcome_unknown',
    ];

    /** @var list<string> 通用码：接口不必逐个声明 */
    public const COMMON = ['CSRF_REJECTED', 'INTERNAL_ERROR', 'PERMISSION_DENIED', 'RATE_LIMITED', 'UNAUTHENTICATED', 'VALIDATION_FAILED'];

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
