# RESULT — goal-stale-prs-1202

大白话：四张旧改动单都已经有了明确状态，但没有全部合并。`#79` 已按“旧实现基础被后续契约化架构取代”关闭；`#96` 已通过 Neon 和全部检查后合并进 `main`。`#95` 和 `#121` 都已从最新 `main` 正常合并解冲突、补齐验证、16/16 检查全绿且 Neon PASS，但二者都命中 CODEOWNERS 保护路径，所以按规矩没有由 AI 代合，已在 PR 里写明等待真人审批。本轮没有新增或修改页面成品，第一关页面真点和第三关逐页体验验收不适用；后端真实运行证据由 boot smoke、PHPUnit、contract/static/security 检查和 CI 承担。

## 总览

| PR | 最终状态 | 最新 head / merge | 三关结论 | 说明 |
|---|---|---|---|---|
| #79 监控和工具批次 | **CLOSED** | head `a814c061614b247f11da9414262305fa468e58b8` | 不合入，未做合并验收 | 旧实现基础失效，按后续架构取代关闭；业务能力以后须从最新 main 拆小单重做 |
| #95 真实启动冒烟门禁 | **OPEN / CLEAN / 等真人审批** | head `398a9209413117690e928744d1148f7acb84f613` | Neon PASS；16/16 checks SUCCESS；页面两关不适用 | 命中 `/tools/`、`/.github/workflows/`，AI 不自批不代合 |
| #96 J-1 组织上下文接口 | **MERGED** | merge `43d3126da422a5cdda08e01fbcae91dc8544ecfe` | Neon PASS；16/16 checks SUCCESS；页面两关不适用 | 已合并，时间 `2026-12-02T12:27:00Z` |
| #121 敏感字符串与脱敏 | **OPEN / CLEAN / 等真人审批** | head `9dacc1b0ccc9282f5d8ed179b6ac5bc6c1ef2503` | Neon PASS；16/16 checks SUCCESS；页面两关不适用 | 命中 `/tools/`、`/server/tests/security/`，AI 不自批不代合 |

最终状态快照：`evidence/final-pr-states.json`。

## #79 — 已关闭，不按可合并候选续救

PR：<https://github.com/supdger/sandadmin/pull/79>

结论：**关闭**。关闭时间是 `2026-12-02T12:10:28Z`，PR 保持 `CLOSED`；因为它本身仍是旧 head 且与 main 冲突，GitHub 上 `mergeStateStatus` 仍显示 `DIRTY`，这是关闭前冲突状态的如实记录，不是可合并信号。

关闭理由不是“监控、登录日志、操作日志、定时任务、设置、搜索这些能力不需要”，而是这张单的实现基础已经失效：

- 它新增/修改 121 个文件、约 `+11242/-320`，跨越后端、契约、宿主配置、中间件和 8 个前端页面；代表文件见 `evidence/pr79-scope-summary.txt`。
- 它开工在 OpenAPI 唯一契约与构建期派生落地前，新增路由直接手改 `server/config/route.php`，没有按当前 `contract/openapi.yaml` 唯一契约源交付。
- 当前 main 已由后续 PR 改成契约唯一来源并派生路由、权限、测试和 TS 类型；继续修旧分支会变成在旧实现上重做一次契约化改造，而不是正常解冲突。
- 关闭评论已写清取代关系：路由/契约基础由 #91 取代；任务中心页面基础由 #106 取代；路由权限与运行时约束由 #113/#114 取代；可观测与日志基础由 #118 取代；第一批后台页面与遗留体验由已合并的 #146/#147 取代。评论证据在 `evidence/pr79-close-comment.json`。
- 当前 main 的 OpenAPI 对照仍显示 `#79` 的一些业务端点没有独立落地：`monitor`、`login-logs`、`audit-logs`、`settings`、`search` 均无 dedicated path；`users/export`、插件与系统更新已另有路径。证据：`evidence/pr79-main-openapi-overlap.txt`。所以后续 C1–C3 不应拿 #79 旧 diff 直接续，而应从最新 main 按契约先行拆小单重新实现。

这一关没有对 #79 做 Neon 合并核验或页面验收，因为结论不是合入候选；它以“关闭并写明取代者/后续路径”了结。

## #95 — 已解冲突并验证通过，等待真人审批

PR：<https://github.com/supdger/sandadmin/pull/95>

结论：**仍 OPEN，状态 CLEAN，等待 @supdger 真人审批**。当前 head：`398a9209413117690e928744d1148f7acb84f613`。

本轮处理：

- 从最新 `origin/main` 正常 merge 解冲突并推送，没有 force push。
- 最终 diff 只含 5 个文件：`.github/workflows/merge-gates.yml`、`tools/boot-smoke.sh`、`tools/build-release.sh`、`tools/dev-only-paths.txt`、`tools/pre-merge.sh`，共 `+368/-8`。证据：`evidence/pr95.diff`、`evidence/pr95-diffstat.txt`。
- 旧独立 `fast.yml` 不再保留，因为当前 main 已有 `merge-gates.yml`；启动冒烟改为接入现有 `pre-merge` / CI 快档。
- CI 在 fast gate 前构建 `web/` 并把 `dist/` 放入 `server/public/`，因此 SPA 冒烟不是降级 SKIP，而是真实断言 `/` 与 `/login` 返回带 `id=root` 的 HTML。
- `build-release.sh` 只在 `git archive` 生成的发布副本里删除 `.env` / `.env.development`，随后做零 `.env` 残留断言，不触碰源码工作区。

验证：

- GitHub rollup：`mergeStateStatus=CLEAN`，16/16 checks SUCCESS，包含 dependency-audit、fast gate、phpunit、phpstan、security-regression、PostgreSQL 15/17、MySQL 8.4。证据：`evidence/pr95-checks-summary.txt`。
- 最新 fast gate：`boot-smoke` 汇总 `PASS=6 FAIL=0 SKIP=1`，`全部门禁通过`；证据：`evidence/pr95-fast-final-excerpt.txt`。
- 本地 dev boot smoke 曾跑通，未构建前端时 SPA 项按设计 SKIP；证据：`evidence/pr95-bootsmoke.log`。
- Neon 独立核验：**PASS**。Neon 认为范围干净、未削弱既有门禁、进程/端口/临时目录/真实 `.env` 隔离安全、CI SPA 严格断言已生效；证据：`agy/neon-pr95.md`。

为什么不能合并：diff 全部命中 CODEOWNERS 自保护路径 `/.github/workflows/` 与 `/tools/`。按任务和仓库规则，AI 核验不能替代真人审批，所以没有自批、没有代合；已在 PR 留言说明：<https://github.com/supdger/sandadmin/pull/95#issuecomment-7345886291>。

三关：①页面真点和③逐页体验不适用，因为本 PR 无页面/前端行为改动；真实运行证据是 webman boot smoke 与 CI fast gate。②Neon 核验 PASS。

## #96 — 已合并

PR：<https://github.com/supdger/sandadmin/pull/96>

结论：**已合并**。head `0f9e86a3c57c453d4c55684ea04031eb51f51865`；merge commit `43d3126da422a5cdda08e01fbcae91dc8544ecfe`；合并时间 `2026-12-02T12:27:00Z`。

内容与验证：

- diff 只新增 `server/src/Domain/Tenancy/` 下 3 个接口、3 个单租户默认实现和 3 个测试文件，共 9 个文件，不引入多租户能力。证据：`evidence/pr96.diff`、`evidence/pr96-diffstat.txt`。
- GitHub rollup 在合并前为 `CLEAN`，dependency-audit、fast gate、phpunit、phpstan、security-regression、PostgreSQL 15/17、MySQL 8.4 全部 SUCCESS。证据：`evidence/pr96-checks-summary.txt`。
- Neon 独立核验：**PASS**。Neon 确认范围干净、接口语义自洽、单租户固定值与广播显式声明正确、无跨请求状态泄漏，测试覆盖关键行为；证据：`agy/neon-pr96.md`。

三关：①页面真点和③逐页体验不适用，因为本 PR 无页面/前端改动。②Neon 核验 PASS。

## #121 — 已解冲突并验证通过，等待真人审批

PR：<https://github.com/supdger/sandadmin/pull/121>

结论：**仍 OPEN，状态 CLEAN，等待 @supdger 真人审批**。当前 head：`9dacc1b0ccc9282f5d8ed179b6ac5bc6c1ef2503`。

本轮处理：

- 从最新 `origin/main` 正常 merge 解冲突并推送，没有 force push。
- 主体范围是 `SensitiveString`、字段级加密接口集成、集中脱敏 `Redactor`、日志/CLI/`error_log` 输出收口、启动/任务/控制器接线以及测试；最终 diff 为 60 个文件、`+1464/-123`。证据：`evidence/pr121.diff`、`evidence/pr121-diffstat.txt`。
- 过程中发现 fast gate 失败不是业务代码问题，而是 `tools/check-strict-types.sh` 的正则把合法的 `__set_state` 误判为被禁的 `__set`。已做窄修复：只给禁用魔术方法名加完整词边界，仍能拦截 `__get/__set/__call/__callStatic`；该修复使本 PR 额外命中 `/tools/` 保护路径，必须人审。
- 修复后本地 strict-types 检查通过，词边界探针确认 `function __set(` 仍命中、`function __set_state(` 不误命中。证据：`evidence/pr121-strict-final.log`。

验证：

- GitHub rollup：`mergeStateStatus=CLEAN`，16/16 checks SUCCESS，包含 dependency-audit、fast gate、phpunit、phpstan、security-regression、PostgreSQL 15/17、MySQL 8.4。证据：`evidence/pr121-checks-summary.txt`。
- 最新 fast gate：unit 总数 `1341 tests / 9594 assertions`，strict types 通过，`全部门禁通过`；证据：`evidence/pr121-fast-final-excerpt.txt`。
- 本地定向测试：`63 tests / 525 assertions` 通过；证据：`evidence/pr121-targeted-final.log`。
- 早前本地全量 unit `1329 tests / 9575 assertions`、PHPStan 无错误、TypePHP diff scan FAIL=0、contract build/check 通过、ProductionDebug security test 通过。证据：`evidence/pr121-unit.log`、`evidence/pr121-phpstan.log`、`evidence/pr121-typephp.log`、`evidence/pr121-contract.log`、`evidence/pr121-proddebug.log`。
- Neon 独立核验：**PASS**。Neon 确认 `SensitiveString` 只保存密文、日志/CLI/异常收口清晰、无 Webman 常驻内存跨请求状态泄漏、strict-types 修正不是降门禁；同时列出若干非阻断后续改进点，例如可补 `#[\SensitiveParameter]`、极端自引用数组深度保护和更精确的误脱敏边界。证据：`agy/neon-pr121.md`。

为什么不能合并：diff 命中 CODEOWNERS 自保护路径 `/server/tests/security/` 与 `/tools/`。按任务和仓库规则，AI 核验不能替代真人审批，所以没有自批、没有代合；已在 PR 留言说明：<https://github.com/supdger/sandadmin/pull/121#issuecomment-7345887699>。

三关：①页面真点和③逐页体验不适用，因为本 PR 无页面/前端行为改动；真实行为证据是 PHPUnit、安全回归、fast gate 与 CI。②Neon 核验 PASS。

## 三关总说明

- 第一关“验收环境真点 + 点测表 + 全屏截图”：本轮回合范围内没有需要交付或合并的页面改动；`#95/#96/#121` 都是后端、契约、工具或 CI 类改动，`#79` 是关闭不是合入。因此没有截图，`shots/` 为空是刻意结果，不是漏做。后端真实运行证据是 #95 的 webman boot smoke 和各 PR 的 CI/PHPUnit。
- 第二关 Neon 独立核验：`#95`、`#96`、`#121` 均为 PASS，文件分别在 `agy/neon-pr95.md`、`agy/neon-pr96.md`、`agy/neon-pr121.md`。没有发现需要交 `sol-check` 复核的漏查、误判或自相矛盾。
- 第三关 Neon 逐页体验验收：不适用，理由同第一关；没有页面成品可验。

## 边界与规矩核对

- 未处理、未修改 `#147/#148/#149`；只读核对过 `#147` 的合并状态用于确认 #79 关闭评论中的取代关系。
- 未 force push、未重写分支历史、未使用 `--no-verify`。
- 未自批、未代合命中 CODEOWNERS 保护路径的 `#95/#121`。
- 未建库、未跑迁移、未改编号表。
- 未输出密码、token、Key；没有把秘密写入 RESULT 或证据。
- 未使用 Cursor、云端会话；Neon 均按本目录要求通过本机 `agy` CLI 调用。
- Semi MCP 调用次数：0。原因是本轮没有新写或修改前端页面；`#79` 关闭而非合入，`#95/#96/#121` 无页面改动。

## 剩余事项

1. `#95`：等 @supdger 对 `tools/` 与 workflow 改动真人审批；审批后当前证据支持合并。
2. `#121`：等 @supdger 对 `tools/check-strict-types.sh` 与 `server/tests/security/` 改动真人审批；审批后当前证据支持合并。Neon 的非阻断改进点可另开 follow-up，不应阻塞本次审批判断。
3. `#79` 的监控、登录日志、操作日志、定时任务、系统设置、全局搜索等业务能力并未因关闭而自动落地；后续 C1–C3 应从最新 main 按 OpenAPI 契约先行、拆小单重新实现。

=== RUN COMPLETE ===
