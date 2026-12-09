# SandIAM 核心底座 PR #196 Astra 6.2 第二轮终审放行结果

- 实际合入主干：无
- Astra 推荐：MERGE_ORDER: NONE
- Astra 退出码：0

---

MERGE_ORDER: NONE

PR #196 仍有 4 处可定位的授权缺陷。指定快照记录的 HEAD 为 `9d44e05251bdef77ee4ede702b1f2981b27416bb`，分支为 `feat/sandiam-core-foundation-1208`，按检查名去重后 10/10 成功。[PR 与 CI 快照](</Users/supdger/agent-work/assistant/astra-merge-pr196-r2-1209/prs/pr-196.meta.txt>)

| 阻断 | 生产影响 | 合并前修复要求 |
|---|---|---|
| 1. 续签忽略请求的 `scope` | 刷新分支只传入 `refresh_token`，签发时直接取令牌家族的完整范围。客户端明确收窄为 `openid` 时，新访问令牌仍可能保留资料写入和冻结权限。[OAuthService.php:131](</Users/supdger/agent-work/assistant/astra-merge-pr196-r2-1209/repo/server/src/Module/SandIam/OAuthService.php:131>) · [签发位置:243](</Users/supdger/agent-work/assistant/astra-merge-pr196-r2-1209/repo/server/src/Module/SandIam/OAuthService.php:243>) | 校验显式请求的范围同时属于原授权和应用当前授权，越界返回 `invalid_scope`。按有效范围签发，并在真库测试中断言窄化后的令牌调用写接口返回 403。 |
| 2. 第一方登录未绑定机密客户端身份 | 登录接受调用者提供的同租户 `client_id`，校验产品用户密码后就按目标应用的全部 scope 签发访问令牌。机密应用的公开 ID 因而足以让持有有效产品账号的调用者取得标记为该应用的令牌。[PasswordUserService.php:109](</Users/supdger/agent-work/assistant/astra-merge-pr196-r2-1209/repo/server/src/Module/SandIam/PasswordUserService.php:109>) · [权限取值:126](</Users/supdger/agent-work/assistant/astra-merge-pr196-r2-1209/repo/server/src/Module/SandIam/PasswordUserService.php:126>) | 明确哪些客户端可走直接登录。对机密客户端验证其身份，或由服务端绑定受信任的登录客户端。补充仅提供机密应用公开 ID 时的拒绝断言。 |
| 3. 缺少 `profile` 仍可读取已存资料 | `GET /users/me` 要求 `profile`，但仅有 `openid` 的登录响应仍返回 `display_name`。仅有资料写权限的令牌也能从更新响应读回原显示名。[读取门禁:65](</Users/supdger/agent-work/assistant/astra-merge-pr196-r2-1209/repo/server/src/Module/SandIam/SandIamController.php:65>) · [登录返回:294](</Users/supdger/agent-work/assistant/astra-merge-pr196-r2-1209/repo/server/src/Module/SandIam/PasswordUserService.php:294>) · [更新返回:271](</Users/supdger/agent-work/assistant/astra-merge-pr196-r2-1209/repo/server/src/Module/SandIam/SandIamController.php:271>) | 登录、读取、更新响应统一按有效 scope 筛选资料字段。分别断言仅有 `openid` 的登录和缺少 `profile` 的更新响应不会披露已存显示名。 |
| 4. 未授予 `openid` 也会签发 ID Token | 应用可以登记不含 `openid` 的有效 scope 集合。此类应用通过密码登录取得刷新令牌后，续签仍会收到以该应用为受众的签名 ID Token。[ScopePolicy.php:71](</Users/supdger/agent-work/assistant/astra-merge-pr196-r2-1209/repo/server/src/Module/SandIam/ScopePolicy.php:71>) · [OAuthService.php:296](</Users/supdger/agent-work/assistant/astra-merge-pr196-r2-1209/repo/server/src/Module/SandIam/OAuthService.php:296>) | 仅在本次有效授权包含 `openid` 时签发 ID Token。加入无 `openid` 的应用登录后续签的真库断言。 |

其余复核结果如下。

- **停用与冻结**：租户停用、用户冻结后，续签均在令牌轮换前被拒绝。真库测试直接覆盖了停用租户续签；冻结用户已覆盖登录和访问拒绝，尚缺冻结后持原刷新令牌续签的直接断言。[续签状态检查](</Users/supdger/agent-work/assistant/astra-merge-pr196-r2-1209/repo/server/src/Module/SandIam/OAuthService.php:219>) · [停用租户回归](</Users/supdger/agent-work/assistant/astra-merge-pr196-r2-1209/repo/server/tests/Integration/Module/SandIam/SandIamSecurityTest.php:490>)
- **认证时间与 nonce**：授权码兑换和续签保留原始 `auth_time`，授权请求中的非空 `nonce` 原样进入首次兑换的 ID Token。[nonce 与续签断言](</Users/supdger/agent-work/assistant/astra-merge-pr196-r2-1209/repo/server/tests/Integration/Module/SandIam/SandIamSecurityTest.php:73>) · [原始认证时间断言](</Users/supdger/agent-work/assistant/astra-merge-pr196-r2-1209/repo/server/tests/Integration/Module/SandIam/SandIamSecurityTest.php:516>)
- **账号隔离、真库与迁移**：平台后台与 SandIAM 产品凭据双向拒绝。新增集成测试使用真实 DBAL 连接，未发现新增 Fake、Stub、skip 或 incomplete。`0040–0047` 两库共 32 份升级和回退文件，全部成对；新增 `0048` 也成对，`0001–0007` 无差异。[跨体系拒绝测试](</Users/supdger/agent-work/assistant/astra-merge-pr196-r2-1209/repo/server/tests/Integration/Module/SandIam/SandIamSecurityTest.php:215>) · [真库连接入口](</Users/supdger/agent-work/assistant/astra-merge-pr196-r2-1209/repo/server/tests/Support/SandiamFixtureFactory.php:132>)

本轮为只读源码与快照复审，未在本地重跑数据库测试。主审实际记录为 `gpt-6.2-astra / high / openai`。三个子任务均请求继承父配置；`scope_claims` 和 `identity_renewal` 回报同一模型记录，`database_tests` 仅取得主线程记录，其实际配置未独立核实。
=== RUN COMPLETE ===
