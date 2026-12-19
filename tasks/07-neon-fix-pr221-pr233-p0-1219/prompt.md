你是 SandAdmin 1.x 核心硬代码工程师（Antigravity Neon）。请彻底修复 Astra 6.3 和 Carbon 安全审计检出的所有 P0/P1 阻断项，不要提问，不要擅自合并 PR，不要触碰 pet_retail/进销存/brain6，结束清理全部临时文件。

完整审计报告已复制到当前工作目录上一层的 `astra-pr221.md` 和 `carbon-pr223-pr233.md`，请先完整阅读对应章节。

## 第 1 部分：修复 PR #221（分支 `refactor/1x-webman-host-and-plugin-1218`）的 3 项 P0
1. **P0-01（独立发布包最小安装后验证码 503）**：为正式发布包提供安全可靠的单机最小发号方案（在 `sand:install`、`sand:doctor`、启动守卫与 readiness 中保持一致），确保从空库按最小流程安装后 `/health/ready` 返回 200 且 `/api/admin/v1/auth/captcha` 正常签发可登录。
2. **P0-02（两套管理员初始化实现冲突）**：将 `sand:install`（`InstallAdmin`）与 `sand:init-admin`（`AdminInitializer`）收敛到同一套权威初始化领域服务 `AdminInitializer`（统一有效超管判定、弱密码表与口令长度策略、超级角色及用户角色绑定、首次完成时间保留与双库并发原子性）。
3. **P0-03（数据库恢复后发号器与存量编号策略不一致）**：数据库离线启动后恢复时，发号许可与 `LegacyIdGuard` / `LegacyIdPolicy` 作为同一组依赖同步恢复并校验，恢复完成前 readiness 保持未就绪。
4. 补齐对应单元/集成回归测试，跑通 `tools/pre-merge.sh --fast`、PHPStan 和 PHPUnit，提交并推送到 `origin/refactor/1x-webman-host-and-plugin-1218`。

## 第 2 部分：修复 PR #233（分支 `feat/1x-web-install-wizard-1219`）的 2 项 P0 + 2 项 P1
1. **P0-01（Fail-Open 远程重装接管）**：严禁 fail-open——只要存在 `.env` 或进程已配 `DB_HOST`/`DB_URL`/`SAND_CRYPTO_KEY`，数据库不可达（`adminExists === null`）一律 fail-closed 返回 503/409 拒绝重装；`SandInstallCommand` 完成时同步写入 `runtime/install.lock`；`SpaFallback` 不得在每次匿名 GET 上无缓存新建裸 PDO 连接。
2. **P0-02（未认证 SSRF + 任意路径文件探测）**：为 `/api/setup/test-db` 与 `/api/setup/install` 增加服务端一次性安装令牌门禁（启动检测到未安装时生成一次性 `runtime/setup.token` 0600 并打印到终端，装完立即销毁）与严格 IP 限流；移除或禁止网页端传入任意绝对路径 `db_tls_ca`/`db_tls_cert`/`db_tls_key`；对外错误脱敏，严禁回显原始 PDO/OpenSSL 异常文本。
3. **P1-01（信任 Origin 头写入 `SAND_SITE_ORIGIN`）**：删除从 HTTP `Origin` 头自动推导写入，改为安装表单显式填写（前端用 `window.location.origin` 预填供人工确认），后端严格按 `CsrfConfig::parseStrictOrigin()` 校验。
4. **P1-02（覆盖既有密钥 + 绕过弱口令表）**：在既有 `.env` 上增量合并而非覆盖既有合法 `SAND_CRYPTO_KEY`/`DB_CURSOR_HMAC_KEY`/`REDIS_*`；删除重复的 `InitialAdmin`，直接复用内核 `AdminInitializer`（弱口令表、12 位口令强度、`super` 角色绑定）。
5. 补齐安全回归单测与前端单测，跑通后端 `tools/pre-merge.sh --fast` 与 `admin-web` typecheck/lint/test/build，提交并推送到 `origin/feat/1x-web-install-wizard-1219`。

完成后输出简洁中文总结（含两个分支的新 commit SHA 与测试结果）。
