仓库：supdger/sandadmin
分支：feat/sandiam-core-foundation-1208（PR #196）

任务目标：精准修复本轮 Astra 6.2 复审查出的 4 处 SandIAM 授权缺陷并补齐冻结用户续签直接断言，普通推送到 `feat/sandiam-core-foundation-1208`（严禁 force push、新建 PR 或合并 PR）。

必须全部修复的 4 项阻断：
1. **续签尊重并校验请求的 `scope`**（`server/src/Module/SandIam/OAuthService.php:131`、`:243`）
   - 刷新分支接收并校验显式请求的 `scope`：必须同时属于原授权范围和应用当前授权范围，越界返回 `invalid_scope`；按有效窄化后的范围签发新访问令牌，并在真库测试中断言窄化为 `openid` 后的令牌调用资料写接口返回 403。
2. **第一方密码登录绑定机密客户端身份**（`server/src/Module/SandIam/PasswordUserService.php:109`、`:126`）
   - 明确可走直接登录的客户端条件：机密客户端必须验证客户端身份（client secret），不允许仅凭公开 `client_id` + 产品用户密码就拿到该机密应用的全部 scope 令牌；补充仅提供机密应用公开 ID 时的拒绝真库断言。
3. **登录/读取/更新响应统一按有效 `scope` 过滤资料字段**（`server/src/Module/SandIam/SandIamController.php:65`、`:271`、`server/src/Module/SandIam/PasswordUserService.php:294`）
   - 缺少 `profile` 权限时，登录响应和资料更新响应都不得泄露已存 `display_name` 等资料字段；补充仅有 `openid` 的登录响应和缺少 `profile` 的更新响应均不披露 `display_name` 的真库断言。
4. **仅在有效授权包含 `openid` 时签发 ID Token**（`server/src/Module/SandIam/ScopePolicy.php:71`、`server/src/Module/SandIam/OAuthService.php:296`）
   - 不含 `openid` 的授权在登录和续签时均不得签发 ID Token；补充无 `openid` 应用登录后续签不返回 ID Token 的真库断言，并顺手补齐冻结用户持原刷新令牌续签被拒的直接真库断言。

约束与验收：
- 严禁触碰 `pet_retail`、进销存、旧 `sand-package` 或封存的 `0001-0007` SQL，严禁新增 PHPStan 豁免、集成测试 Fake/Stub 或跳过标记。
- 跑通 `bash tools/pre-merge.sh --fast`、`python3 tools/naming_check.py code`、`php tools/check-test-integrity.php` 与 SandIAM 真库集成测试。
- 普通 `git push origin HEAD:feat/sandiam-core-foundation-1208`，在 `RESULT.md` 首段用 3 行要点写清提交 SHA、4 项修复核验与测试计数，末行输出 `=== RUN COMPLETE ===`。
