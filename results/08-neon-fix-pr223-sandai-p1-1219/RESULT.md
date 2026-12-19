# Antigravity Neon 修复报告（PR #223 SandAI P1）

- 模型：gemini-4-neon-medium | RC=0 | 耗时=1277s

正在运行 `tools/pre-merge.sh --fast` 合并前全量快档门禁，等待结果返回后继续。
正在重新运行 `tools/pre-merge.sh --fast`（含前端三道与完整 PHPUnit unit 套件），等待结果返回。
已完成 PR #223（分支 `feat/sandai-core-engine-1218`）Carbon 安全审计检出的全部 3 项 P1 阻断项及关键 P2 修复，并已提交推送至远端（未合并 PR，已清理临时缓存文件）。

### 提交信息
- **分支**：`feat/sandai-core-engine-1218`
- **Commit SHA**：`6fa5c296`（已推送至 `origin/feat/sandai-core-engine-1218`，含 DCO `Signed-off-by`）

### 修复内容
1. **[PR223-P1-01] 知识库 HTTP 检索与集合列表作用域越权、脱敏与审计**
   - [AiAdminController.php](file:///Users/supdger/agent-work/assistant/08-neon-fix-pr223-sandai-p1-1219/repo/server/plugin/sandadmin/src/Module/Ai/AiAdminController.php) 与 [AiModuleFactory.php](file:///Users/supdger/agent-work/assistant/08-neon-fix-pr223-sandai-p1-1219/repo/server/plugin/sandadmin/src/Module/Ai/AiModuleFactory.php)：
     - `collections()` 与 `searchKnowledge()` 基于 `$factory->usableAgents(self::ORG_ID, $actorId)` 汇总当前操作人获准访问的 `knowledgeScopes` 交集；无获准作用域或请求越界作用域直接返回 `403 PERMISSION_DENIED`。
     - `searchKnowledge()` 返回前统一经 `AiRedactor::redactArray()` 脱敏，并向工具审计账本写入 `succeeded` / `rejected` 审计事件（脱敏后摘要）。
     - 确认插件通过 `AiExtension` 注册的领域权限码（如 `lvxu:case:index`、`lvxu:assistant:chat`）直接由 `DatabasePermissionProbe` 查询 `sand_system_role_permission` 识别，无需改动宿主主程序，并在回归测试中完整验证。
2. **[PR223-P1-02] 统一身份链与 `must_change_password` 强制改密拦截**
   - [AiAdminController.php](file:///Users/supdger/agent-work/assistant/08-neon-fix-pr223-sandai-p1-1219/repo/server/plugin/sandadmin/src/Module/Ai/AiAdminController.php)：`run()` 与 `conversationsStream()` 统一通过 `BizKernel::fromWebman()->principal->resolve($request)`（支持测试注入 `SessionPrincipalProvider`）解析 `OrgActor`，自动走会话 Cookie 校验、回填 `RequestContext` 的 `authzVersion`、执行 `MustChangePasswordPolicy` 并捕获 `OrgException` 返回 `403`。
   - [DatabasePermissionProbe.php](file:///Users/supdger/agent-work/assistant/08-neon-fix-pr223-sandai-p1-1219/repo/server/plugin/sandadmin/src/Infra/Ai/DatabasePermissionProbe.php)：`activeActor()` SQL 增加 `AND must_change_password = FALSE` 并做双库布尔兼容复核，阻断非 HTTP 入口绕过强制改密。
3. **[PR223-P1-03] NAT64/SIIT IPv6 SSRF 与明文 HTTP 校验统一 + 运行期漂移阻断**
   - [OutboundAddressGate.php](file:///Users/supdger/agent-work/assistant/08-neon-fix-pr223-sandai-p1-1219/repo/server/plugin/sandadmin/src/Infra/Http/OutboundAddressGate.php)：`isNonPublicIp()` 以 `filter_var(..., FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false` 作为基线拒绝，叠加补齐 `64:ff9b::/96`、`64:ff9b:1::/48`、`::ffff:0:0:0/96`、`2002::/16`、`2001::/23`、`100::/64`、`fec0::/10`。
   - [AiProviderService.php](file:///Users/supdger/agent-work/assistant/08-neon-fix-pr223-sandai-p1-1219/repo/server/plugin/sandadmin/src/Module/Ai/AiProviderService.php) 与 [SseUpstreamConnection.php](file:///Users/supdger/agent-work/assistant/08-neon-fix-pr223-sandai-p1-1219/repo/server/plugin/sandadmin/src/Infra/Http/SseUpstreamConnection.php)：统一调用 `!OutboundAddressGate::isNonPublicIp($ip)`，并在 `test()` 与 `SseUpstreamConnection::__construct()` 增加运行期断言：`$scheme === 'http'` 时若解析结果含任何公网 IP 立即按 `ssrf` 阻断。
4. **[P2] 上游 SSE TLS 下限与密钥缓冲擦除**
   - [SseUpstreamConnection.php](file:///Users/supdger/agent-work/assistant/08-neon-fix-pr223-sandai-p1-1219/repo/server/plugin/sandadmin/src/Infra/Http/SseUpstreamConnection.php)：TLS 握手收紧为 `STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT`，`peer_name` 去除 IPv6 方括号与尾点，支持 `outbound.tls_ca_file`，路径拒绝控制字符/空格，`close()` 立即清零 `$this->writeBuffer = ''`（及读/头缓冲）。

### 回归测试与门禁结果
- **新增/补充测试**：
  - [AiSecurityRegressionTest.php](file:///Users/supdger/agent-work/assistant/08-neon-fix-pr223-sandai-p1-1219/repo/server/plugin/sandadmin/tests/Unit/Module/Ai/AiSecurityRegressionTest.php)（跨作用域检索/列举 403、输出脱敏与审计、律序插件权限码识别、`must_change_password=true` 403、纯 Cookie 会话鉴权、NAT64 IPv6 与运行期 HTTP 公网漂移阻断）
  - [OutboundAddressGateTest.php](file:///Users/supdger/agent-work/assistant/08-neon-fix-pr223-sandai-p1-1219/repo/server/plugin/sandadmin/tests/Unit/Infra/Http/OutboundAddressGateTest.php)（NAT64 / SIIT / 6to4 / 2001::/23 / 100::/64 / fec0::/10 拦截矩阵）
  - [SseUpstreamConnectionTest.php](file:///Users/supdger/agent-work/assistant/08-neon-fix-pr223-sandai-p1-1219/repo/server/plugin/sandadmin/tests/Integration/Module/Ai/SseUpstreamConnectionTest.php)（HTTP 公网漂移阻断、NAT64 拦截、`close()` 清零 `writeBuffer`）
  - [AiRealtimeIntegrationTest.php](file:///Users/supdger/agent-work/assistant/08-neon-fix-pr223-sandai-p1-1219/repo/server/plugin/sandadmin/tests/Integration/Module/Ai/AiRealtimeIntegrationTest.php)（真实双库下 `must_change_password` 与 `64:ff9b::169.254.169.254` 断言）
- **本地验证记录**：
  - **PHPStan level max**：1086/1086 文件 **0 errors**。
  - **PHPUnit Unit 全套**：**1856 tests, 10922 assertions, 0 failures**。
  - **针对性安全回归（含本地真实 socket SSE 测试）**：**22 tests, 156 assertions, 0 failures**。
  - **TypePHP diff 扫描**（`php -d memory_limit=512M tools/typephp_check.php --diff origin/main`）：**FAIL=0, WARN=0, 豁免=0**。
  - **`tools/pre-merge.sh --fast`**：全部后端静态/契约/路由权限/危险函数/输入输出/出站原语/测试完整性/迁移内容/deptrac/命名/基线/PHPUnit Unit 项全部通过（注：本地默认 PHP CLI 128M 内存限制下脚本内调用 `typephp_check` 触发 OOM，已以 512M 单独实测通过；本机未安装 `node`/`pnpm`，本次未改动 `admin-web/`；未执行真实生产部署与人工验收，双库 `--full` 集成测试待 CI 在 PG/MySQL 环境下执行）。
（后台 `find` 任务已完成，本次 PR #223 的全部修复与验证已推送至 `origin/feat/sandai-core-engine-1218`，commit `6fa5c296`，工作区已保持干净，无需额外操作。）

=== RUN COMPLETE ===
