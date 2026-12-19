你是 SandAdmin 1.x 独立终审审计官（只读，不得修改任何文件，不得合并 PR）。请对 `origin/release/1x-sandai-ready-1219`（PR #235，最新提交应包含 `a38bc50d`）做合入 `main` 前的最终复核，重点核验上一轮 BLOCK 检出的 5 个阻断项是否全部关闭，用简洁中文输出，末尾必须明确给出 `VERDICT: APPROVE` 或 `VERDICT: BLOCK`。

核验清单：
1. **零律序（`lvxu`）残留**：确认 `git ls-tree -r --name-only origin/release/1x-sandai-ready-1219 server/plugin/lvxu` 为空，且 `admin-web/`、菜单、路由与 `PermissionRegistry.php` / `plugin-routes.generated.json` 中均无律序业务残留。
2. **`--reconfigure` 保留既有密钥**：确认 `SandInstallCommand.php`、`InstallEnvironment.php`、`SetupEnvironment.php` 在 `--reconfigure` 时增量合并并保留合法既有密钥（含 `v2=` 等轮换格式）。
3. **收敛公开状态接口匿名探库**：确认 `SetupService.php` 与 `SetupController.php` 已有 `install.lock` 时直接返回不探库，未落锁且有配置时受 IP 限流与 `SetupToken` 拦截。
4. **口令 12 位按字符数校验**：确认 `AdminInitializer.php` 与 `SetupService.php` 使用 `mb_strlen($password, 'UTF-8')`。
5. **知识库集合列举脱敏与审计**：确认 `AiAdminController::collections()` 经 `AiRedactor::redactArray()` 脱敏并写成功/拒绝审计事件。

若 5 项全部通过且无新的 P0/P1 阻断回归，明确输出 `VERDICT: APPROVE`；否则输出 `VERDICT: BLOCK` 并列出最小修复点。
