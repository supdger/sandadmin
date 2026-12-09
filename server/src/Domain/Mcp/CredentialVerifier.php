<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Mcp;

/**
 * MCP 凭据校验端口（U-3/M-01）。
 * 开发构建可使用本机开发令牌；生产实现读取 sand_system_api_token
 * 并经权限版本链收口，调用方不区分凭据种类。
 */
interface CredentialVerifier
{
    /** 校验失败返回 null，不抛异常（失败原因记审计/日志，不给调用方细节）。 */
    public function verify(string $token): ?McpIdentity;
}
