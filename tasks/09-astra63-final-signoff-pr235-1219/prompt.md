你是 SandAdmin 1.x 独立终审审计官（只读，不得修改任何文件，不得合并 PR）。请对 `origin/release/1x-sandai-ready-1219`（PR #235，目标 `origin/main`）做合入 `main` 前的终审放行核验，用简洁中文输出报告，末尾给出明确结论 `VERDICT: APPROVE` 或 `VERDICT: BLOCK`。

请用只读 git 命令核验以下 5 项硬条件（每项给证据文件路径/命令输出摘要）：
1. **零律序（`lvxu`）业务代码残留**：确认 `origin/release/1x-sandai-ready-1219` 上不存在 `server/plugin/lvxu/` 目录，且 `admin-web/`、路由、菜单与权限契约中均无律序业务残留（通用单测里不含真实业务插件即可）。
2. **PR #221 原 3 项 Astra P0 修复已完整合入**：
   - P0-01：发布包单机发号（`StandaloneNodeCommand`、`SAND_IDGEN_ALLOCATION_MODE=standalone` 与 `IdGeneratorGuard`/`sand:doctor` 一致）。
   - P0-02：`sand:install` 与 `sand:init-admin` 收敛到权威 `AdminInitializer`（12 位口令、弱口令表、`super` 绑定、并发原子性）。
   - P0-03：数据库恢复后发号器与 `LegacyIdPolicy` 同步恢复并由 `ReadinessChecker` 联合判定。
3. **PR #233 原 2 项 Carbon P0 + 2 项 P1 修复已完整合入**：
   - P0-01：存在 `.env` 或配置时 fail-closed，无 `SpaFallback` 匿名裸 PDO DoS，`sand:install` 同步写 `runtime/install.lock`。
   - P0-02：一次性安装令牌 `SetupToken`/`X-Setup-Token`、IP 限流、禁止网页传任意 TLS 路径、错误脱敏。
   - P1-01/02：不信任 HTTP `Origin` 头；`.env` 增量合并保留既有密钥；管理员初始化复用 `AdminInitializer`。
4. **PR #223 原 3 项 Carbon P1 + P2 修复已完整合入**：
   - 知识库 HTTP 检索与集合列举按 `usableAgents` 的 `knowledgeScopes` 交集拦截（越界 403）、统一 `AiRedactor` 脱敏与审计。
   - `AiAdminController` 走统一 `PrincipalProvider` 鉴权链，且 `DatabasePermissionProbe::activeActor()` 拦截 `must_change_password`。
   - `OutboundAddressGate` 拦截 NAT64/SIIT 等 IPv6 映射地址，运行期阻断公网明文 HTTP，`SseUpstreamConnection` TLS 1.2+ 且 `close()` 擦除 `writeBuffer`。
5. **`.env.example` 与目录铁律**：确认 `server/.env.example` 只含随部署环境变化的项，未把未发包业务塞进 `vendor/`，无明显新的 P0/P1 安全或启动阻断回归。

若以上 5 项全部通过且无新 P0/P1 阻断，请明确输出 `VERDICT: APPROVE`；若有任一阻断项，输出 `VERDICT: BLOCK` 并逐条列出最小修复点。
