你是 SandAdmin 1.x 核心硬代码工程师（Antigravity Neon）。请彻底修复 Carbon 安全审计对 PR #223（分支 `feat/sandai-core-engine-1218`）检出的全部 3 项 P1 阻断项（以及关键 P2），并确保律序等插件通过 `AiExtension` 注册权限码与作用域时无需改宿主主程序。不要提问，不要擅自合并 PR，不要触碰 pet_retail/进销存/brain6，结束清理全部临时文件。

完整 Carbon 安全审计报告已复制到上一层目录 `carbon-pr223-pr233.md`，请先完整阅读 PR #223 章节。

## 必须修复的 3 项 P1 安全阻断
1. **[PR223-P1-01] 知识库 HTTP 检索与集合列表跨业务域越权与脱敏旁路**：
   - 在 `AiAdminController::searchKnowledge()` 与 `collections()` 中，基于 `$factory->usableAgents(self::ORG_ID, $actorId)` 汇总当前操作人获准访问的 `knowledgeScopes` 集合，强制只允许在获准交集作用域内检索与列举（无任何获准作用域返回 `403 PERMISSION_DENIED`），或将全局调试拆独立高权限码 `ai:knowledge:debug`。
   - `searchKnowledge()` 返回前统一经 `AiRedactor::redactArray()` 脱敏并落审计。
   - 同时确认 `AiExtension` / 插件注册的领域权限码（如 `lvxu:case:index`、`lvxu:assistant:chat`）能被 SandAI 权限探针自然识别，无需插件修改主程序。
2. **[PR223-P1-02] `AiAdminController` 脱离内核统一 `PrincipalProvider` 与绕过 `must_change_password`**：
   - `AiAdminController` 统一接入 `BizKernel::fromWebman()->principal->resolve($request)` 获取当前 `OrgActor`（自动走会话校验、回填 `RequestContext` 的 `authzVersion` 并强制执行 `MustChangePasswordPolicy`）。
   - 在 `DatabasePermissionProbe::activeActor()` SQL 中增加 `must_change_password` 拦截（双库布尔兼容），防止非 HTTP 入口绕过强制改密。
3. **[PR223-P1-03] `OutboundAddressGate` 漏拦 NAT64/SIIT IPv6 及明文 HTTP 校验分裂**：
   - 在 `OutboundAddressGate::isNonPublicIp()` 中先以 `filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false` 作为基线拒绝，再叠加补齐 IPv6 段：`64:ff9b::/96`、`64:ff9b:1::/48`、`::ffff:0:0:0/96`、`2002::/16`、`2001::/23`、`100::/64`、`fec0::/10`。
   - `AiProviderService::endpoint()` 统一调用 `!OutboundAddressGate::isNonPublicIp($ip)` 消除双口径，并在 `AiProviderService::test()` 和 `SseUpstreamConnection::__construct()` 增加运行期断言：当 `$scheme === 'http'` 时，钉住的 `$ips` 若含任何公网地址立即阻断。
4. **顺手修掉 P2 的 TLS 下限与密钥擦除**：`SseUpstreamConnection` 收紧为 TLS 1.2+，`close()` 时清零 `$this->writeBuffer = ''`。

## 验证与交付
- 为以上 3 项 P1 补齐针对性安全回归测试（含跨作用域检索 403、`must_change_password=true` 调 AI 接口 403、NAT64 IPv6 `64:ff9b::169.254.169.254` SSRF 拦截）。
- 跑通 `tools/pre-merge.sh --fast`、PHPStan max 与 PHPUnit，提交并推送到 `origin/feat/sandai-core-engine-1218`。
- 输出简洁中文总结（含新 commit SHA 与测试结果）。
