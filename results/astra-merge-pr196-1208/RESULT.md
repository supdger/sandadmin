# SandIAM 核心底座 PR #196 Astra 6.2 最终审放结果

- 实际合入主干：无
- Astra 推荐：MERGE_ORDER: NONE
- Astra 退出码：0

---

MERGE_ORDER: NONE

1. **体系隔离未完全通过。** 已确认 8 张 `iam_*` 表、独立 `Sandadmin\Module\SandIam` 命名空间、RS256 签名密钥和访问令牌 Audience。业务路由位于 `/api/iam/v1/*`，Discovery 与 JWKS 位于 `/.well-known/*`。但本机开发登录开启时，后台身份入口仅排除可识别的 IAM JWT，未验证其余凭据是否属于平台会话，因此不能确认两套凭据完全隔离。[后台身份入口](/Users/supdger/agent-work/assistant/astra-merge-pr196-1208/repo/server/src/Http/DevPrincipal.php:42)

2. **安全与协议未通过。** 已核实 S256 PKCE、回调地址精确匹配、授权码一次性核销、刷新令牌轮换与重放整族吊销。密码和客户端密钥使用 Argon2id，签名私钥加密落库，JWKS 输出公钥。以下问题阻塞放行。

   - **授权范围失效。** 签发端只要求 scope 包含 `openid`，其余请求范围原样签入。资源端也未检查对应权限，仅获 `openid` 的应用令牌仍可修改用户资料、冻结账号。[授权逻辑](/Users/supdger/agent-work/assistant/astra-merge-pr196-1208/repo/server/src/Module/SandIam/OAuthService.php:46) · [账户操作](/Users/supdger/agent-work/assistant/astra-merge-pr196-1208/repo/server/src/Module/SandIam/SandIamController.php:99)
   - **租户停用后仍可续签。** 既有访问令牌和刷新流程均未复核租户状态，已停用租户的会话仍可访问资源并续期。[访问校验](/Users/supdger/agent-work/assistant/astra-merge-pr196-1208/repo/server/src/Module/SandIam/PasswordUserService.php:141) · [刷新流程](/Users/supdger/agent-work/assistant/astra-merge-pr196-1208/repo/server/src/Module/SandIam/OAuthService.php:179)
   - **认证时间失真。** ID Token 的 `auth_time` 取授权码创建时刻，旧会话重新授权会被客户端误判为刚完成认证。登录失败路径还只对存在且启用的账号执行密码哈希校验，存在账号枚举的时序差异。[认证时间来源](/Users/supdger/agent-work/assistant/astra-merge-pr196-1208/repo/server/src/Module/SandIam/SandIamStore.php:259) · [密码校验](/Users/supdger/agent-work/assistant/astra-merge-pr196-1208/repo/server/src/Module/SandIam/PasswordUserService.php:100)

3. **迁移合规，测试完整性未通过。** 双库新增迁移均为 `0040–0047`，各有回退文件。封存的 `0001–0007` SQL 未改，未发现新增 PHPStan 豁免。新增 IAM 集成测试使用真库且无跳过标记，但有固定返回回环地址的请求桩。另有 9 条生成的 HTTP 成功路径均标记为 `incomplete`。[请求桩](/Users/supdger/agent-work/assistant/astra-merge-pr196-1208/repo/server/tests/Integration/Module/SandIam/SandIamSecurityTest.php:324) · [契约测试](/Users/supdger/agent-work/assistant/astra-merge-pr196-1208/repo/server/tests/Contract/Generated/SandiamContractTest.php:64)

4. **CI 与范围通过。** 本地分支及完整 HEAD 与快照一致。`7e79f8e8` 的 GitHub Actions **18/18 成功，0 失败、0 挂起**。PR 差异未触碰 `pet_retail`、进销存或旧 `sand-package`。本轮只读核对源码与快照，未重跑 CI 或执行合并。[本地 CI 快照](/Users/supdger/agent-work/assistant/astra-merge-pr196-1208/prs/pr-196.meta.txt)

模型实录为 `gpt-6.2-astra/high/openai`。子任务请求配置与实录一致，`astra62medium__tokens` 为 `gpt-6.2-astra/medium`，`astra62high__oauth` 为 `gpt-6.2-astra/high`，`sol61medium__gates` 为 `gpt-6.1-sol/medium`，provider 均为 `openai`。

=== AUDIT REPORT END ===
=== RUN COMPLETE ===
