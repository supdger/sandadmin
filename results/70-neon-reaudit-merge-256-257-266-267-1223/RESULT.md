# PR #256/#257/#266/#267 Gemini 4 Neon 终审与合入主干结果

- 实际合入主干：#256 #257 #266 #267
- 退回返修：无
- 合入失败：无
- 跳过项：无

---

## PR #256

VERDICT: APPROVE

### 审查结论

1. **改动范围核对（通过）**
   - 全部 8 个变更/新增文件均位于 `admin-web/src/api/v1/plugins.ts`、`admin-web/src/i18n/locales/zh-CN/plugins.ts` 及 `admin-web/src/pages/system/plugins/` 下，严格聚焦 S05 前端插件管理页面目标，无越界改动，未触碰 `pet_retail`、进销存或任何后端/受保护迁移文件。

2. **安全、权限与逻辑审查（无 P0/P1 阻断缺陷）**
   - **权限与渠道边界**：正确区分超管与只读视图、编译部署版（`compiled`）与网页安装通道开关（`package_ops_enabled`），以及运行清单接口（`/plugins/runtime`）未就绪时的降级禁用逻辑，未吞错也无权限绕过。
   - **卸载数据保留契约**：已移除网页删表选项，弹窗明确提示保留业务数据，接口固定提交 `purge_data: false`，且对未停用或异常状态插件做了拦截。
   - **Sudo 二次确认与请求绑定**：`SudoConfirmModal` 按规范化 JSON 摘要（`canonicalJson` + SHA-256）创建挑战，密码保留首尾空格、不落地存储，关闭/完成后及时清空，无硬编码密钥。
   - **轮询与状态管理**：`usePluginOperation` 仅执行只读 `GET`，在终态、异常或卸载时正确清理定时器，并通过 `requestId` 比对避免陈旧状态覆盖。

3. **测试质量与 CI 状态（通过）**
   - `PluginsPage.test.tsx` 与 `pluginsApi.test.ts` 通过 MSW 验证真实请求体、请求头（`X-Sudo-Token`）、状态流转、错误降级与边界条件，无假测试或空壳断言。
   - 所有 CI 检查（`pre-merge --fast`、`phpunit`、`phpstan`、`security-regression`、`test-integrity`、`dependency-audit`、PG15/PG17/MySQL8.4 集成测试及 `Devin Review`）均已通过。

### 非阻断优化建议（可在后续迭代处理）
- `admin-web/src/pages/system/plugins/PluginsPage.test.tsx` 卸载用例中 `mockLifecycle({ kind: 'plugin_disable', ... })` 建议改为 `plugin_uninstall`，使模拟响应与操作类型语义完全一致。
- `admin-web/src/pages/system/plugins/PluginsPage.tsx` 中批量升级完成提示已简化为统一成功文案，若后续后端继续返回部分失败项，可恢复 `success.batchPartial` 的展示分支。

---

## PR #257

VERDICT: APPROVE

### 审查结论

1. **改动范围聚焦、无越界**：全部 16 个变更文件均位于 `admin-web/` 下（构建期插件收集脚本、运行期清单 Hook、懒加载注册表、扩展槽位 `PluginSlot`、错误边界 `PluginErrorBoundary`、宿主页 `PluginHostPage`、示例插件 `sand-hello` 及对应测试），未触碰 `pet_retail`、进销存或受保护迁移。
2. **安全性与逻辑实现扎实**：
   - `collect-plugin-pages.mjs` 具备插件名正则与保留字/保留表前缀校验、路径穿越防护（`assertSafeRelativePath` + `isInside`）、拒绝符号链接等非常规文件、写前冲突预检以及基于 SHA-256 的受管孤儿清理，避免覆盖未受管文件或人工改动。
   - `usePluginRuntimeManifest.ts` 使用 `zod` `strictObject` 校验运行期清单，正确过滤 `state === 'enabled'`、`derived_state === 'ready'` 及 `active_release_id` 一致性，支持 `x-authz-version` 联动失效与装配代次变更 / `ASSEMBLY_MISMATCH` 降级。
   - `registry.ts` 将插件入口改为按需懒加载并保留词条 eager 注册，加载失败自动清理 Promise 缓存以支持重试；`PluginHostPage` 与 `PluginSlot` 均使用 `PluginErrorBoundary` 实现单插件异常隔离，避免拖垮宿主。
3. **测试真实有效**：新增与更新的 Node 测试及 Vitest/RTL/MSW 测试均验证真实文件 I/O、网络契约、权限跳转、错误边界恢复与降级分支，无空壳或假断言。
4. **CI 全绿**：`pre-merge --fast`、`test-integrity`、`security-regression`、`phpstan`、`phpunit`、`dependency-audit` 及 PG15/PG17/MySQL 8.4 集成测试全部通过。

### 非阻断小建议（不影响本次合并）
- **插件级权限兜底**：`admin-web/src/plugins/registry.ts` 的 `resolvePluginSlotContributions` 目前仅校验 `contribution.permission`，若某扩展贡献未单独声明 `permission`，可考虑视契约需要决定是否回退校验 `plugin.permission`。
- **入口名与 `frontend_entry` 对齐**：`admin-web/src/pages/plugin/PluginHostPage.tsx` 与 `PluginSlot.tsx` 当前按 `pluginCode` / `plugin.app` 调用 `loadPluginModule`，当前与 `sand-hello` 一致；若后续存在 `frontend_entry` 与 `app` 名称不一致的插件，可改按 `frontend_entry` 解析入口。

---

## PR #266

VERDICT: APPROVE

### 审查结论

1. **范围与边界核查（通过）**
   - 全部 19 个新增文件均位于 `tests/acceptance/plugin-lifecycle/` 下，完全聚焦于 S09 插件生命周期黑盒验收套件（夹具目录、双库 SQL 夹具、CLI 入口、核心框架、参照实现、真实环境适配器及 9 个黑盒场景）。
   - 无越界改动，未触碰宿主核心业务代码、受保护迁移、`pet_retail`/进销存模块或配置，无与 `main` 冲突的破坏性变更。

2. **安全、逻辑与测试真实性核查（通过）**
   - **无 P0/P1 安全问题**：数据库操作均使用 PDO 预处理、`quote()` 或标识符转义，且仅连接外部提供的可丢弃测试库，无隐式建库；CLI 模板占位符均经 `escapeshellarg()` 转义；测试签名复用仓内既有的 `PackageSigningKit`，凭据均来自环境变量，无硬编码密钥。
   - **无假测试或空壳断言**：9 个场景均覆盖具体的状态机、数据库表与数据、迁移账本、所有权登记、错误码及运行清单断言；`OracleWorld` 仅用于 `--mode=self-check` 自检套件自身，`RealWorld` 面向真实 HTTP/CLI/DB 环境并在缺少能力时如实 `SKIP`，不存在伪造通过。
   - **清理与恢复完整**：`Runner::run()` 在 `finally` 中恢复文件与装配故障注入，`run.php` 在 `finally` 中清理临时夹具目录。

3. **CI 检查状态（通过）**
   - `pre-merge --fast`、`phpunit`、`phpstan`、`security-regression`、`test-integrity`、`dependency-audit`、`postgres-integration-pg15`、`postgres-integration-pg17`、`mysql-integration-mysql8.4` 及 `Devin Review` 均已通过，无阻断项。

### 非阻断小建议（不阻塞合入）
- `tests/acceptance/plugin-lifecycle/src/RealWorld.php` 第 346 行 `($action === 'install' || $action === 'upgrade') && $version !== null && $action === 'install'` 存在冗余条件，后续可简化为 `$action === 'install' && $version !== null`。
- `tests/acceptance/plugin-lifecycle/src/RealWorld.php` 的 `submitConcurrentWeb()` 未附加 `X-Sudo-Token`，若未来在强制开启 Web Sudo 的环境下通过 Web 通道跑并发场景，可按需补齐。

---

## PR #267

VERDICT: APPROVE

### 审查结论
1. **范围与边界合规**：本次变更全部位于 `admin-web/e2e/acceptance/` 目录下（均为新增的 Page Objects、12 个 E2E 验收用例、Mock/契约支持脚本、`run-real.sh` 与独立 `tsconfig.json`），完全聚焦 S14 用户全路径浏览器验收套件目标，未触碰后端核心、`pet_retail`/进销存、受保护数据库迁移或任何现有生产代码，与 `main` 无破坏性冲突。
2. **安全与测试质量核验**：
   - 无硬编码真实密钥或敏感凭据：`support/env.ts` 仅在非真实验收模式回退演示口令，`run-real.sh` 强制要求真实模式显式传入 `SAND_ACCEPTANCE_PASSWORD` 并检查 19100 端口未被未知进程占用，具备良好的安全边界。
   - 无假测试或空壳断言：12 个用例覆盖安装向导、登录/会话失效、权限隔离、角色与数据范围、插件生命周期与 Sudo 二次验证、设置持久化、文件上传下载、异步任务进度、零插件/多插件菜单、可选 AI 流式交互及 500/断网/403/插件缺失自恢复路径，均配合 `watchPageProblems` 监控浏览器控制台与页面异常，高危写操作仅在真实环境按环境变量显式门控跳过。
3. **CI 门禁状态**：`pre-merge --fast`、`test-integrity`、`phpunit`、`phpstan`、`security-regression`、`dependency-audit`、PG15/PG17 与 MySQL 8.4 集成测试及 `Devin Review` 全部 PASS。

### 非阻断小建议（供后续迭代参考）
- `admin-web/e2e/acceptance/specs/08-task-progress.spec.ts` 中对失败任务断言固定请求了 `/api/admin/v1/tasks/task-002`，在 `SAND_ACCEPTANCE_REAL=1` 真实验收环境下若库中无该固定 ID 可能失败，后续可改为按环境变量注入或仅在 mock 模式下校验固定夹具 ID。
- `admin-web/e2e/acceptance/support/*.ts` 中通过 `/node_modules/.vite/deps/msw.js` 动态导入 MSW 依赖 Vite 预构建路径，后续升级 Vite/MSW 时需留意路径兼容性。

---

## Merge Log
```
test-integrity	pass	8s	https://github.com/supdger/sandadmin/actions/runs/50783961276/job/156717182043	
快档：pre-merge --fast（本地同一套门禁）	pass	3m42s	https://github.com/supdger/sandadmin/actions/runs/50783952451/job/156719788106	
快档：pre-merge --fast（本地同一套门禁）	pass	3m17s	https://github.com/supdger/sandadmin/actions/runs/50783961276/job/156717182368	
Devin Review	pass	0	https://app.devin.ai/review/supdger/sandadmin/pull/257	1 finding for you to triage
dependency-audit	pass	54s	https://github.com/supdger/sandadmin/actions/runs/50785966073/job/156724003762	
dependency-audit	pass	1m4s	https://github.com/supdger/sandadmin/actions/runs/50785977270/job/156724040797	
mysql-integration-mysql8.4	pass	4m26s	https://github.com/supdger/sandadmin/actions/runs/50785965829/job/156724004188	
mysql-integration-mysql8.4	pass	4m47s	https://github.com/supdger/sandadmin/actions/runs/50785977199/job/156724041440	
phpstan	pass	27s	https://github.com/supdger/sandadmin/actions/runs/50785965829/job/156724004143	
phpstan	pass	21s	https://github.com/supdger/sandadmin/actions/runs/50785977199/job/156724041221	
phpunit	pass	22s	https://github.com/supdger/sandadmin/actions/runs/50785965829/job/156724004025	
phpunit	pass	23s	https://github.com/supdger/sandadmin/actions/runs/50785977199/job/156724041119	
postgres-integration-pg15	pass	2m44s	https://github.com/supdger/sandadmin/actions/runs/50785965829/job/156724003369	
postgres-integration-pg15	pass	2m52s	https://github.com/supdger/sandadmin/actions/runs/50785977199/job/156724041137	
postgres-integration-pg17	pass	2m32s	https://github.com/supdger/sandadmin/actions/runs/50785965829/job/156724004886	
postgres-integration-pg17	pass	2m53s	https://github.com/supdger/sandadmin/actions/runs/50785977199/job/156724041286	
security-regression	pass	20s	https://github.com/supdger/sandadmin/actions/runs/50785965829/job/156724003905	
security-regression	pass	15s	https://github.com/supdger/sandadmin/actions/runs/50785977199/job/156724040671	
test-integrity	pass	9s	https://github.com/supdger/sandadmin/actions/runs/50785965829/job/156724003830	
test-integrity	pass	9s	https://github.com/supdger/sandadmin/actions/runs/50785977199/job/156724041038	
快档：pre-merge --fast（本地同一套门禁）	pass	3m41s	https://github.com/supdger/sandadmin/actions/runs/50785965829/job/156724003903	
快档：pre-merge --fast（本地同一套门禁）	pass	3m10s	https://github.com/supdger/sandadmin/actions/runs/50785977199/job/156724041450	
Devin Review	pass	0	https://app.devin.ai/review/supdger/sandadmin/pull/266	Completed analysis in 1m 25s
dependency-audit	pass	56s	https://github.com/supdger/sandadmin/actions/runs/50849539254/job/156942618301	
dependency-audit	pass	1m3s	https://github.com/supdger/sandadmin/actions/runs/50849789020/job/156943452845	
mysql-integration-mysql8.4	pass	3m35s	https://github.com/supdger/sandadmin/actions/runs/50849539310/job/156945530223	
mysql-integration-mysql8.4	pass	5m15s	https://github.com/supdger/sandadmin/actions/runs/50849789057/job/156943452505	
phpstan	pass	30s	https://github.com/supdger/sandadmin/actions/runs/50849539310/job/156945533229	
phpstan	pass	27s	https://github.com/supdger/sandadmin/actions/runs/50849789057/job/156943451813	
phpunit	pass	26s	https://github.com/supdger/sandadmin/actions/runs/50849539310/job/156945417946	
phpunit	pass	26s	https://github.com/supdger/sandadmin/actions/runs/50849789057/job/156943452403	
postgres-integration-pg15	pass	2m57s	https://github.com/supdger/sandadmin/actions/runs/50849539310/job/156945414694	
postgres-integration-pg15	pass	3m8s	https://github.com/supdger/sandadmin/actions/runs/50849789057/job/156943452602	
postgres-integration-pg17	pass	2m40s	https://github.com/supdger/sandadmin/actions/runs/50849539310/job/156945416458	
postgres-integration-pg17	pass	2m37s	https://github.com/supdger/sandadmin/actions/runs/50849789057/job/156943452361	
security-regression	pass	17s	https://github.com/supdger/sandadmin/actions/runs/50849539310/job/156945417706	
security-regression	pass	18s	https://github.com/supdger/sandadmin/actions/runs/50849789057/job/156943452611	
test-integrity	pass	10s	https://github.com/supdger/sandadmin/actions/runs/50849539310/job/156945513719	
test-integrity	pass	11s	https://github.com/supdger/sandadmin/actions/runs/50849789057/job/156943452435	
快档：pre-merge --fast（本地同一套门禁）	pass	3m12s	https://github.com/supdger/sandadmin/actions/runs/50849539310/job/156945504573	
快档：pre-merge --fast（本地同一套门禁）	pass	3m23s	https://github.com/supdger/sandadmin/actions/runs/50849789057/job/156943452599	
Devin Review	pass	0	https://app.devin.ai/review/supdger/sandadmin/pull/267	Devin fixed all 3 findings
dependency-audit	pass	1m2s	https://github.com/supdger/sandadmin/actions/runs/50854918203/job/156961232969	
dependency-audit	pass	1m10s	https://github.com/supdger/sandadmin/actions/runs/50854926394/job/156961260722	
mysql-integration-mysql8.4	pass	4m24s	https://github.com/supdger/sandadmin/actions/runs/50854918192/job/156961234070	
mysql-integration-mysql8.4	pass	4m41s	https://github.com/supdger/sandadmin/actions/runs/50854926421/job/156961261777	
phpstan	pass	23s	https://github.com/supdger/sandadmin/actions/runs/50854918192/job/156961234182	
phpstan	pass	31s	https://github.com/supdger/sandadmin/actions/runs/50854926421/job/156961262672	
phpunit	pass	26s	https://github.com/supdger/sandadmin/actions/runs/50854918192/job/156961233535	
phpunit	pass	25s	https://github.com/supdger/sandadmin/actions/runs/50854926421/job/156961262710	
postgres-integration-pg15	pass	2m57s	https://github.com/supdger/sandadmin/actions/runs/50854918192/job/156961234340	
postgres-integration-pg15	pass	2m46s	https://github.com/supdger/sandadmin/actions/runs/50854926421/job/156961262177	
postgres-integration-pg17	pass	2m48s	https://github.com/supdger/sandadmin/actions/runs/50854918192/job/156961234423	
postgres-integration-pg17	pass	2m51s	https://github.com/supdger/sandadmin/actions/runs/50854926421/job/156961262382	
security-regression	pass	14s	https://github.com/supdger/sandadmin/actions/runs/50854918192/job/156961234180	
security-regression	pass	20s	https://github.com/supdger/sandadmin/actions/runs/50854926421/job/156961262332	
test-integrity	pass	8s	https://github.com/supdger/sandadmin/actions/runs/50854918192/job/156961234026	
test-integrity	pass	10s	https://github.com/supdger/sandadmin/actions/runs/50854926421/job/156961262432	
快档：pre-merge --fast（本地同一套门禁）	pass	2m55s	https://github.com/supdger/sandadmin/actions/runs/50854918192/job/156961234168	
快档：pre-merge --fast（本地同一套门禁）	pass	3m23s	https://github.com/supdger/sandadmin/actions/runs/50854926421/job/156961262360	
```

=== RUN COMPLETE ===
