套餐名：Devin Max（Plan: Max；teamsTier=17，即 TEAMS_TIER_DEVIN_MAX；isTeams=false、isEnterprise=false）
是否团队管理员：是（本地 UserStatus 的 DevinPlanInfo.is_admin=true）
有没有能看用量的命令：有，交互会话内 `/usage` 可看当前/恢复会话的估算 credit/ACU 用量；未查到 shell 级 `devin usage` 或账号总用量命令

## 证据摘要

- 应用内置 CLI 路径：`/Applications/Devin.app/Contents/Resources/app/extensions/windsurf/devin/bin/devin`；`devin` 不在 PATH。
- `devin --help` 有 `auth status`、`models list`、`cloud drs whoami`，没有 shell 级 `usage` 子命令。
- `auth --process-model in-process status` 输出：Tier 为 `Devin Max`，Plan 为 `Max`，Enterprise 为 `no`，Team membership 为 `Approved`。
- `~/Library/Application Support/Devin/User/globalStorage/state.vscdb` 中 `cachedPlanInfoData`：planName=`Max`、teamsTier=`17`、isFreeOrTrial=`false`、hasBillingWritePermissions=`false`。
- 应用内建代码中的枚举定义：teamsTier `17` = `TEAMS_TIER_DEVIN_MAX`。
- 同一 `state.vscdb` 的 `windsurfAuthStatus.userStatusProtoBinaryBase64` 按应用内 schema 解码后：plan_name=`Max`、is_teams=`false`、is_enterprise=`false`、is_devin=`true`、devin_info.is_admin=`true`。
- Devin CLI 文档 `reference/commands.mdx` 写明 `/usage` 是交互会话内 slash command，用于显示该会话估算 credit/ACU 用量；`/session-stats` 是更完整的会话统计。它们不是独立的 shell 级账号用量命令。
- `~/.codeium/windsurf/user_settings.pb` 只有 5 字节，未提供可用套餐/角色证据；`~/.config/devin` 未见套餐或角色字段。
- 已跳过并不记录 token、key、cookie、password 等敏感值。

=== RUN COMPLETE ===
