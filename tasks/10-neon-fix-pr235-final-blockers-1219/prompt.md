你是 SandAdmin 1.x 核心安全修复工程师。当前工作目录是 `supdger/sandadmin` 仓库的 `release/1x-sandai-ready-1219` 分支（PR #235），同级上层目录有一份 Astra 6.3 终审报告 `../astra-pr235-signoff.md` 可供对照。

请在 `release/1x-sandai-ready-1219` 分支上一次性完成以下 5 项修复（严禁合并 PR，严禁改写历史，严禁触碰 `pet_retail`、进销存、`brain6`）：

1. **彻底清退全部律序（`lvxu`）业务代码残留**
   - 彻底删除 `server/plugin/lvxu/` 整个目录（18 个文件）及对它的全部引用。
   - 彻底删除 `admin-web/src/pages/lvxu/`、`admin-web/src/routes/modules/lvxu.tsx` 以及 `admin-web/` 中任何律序菜单、路由、API 与测试引用。
   - 重跑 `php tools/contract-build`（及对应生成脚本），彻底清除 `PermissionRegistry.php`、`plugin-routes.generated.json` 与一切契约生成物中的律序业务项（仅保留通用的 SandAI 扩展机制与中性测试夹具）。
   - 用 `git ls-tree -r --name-only HEAD server/plugin/lvxu` 确认返回为空。

2. **修复 `--reconfigure` 静默更换既有密钥**
   - 检查 `server/plugin/sandadmin/app/command/SandInstallCommand.php:64-72`、`InstallEnvironment.php:45-47`、`SetupEnvironment.php:157-165`。
   - 执行 `--reconfigure` 时必须读取并传入已有 `.env` 配置做增量合并，保留合法既有的 `SAND_CRYPTO_KEY`、`DB_CURSOR_HMAC_KEY` 及其他既有部署键，不得静默重新生成覆盖，并补充回归单测。

3. **收敛公开状态接口的匿名数据库探测**
   - 检查 `server/plugin/sandadmin/src/Http/SetupController.php:52-61` 与 `SetupService.php:146-150,490-521`。
   - 已有 `runtime/install.lock` 时优先直接依据安装锁返回已安装状态，不再建立数据库连接做探测；未落锁时对必要的探测路径加上访问控制与 IP 限流，并补充回归单测。

4. **统一 12 位口令按字符数校验**
   - 检查 `server/plugin/sandadmin/src/Module/Auth/AdminInitializer.php:125` 与 `SetupService.php:743`，将 `strlen()` 改为 `mb_strlen($password, 'UTF-8')`（按字符数而非字节数校验 12 位下限），并补充多字节中文口令回归单测。

5. **知识库集合列举补齐统一脱敏与审计**
   - 检查 `server/plugin/sandadmin/src/Module/Ai/AiAdminController.php:297-314` 的 `collections()`。
   - 返回前统一经 `AiRedactor::redactArray()` 脱敏，并写入与 `searchKnowledge()` 同口径的成功与拒绝审计事件，补充回归单测。

## 门禁与推送要求
- 特别注意仓库命名门禁 `naming_check`（函数名 <= 4 词、变量名 <= 3 词），新增或修改的符号一律简洁命名，不要触发词数超限。
- 完整运行 `tools/pre-merge.sh --fast`（若本机默认 PHP 内存限制 128M 触发 `typephp_check` OOM，额外用 `php -d memory_limit=512M tools/typephp_check.php --diff origin/main` 单独确认 `FAIL=0`）、PHPStan level max（0 errors）及 PHPUnit unit 全套通过。
- 若本机有 `pnpm` 则同步跑 `admin-web` 的 typecheck/lint/test/build，跑完清理 `dist/` 等全部临时产物。
- 使用 DCO `git commit -s` 提交并推送到 `origin/release/1x-sandai-ready-1219`（不要合并 PR）。
- 在输出末尾写清：新 Commit SHA、5 项修复改动摘要及本地验证结果。
