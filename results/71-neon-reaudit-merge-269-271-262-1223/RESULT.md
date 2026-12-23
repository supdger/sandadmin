# PR #269/#271/#262 Gemini 4 Neon 终审与合入主干结果

- 实际合入主干：#271
- 退回返修：#269(rc:0)
- 合入失败：#262(merge_failed)
- 跳过项：无

---

## PR #269

VERDICT: REJECT

### 审查结论
PR #269（`feat(tools): S11 核心纯净度与发行制品检查门禁`）改动聚焦核心纯净度检查、发行制品检查与权威清单生成，未越界触碰 `pet_retail`/进销存或修改受保护迁移（仅只读校验 0015–0040 D01 冻结摘要），也未发现硬编码真实密钥或正则假测试；`tests/purity/run.php` 与 `pre-merge --fast`、双库集成测试均已通过。

但存在 **P0 CI 门禁阻断失败** 与 **P1 校验逻辑缺陷及主干契约同步风险**，不符合放行标准，予以 **REJECT**。

---

### 缺陷清单与最小验收标准

1. **[P0] 新增 CI 门禁 `purity-release-gates` 两次运行均失败，合并将直接阻塞主干**
   - **位置**：`.github/workflows/merge-gates.yml` L72–L169（重点 L155–L169）；`tools/check-core-purity.php` L256–L269、L387–L393
   - **缺陷原因**：
     - 元数据与 CHECKS 显示 `purity-release-gates` 两次运行均 `FAILURE`（`runs/51231644047/job/158246220823`、`runs/51231649229/job/158246238278`）。
     - 当前 `main` 尚未完成 SandAI 剥离（本 PR 自身 diff 仍包含 `server/plugin/sandadmin/tests/Contract/Generated/AiContractTest.php` 等 AI 契约/表与代码残留），而 `merge-gates.yml` L155–L169 直接以 `--mode=strict`（任一违例即 exit 1）作为阻塞门禁执行，导致 SandAI 剥离完成前必然失败并阻塞后续所有 PR。
     - 此外，`tools/check-core-purity.php` L256–L269 的 `TEXT_EXTENSIONS` 与 `REGISTERED_BINARY_EXTENSIONS` 仅收录了 `svgz` 而遗漏 `.svg`、`.scss`、`.less`、`.mjs`、`.cjs` 等常见静态/前端文件，配合 L387–L393 的 `CORE_UNREGISTERED_FILE_TYPE` fail-closed 策略会对仓库合法文件产生误报。
   - **最小验收标准**：
     - 排查并修复 `purity-release-gates` 失败根因（若当前仍处 SandAI 剥离过渡期，CI 阶段对尚未剥离项应使用明确的 `audit` 过渡策略或在 SandAI 剥离 PR 合入后再切换 `strict`；同时补齐仓库合法静态/前端文件扩展名登记，避免 `CORE_UNREGISTERED_FILE_TYPE` 误报）。
     - PR 上所有 CI checks（包括 `purity-release-gates`）全部为 `SUCCESS`。

2. **[P1] 权威发行清单的 `dev_crud_mcp_zero.forbidden_symbols` 未实际参与内容扫描**
   - **位置**：`tools/check-release-artifact.php` L556–L597（重点 L583–L596）
   - **缺陷原因**：`releaseScanAuthoritativeManifest()` 解析了 `dev_crud_mcp_zero.forbidden_symbols` 并校验其为非空字符串数组，但随后仅调用 `releaseScanManifestForbidden($devPaths, ...)` 检查路径，**从未用 `$devSymbols` 扫描制品文件内容**。若权威清单新增或更新了禁止符号（而未同步修改硬编码常量 `RELEASE_DEV_CONTENT_PATTERNS`），将被静默放行，违背权威清单驱动校验的语义。
   - **最小验收标准**：
     - 在 `releaseScanAuthoritativeManifest()` 中对非白名单可扫描文件执行 `$devSymbols` 内容匹配，命中时产出明确违例码（如 `RELEASE_MANIFEST_FORBIDDEN_SYMBOL_RESIDUE`）并 exit 1；
     - 在 `tests/purity/run.php` 中补充 1 条负例测试，验证“仅在权威发行清单 `dev_crud_mcp_zero.forbidden_symbols` 中声明的自定义符号残留于制品文件时被拦截”。

3. **[P1] `mergeable` 状态未知且与 MCP P0 方案（#279/#280）存在契约/路径口径冲突风险**
   - **位置**：`contract/openapi.yaml` L484–L489、L642–L685；`server/plugin/sandadmin/contract/openapi.yaml` L484–L489、L642–L685；`tools/build-release-manifest.php` L89–L106；`tools/check-release-artifact.php` L16–L38
   - **缺陷原因**：PR `mergeable` 为 `UNKNOWN`，本 PR 在 `openapi.yaml` 加入了 `SAND-DEV-BEGIN/END` 并重生成了 20 个 `*.generated.*` 文件哈希，同时在发行清单与制品检查器中硬编码了旧版开发 MCP 路径/符号集合（如 `Infra/Mcp/Dev`、`McpController`、`config/mcp.php`、`/api/admin/mcp`）。若主干已合入 #279/#280 的 MCP P0 方案，直接合并将引发契约冲突或生产剔除名单失真。
   - **最小验收标准**：
     - 基于最新 `main`（含 #279/#280）完成 rebase，确认 `mergeable` 为 `MERGEABLE`；
     - 重新执行 `php tools/contract-build` 对齐生成产物，并核对 `tools/build-release-manifest.php`、`tools/check-release-artifact.php` 与 `tools/dev-only-paths.txt` 中的 MCP 生产剔除/保留边界与最新主干一致，全量门禁通过。

---

## PR #271

VERDICT: APPROVE

### 审查结论

1. **范围与边界合规**
   - 全部 30 个改动文件严格聚焦于开发 CRUD MCP 契约与生产剔除（PR #262 基线）及端到端自举验证（PR #271 增量，涵盖 `docs/mcp/*`、`tests/McpSelfhost/*`、`tools/mcp-selfhost-smoke.sh`、`tools/dev-only-paths.txt`、`tools/check-dev-refs.php`）。
   - 无越界改动，未触碰 `pet_retail`、进销存模块或受保护迁移文件。

2. **安全、权限与逻辑核查（无 P0/P1 缺陷）**
   - **生产硬关闭与防绕过**：`McpGate::envAllowed()` 与 `DevTokenVerifier::expected()`、`McpController::handle()` 多重拦截 `APP_ENV=prod/production`，配置无法清空或覆盖生产拒绝列表；写/高危工具默认关闭（`SAND_MCP_WRITE_ENABLED` 默认 `false`），关闭时根本不注册到 `ToolCatalog`。
   - **权限与高危边界**：`McpKernel` 与 `KernelBizGateway` 均支持 `any_of` 权限校验；`OrgActorSource` 补齐 `status = 1` 过滤，停用账号无法解析为 actor；`biz_role_delete` 禁止传入 `replacement_role_id` 并关闭 `additionalProperties`，避免绕过高危角色分配；高危工具永不直接执行、不进入 `BizDispatch` 派发表。
   - **幂等与防密钥泄露**：21 个非创建类写操作在 `BizDispatch::writeOnce()` 统一接入同事务幂等（含键序规范化哈希与同键不同体冲突拒绝）；自举脚本运行时使用 `secrets.token_hex(16)` 随机生成临时令牌并通过环境变量 `MCP_SELFHOST_TOKEN` 传递，无硬编码密钥。
   - **真实测试与诚实报告**：`McpSelfhostSmokeTest::testSmokeScriptVerifiesCurrentMcpChainEndToEnd()` 真实执行 `tools/mcp-selfhost-smoke.sh`，在隔离临时沙盒中拉起真实 Webman 进程并以真实 HTTP JSON-RPC 验证握手、分页、权限/Origin/转发头/协议版本边界、dry-run、高危待确认与 `strip-dev.php` 剔除；对生成器工具缺失与 N11 打包联动项明确标为 `GAP`，无假测试或夸大验收。

3. **CI 与门禁状态**
   - 全部必需检查均已 PASS：`快档：pre-merge --fast`、`phpunit`、`phpstan`、`security-regression`、`test-integrity`、`dependency-audit`、`postgres-integration-pg15`、`postgres-integration-pg17`、`mysql-integration-mysql8.4`、`Devin Review`。

4. **合并前注意事项与非阻塞改进建议（P2）**
   - **合并顺序与主干同步**：本 PR 基于 PR #262 分支提交且元数据 `mergeable` 为 `UNKNOWN`，合入前请确认 GitHub 最新 mergeability，并与 PR #262 协调合并顺序（先合 #262 再 rebase/合并 #271，或由 #271 整体覆盖 #262）；如主干已合入 #279/#280 且改动了同路径 MCP 契约，合并前需先完成 rebase 并重跑门禁。
   - **跨平台小瑕疵**：`tools/mcp-selfhost-smoke.sh` 依赖 `setsid`（第 33、108 行）与 GNU `tar --files-from=-`（第 57 行），在 Linux CI 正常，但在 macOS 本机直接运行可能因缺少 `setsid` 失败；第 200 行在 `remove_paths` 检测到残留文件后仍会打印一条 `PASS` 文案（虽然 `failures` 计数与退出码 1 正确），后续可顺手收敛。

---

## PR #262

VERDICT: APPROVE

### 审查结论

1. **范围与合规性（通过）**
   - 改动共 22 个文件，全部聚焦于开发 CRUD MCP 工具契约补齐与生产剔除清单（`server/plugin/sandadmin/config/mcp*.php|json`、`src/Application|Domain|Infra/Mcp/**`、`src/Http/McpController.php`、对应契约/单元测试及 `tools/dev-only-paths.txt`）。
   - 无越界改动，未触碰 `pet_retail`、进销存或任何受保护的数据库迁移文件，无硬编码密钥。

2. **安全与逻辑审查（无 P0/P1）**
   - **生产硬关闭与物理剔除**：`McpGate::envAllowed` 硬编码拒绝 `prod`/`production`（配置仅能扩大拒绝面，无法覆盖放行）；`DevTokenVerifier` 在生产环境强制失效；`McpController::specs()` 默认关闭写档/高危档（`write_enabled` 默认 `false`），仅暴露只读工具；`tools/dev-only-paths.txt` 与 `mcp-prod-strip.json` 同步将 `Application/Mcp`、`Domain/Mcp`、`Infra/Mcp`、`McpController.php` 及配置文件整链剔除出生产包。
   - **权限与防提权**：
     - `OrgActorSource` 补齐 `status = 1` 过滤，停用账号无法再解析出 `OrgActor`。
     - `ToolSpec` / `McpKernel` / `KernelBizGateway` 统一支持 `any_of` 权限码（仅 `users_disable_check`），仍保持凭据层与业务 Actor 层双重鉴权。
     - `biz_role_delete` 显式关闭 `additionalProperties`，并在 `BizDispatch::removedRole()` 中拒绝 `replacement_role_id` 且硬编码传 `null`，有效防止经普通写档绕过高危角色分配实现提权。
     - 4 个高危操作均未进入 `BizDispatch` 派发表，且在 `McpKernel` 中先校验 `idempotency_key` 后短路返回待确认状态，永不直接执行。
   - **幂等性**：`BizDispatch::writeOnce()` 为 21 个未内置幂等存储的写操作补齐同事务幂等记录与键序无关的请求哈希校验（同键同体重放、同键不同体返回 409 `IDEMPOTENCY_KEY_REUSED`），与其余 9 个服务层幂等写操作共同覆盖全部 30 个写工具。
   - **顺带修复**：`McpController::intConfig()` 修正了配置前缀缺失（补齐 `plugin.sandadmin.`）。

3. **测试真实性与 CI 状态（通过）**
   - 全部 CI 门禁通过（`phpunit`、`phpstan`、`postgres-integration-pg15/17`、`mysql-integration-mysql8.4`、`security-regression`、`test-integrity`、`dependency-audit`、`pre-merge --fast`、`Devin Review`）。
   - 新增与更新的测试均验证真实行为或机械校验真实 `contract/openapi.yaml` 与 `tools/dev-manifest.php` 剔除函数，无正则扫源码的假测试。

4. **合并前备注（非阻塞）**
   - 本次元数据中 `mergeable` 为 `UNKNOWN`，且当前只读评审上下文不含仓库 `main` 分支中 #279/#280 的代码快照；代码层面无 P0/P1 缺陷予以放行，实际合并时请按常规确认与当前 `main`（含 #279/#280）无文本冲突或功能覆盖即可。

---

## Merge Log
```
Devin Review	pass	0	https://app.devin.ai/review/supdger/sandadmin/pull/271	5 findings for you to triage
dependency-audit	pass	1m10s	https://github.com/supdger/sandadmin/actions/runs/50994277455/job/157431900092	
dependency-audit	pass	56s	https://github.com/supdger/sandadmin/actions/runs/50994286240/job/157431927991	
mysql-integration-mysql8.4	pass	4m35s	https://github.com/supdger/sandadmin/actions/runs/50994277531/job/157431901477	
mysql-integration-mysql8.4	pass	4m37s	https://github.com/supdger/sandadmin/actions/runs/50994286064/job/157431928064	
phpstan	pass	23s	https://github.com/supdger/sandadmin/actions/runs/50994277531/job/157431901661	
phpstan	pass	27s	https://github.com/supdger/sandadmin/actions/runs/50994286064/job/157431927806	
phpunit	pass	26s	https://github.com/supdger/sandadmin/actions/runs/50994277531/job/157431901711	
phpunit	pass	29s	https://github.com/supdger/sandadmin/actions/runs/50994286064/job/157431928065	
postgres-integration-pg15	pass	3m15s	https://github.com/supdger/sandadmin/actions/runs/50994277531/job/157431901433	
postgres-integration-pg15	pass	3m16s	https://github.com/supdger/sandadmin/actions/runs/50994286064/job/157431927916	
postgres-integration-pg17	pass	2m49s	https://github.com/supdger/sandadmin/actions/runs/50994277531/job/157431901479	
postgres-integration-pg17	pass	2m35s	https://github.com/supdger/sandadmin/actions/runs/50994286064/job/157431928058	
security-regression	pass	16s	https://github.com/supdger/sandadmin/actions/runs/50994277531/job/157431901697	
security-regression	pass	13s	https://github.com/supdger/sandadmin/actions/runs/50994286064/job/157431927494	
test-integrity	pass	17s	https://github.com/supdger/sandadmin/actions/runs/50994277531/job/157431901461	
test-integrity	pass	14s	https://github.com/supdger/sandadmin/actions/runs/50994286064/job/157431928005	
快档：pre-merge --fast（本地同一套门禁）	pass	2m52s	https://github.com/supdger/sandadmin/actions/runs/50994277531/job/157431901014	
快档：pre-merge --fast（本地同一套门禁）	pass	4m7s	https://github.com/supdger/sandadmin/actions/runs/50994286064/job/157431928052	
Devin Review	pass	0	https://app.devin.ai/review/supdger/sandadmin/pull/262	2 findings for you to triage
dependency-audit	pass	1m6s	https://github.com/supdger/sandadmin/actions/runs/50813480607/job/156817347467	
dependency-audit	pass	1m16s	https://github.com/supdger/sandadmin/actions/runs/50813491886/job/156817386912	
mysql-integration-mysql8.4	pass	4m0s	https://github.com/supdger/sandadmin/actions/runs/50813480352/job/156817348006	
mysql-integration-mysql8.4	pass	3m40s	https://github.com/supdger/sandadmin/actions/runs/50813491895/job/156820947790	
phpstan	pass	29s	https://github.com/supdger/sandadmin/actions/runs/50813480352/job/156817348285	
phpstan	pass	20s	https://github.com/supdger/sandadmin/actions/runs/50813491895/job/156820951888	
phpunit	pass	23s	https://github.com/supdger/sandadmin/actions/runs/50813480352/job/156817348360	
phpunit	pass	23s	https://github.com/supdger/sandadmin/actions/runs/50813491895/job/156821020780	
postgres-integration-pg15	pass	2m39s	https://github.com/supdger/sandadmin/actions/runs/50813480352/job/156817348233	
postgres-integration-pg15	pass	2m54s	https://github.com/supdger/sandadmin/actions/runs/50813491895/job/156821017370	
postgres-integration-pg17	pass	2m53s	https://github.com/supdger/sandadmin/actions/runs/50813480352/job/156817347719	
postgres-integration-pg17	pass	2m53s	https://github.com/supdger/sandadmin/actions/runs/50813491895/job/156821015387	
security-regression	pass	18s	https://github.com/supdger/sandadmin/actions/runs/50813480352/job/156817347996	
security-regression	pass	19s	https://github.com/supdger/sandadmin/actions/runs/50813491895/job/156821034998	
test-integrity	pass	11s	https://github.com/supdger/sandadmin/actions/runs/50813480352/job/156817348034	
test-integrity	pass	11s	https://github.com/supdger/sandadmin/actions/runs/50813491895/job/156820950243	
快档：pre-merge --fast（本地同一套门禁）	pass	3m52s	https://github.com/supdger/sandadmin/actions/runs/50813480352/job/156817348143	
快档：pre-merge --fast（本地同一套门禁）	pass	3m4s	https://github.com/supdger/sandadmin/actions/runs/50813491895/job/156821038455	
X Pull request supdger/sandadmin#262 is not mergeable: the merge commit cannot be cleanly created.
To have the pull request merged after all the requirements have been met, add the `--auto` flag.
```

=== RUN COMPLETE ===
