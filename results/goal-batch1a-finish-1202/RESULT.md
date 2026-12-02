本轮目标达成了。三张改动单都已经合进 `feat/fe-batch1a-1129`：#148 <https://github.com/supdger/sandadmin/pull/148>、#147 <https://github.com/supdger/sandadmin/pull/147>、#149 <https://github.com/supdger/sandadmin/pull/149>，现在状态全是 MERGED。做的事按顺序是：先合入施工单目录的发布剔除修正，再在 #148 后的基线上合入部门与数据字典体验修正，最后合入第一批页头与截断可读性修正。三张单各自都过了真点截图、独立 reviewer、product-check 三关，合并前必需检查也全绿。剩下的只有后续优化建议，不影响本目标完成；本目标不包含部署上线。

## 1. 最终合并状态

文档收尾时在仓库副本 `sandadmin/` 用 `gh pr view` 复核了真实 PR 地址与状态；没有猜 URL。

| PR | 标题 | 状态与合并时间（UTC） | merge commit | 目标分支 | 来源分支 |
| --- | --- | --- | --- | --- | --- |
| #148 <https://github.com/supdger/sandadmin/pull/148> | `fix(ci): 将施工单目录登记为发布剔除` | MERGED，2026-12-02T10:30:00Z | `5873e6707b1e777f42f940ff3cb1fb598ebe21ed` | `feat/fe-batch1a-1129` | `chore/infra-dev-only-specs-1201` |
| #147 <https://github.com/supdger/sandadmin/pull/147> | `fix(web): 补齐部门与字典页遗留体验` | MERGED，2026-12-02T10:59:15Z | `085ea66d550ed9210442c1e1579e7c0d1f746204` | `feat/fe-batch1a-1129` | `feat/goal-pilot-batch1-leftovers-1201` |
| #149 <https://github.com/supdger/sandadmin/pull/149> | `fix(web): 修正第一批页头与截断可读性` | MERGED，2026-12-02T12:29:55Z | `06248224051322cbf99a668e1b8b2d4492aed126` | `feat/fe-batch1a-1129` | `feat/fe-batch1-leftovers-1201` |

补充核对：`git ls-remote origin refs/heads/feat/fe-batch1a-1129` 返回 `06248224051322cbf99a668e1b8b2d4492aed126`，与 `evidence/149-merged-state.json` 中 `baseBranchRemoteHead` 一致；即目标分支远端头就是 #149 的 merge commit。`evidence/147-merged-state.json` 也记录了 #147 的 merge commit、合并时间与 MERGED 状态。

## 2. 三关总表

| PR | 第一关：验收环境真点 + 点测表 + 截图 | 第二关：reviewer 独立核验 | 第三关：product-check 逐页体验 | 合并前检查 |
| --- | --- | --- | --- | --- |
| #148 | 通过。`evidence/148-click-table.md` 4 项全通过；`shots/148-workbench-full.jpeg` 留证；`evidence/148-console.log` 无 error/unhandled rejection。 | PASS：`agy/neon-148-review.txt`。 | PASS：`agy/neon-148-product.txt`。 | `evidence/148-gh-checks.txt` 9/9 pass，含 2 个 `dependency-audit`。 |
| #147 | 通过。`evidence/147-click-table.md`、`evidence/147-verification-results.json`：12/12 pass，`consoleErrors=[]`、`requestFailures=[]`；10 张 `shots/147-*.jpg` 留证。 | 初始 `agy/neon-147-review.txt` 因 3 张交互截图名不副实 REJECT；重拍后 `agy/neon-147-review-recheck.txt` PASS。 | 初始 `agy/neon-147-product.txt` 同样因截图证据不足 REJECT；复核 `agy/neon-147-product-recheck.txt` PASS。 | `evidence/147-gh-checks.txt` 9/9 pass，含 2 个 `dependency-audit`。 |
| #149 | 通过。合并态重跑 `evidence/149-verify-run.log`：41/41 PASS、40 张截图；`evidence/149-verification-results.json`：`consoleErrors=[]`、`requestFailures=[]`、`shotCount=40`。 | PASS：`agy/neon-149-review.txt`。 | PASS：`agy/neon-149-product.txt`。 | `evidence/149-merged-state.json` 记录 merge 前 `checksAllPass=true`、`dependencyAuditRuns=2`、`mergeStateStatus=CLEAN`；`evidence/149-push-after-merge.txt` 记录 9/9 pass。 |

## 3. 各单明细

### #148：施工单目录发布剔除

- 改动范围：`evidence/148-diff-stat.txt` 显示净 diff 只有 `.specs/.gitkeep` 与 `tools/dev-only-paths.txt` 两个文件、2 行新增；这是 #148 本身的基础设施修正。
- reviewer 核验：`agy/neon-148-review.txt` 判定 `.specs/.gitkeep` 是空占位文件，`tools/dev-only-paths.txt` 只新增登记 `.specs` 剔除所需内容；未修改检查脚本、门禁断言、`.gitattributes` 或业务代码。
- 发布包自检：`evidence/148-build-release-self-check.log` 跑完 1/8 至 8/8，最终 `OK 自检通过`；`.specs` 不进生产包。
- 第一关：本单无页面 diff，因此点测范围是基础登录与工作台冒烟；`evidence/148-click-table.md` 记录登录页跳转、“一键进入”、工作台整页渲染、控制台检查均通过。
- 第三关：`agy/neon-148-product.txt` 认可“无页面 diff，逐页业务体验不适用”，并核验工作台截图和控制台日志无异常。
- 合并：2026-12-02T10:30:00Z 合入，merge commit `5873e6707b1e777f42f940ff3cb1fb598ebe21ed`。

### #147：部门与数据字典遗留体验

- 改动范围：`evidence/147-diff-files.txt` 与 `evidence/147-diff-stat.txt` 显示净 diff 为 5 个业务/测试文件加 `.specs/TASK-20261201-01/` 三份流水线文档，共 8 个文件。
- `tools/dev-only-paths.txt` 红线：#147 早期曾因越界改它被打回；最终净 diff 不含 `tools/**`。`agy/neon-147-review.txt` 明确记录原越界文件已在提交 `a6fc604` 还原，最终有效 diff 不含 `tools/**`、门禁断言或无关文件。这里必须把话说准：`tools/dev-only-paths.txt` 是 #148 的净 diff 内容，不是 #147 或 #149 的净 diff 内容。
- 门禁回填：`agy/neon-147-review.txt` 核验 `02_acceptance.yaml` 只回填 `GATE-01` 至 `GATE-05` 的执行证据，未改门禁 `command`、`expected`、`execution_limits` 或 `semantic_assertions`。
- 本地门禁：同一 reviewer 报告记录 `GATE-01` 22/22 passed、`GATE-02` Playwright 4/4 passed、`GATE-03` 类型检查与 lint 无错、`GATE-04` 退出码 0、`GATE-05` 11 项 PASS；`pre-merge --fast` 全部门禁通过，PHPUnit 1187 tests 全过。
- 第一关：`evidence/147-verification-results.json` 记录 12 项全 pass；部门树底栏、关键词筛选、状态筛选保留祖先、无结果空态、字典空态新建入口、系统/插件字典禁用原因、自建组可用入口、深色模式和控制台/请求检查均通过。
- 证据返工：首轮 reviewer/product 都只因 3 张核心交互截图没拍到目标状态而 REJECT；重拍后 `agy/neon-147-review-recheck.txt` 核验 `147-05`、`147-06`、`147-07` 及补拍的 `147-09`、`147-10` 均到位，且 10 张截图哈希互不相同、均小于 400KB，最终 PASS。`agy/neon-147-product-recheck.txt` 也逐张复核后 PASS。
- 合并：2026-12-02T10:59:15Z 合入，merge commit `085ea66d550ed9210442c1e1579e7c0d1f746204`。

### #149：第一批页头与截断可读性

- 改动范围：`agy/neon-149-review.txt` 核验净 diff 只有 5 个前端文件：`web/src/components/PageHeader.tsx`、`web/src/pages/data/DictPage.tsx`、`web/src/pages/org/depts/DeptsPage.tsx`、`web/src/pages/org/users/UsersPage.tsx`、`web/e2e/menu-smoke.spec.ts`；未碰 `server/`、`contract/`、`.github/`、`sandadmin-artd/`、lockfile、mock 或 API。
- 修复内容：共享页头“标题 — 说明”同一行、窄屏省略可悬停看全文；字典组名、账号筛选选中值等截断处可悬停看完整内容；部门页“负责人已停用”保持单行；补充对应 Playwright 回归。
- 第一关：`evidence/149-verify-run.exit` 为 0；`evidence/149-verify-run.log` 与 `evidence/149-verification-results.json` 记录 41/41 PASS、40 张截图、控制台错误 0、请求失败 0。`agy/neon-149-review.txt` 特别核验截图中含有 #147 合入后的决定性特征（部门页“共 7 条”底栏、字典空态新建按钮），证明点测是在合并态而非陈旧基线上跑的。
- reviewer：`agy/neon-149-review.txt` PASS；该报告还记录独立重跑 Playwright 5/5 passed，未改 `tools/dev-only-paths.txt`，未改或放水门禁断言，`menu-smoke.spec.ts` 为纯新增测试。
- product-check：`agy/neon-149-product.txt` PASS；逐页验收工作台、账号、部门、岗位、数据字典、参数配置、回收站、深色模式和窄屏页头，未发现阻断或严重问题。
- 推送与 CI：`evidence/149-push-after-merge.txt` 是 merge 前的推送与 checks 证据，记录普通推送 `7594bed..3a8864c`、PR head `3a8864c901ab7744e5a600154bfbc2abc38db667`、9/9 checks pass、`mergeStateStatus=CLEAN`。该文件写于 merge 前，所以其中“PR remains open”只是当时状态；最终状态以 `evidence/149-merged-state.json` 和当前 `gh pr view` 为准。
- 合并：2026-12-02T12:29:55Z 合入，merge commit `06248224051322cbf99a668e1b8b2d4492aed126`；目标分支远端头也已核对该 commit。

## 4. 截图核验

文档收尾时重新统计了 `shots/`：

| 前缀 | 张数 | 备注 |
| --- | ---: | --- |
| `147-*` | 10 | 部门与字典真点截图 |
| `148-*` | 1 | 工作台整页截图 |
| `149-*` | 40 | 合并态 41 项点测配套截图 |
| 合计 | 51 | 全部在 `shots/` 内 |

最大文件是 `shots/149-04-user-full.jpg`，143,302 字节，约 139.9 KiB。无论按 400,000 字节还是 400 KiB 口径，51 张截图全部在 400KB 内；没有超过限制的截图，因此未改动任何截图。

## 5. Semi MCP 调用记录

本轮按要求检索了当前工作目录的 `evidence/`、`agy/`、仓库 `.specs`，以及 `~/agent-work/assistant` 下第一批页面改动单相关前序目录，重点包括 `goal-pilot-plan-1201`、`goal-pilot-exec-1201`、`goal-pilot-rework-1201`、`goal-pilot-devrefs-fix-1201`、`pilot-149-click-1202`、`verify-148-1202`、`grokbot-handover-1201` 和各 `fe-batch1a-*` 目录。找到了前序成功 Semi MCP 调用记录，来源如下：

1. `/Users/supdger/agent-work/assistant/goal-pilot-plan-1201/RESULT.md` 第 47–58 行明确列出“Semi MCP 调用记录”。
2. 原始结果文件 `/Users/supdger/agent-work/assistant/goal-pilot-plan-1201/semi-mcp-results.json` 存在；复核其 JSON 中 server 为 `semi-mcp` 1.0.22，工具列表含 `get_semi_document`，6 次调用均 `isError=false`。文件大小 150,196 字节，SHA-256 与前序 RESULT 中登记值一致。
3. 当前仓库副本 `sandadmin/.specs/TASK-20261201-01/01_spec.md` 第 109–120 行，以及当前证据 `evidence/147.diff` 第 115–126 行，保存了同一组查询摘要。

成功调用均为 `get_semi_document`，并指定 Semi Design `2.104.0`：

| 查询内容 | 记录到的关键结论 |
| --- | --- |
| `Empty` | 支持 `image`、`darkModeImage`、`title`、`description`，并可用 `children` 自定义行动内容。 |
| `Button` | `type` 可用 `primary`，`theme` 可用 `solid`；有 `icon`、`disabled` 等标准属性。 |
| `Tooltip` | `content` 承载提示内容；默认 `trigger` 为 `hover`；children 为 disabled 时 Semi 可包一层 span。 |
| `Dropdown` | `Dropdown.Item` 支持 `disabled` 与 `type="danger"`。 |
| `Table` | `pagination` 可设为 `false`；`footer` 可渲染表格尾部。 |
| `Pagination` | `showTotal`、`showSizeChanger` 是分页能力；该任务明确不启用分页控件。 |

诚实边界：当前工作目录没有 `semi-mcp-results.json` 的副本，原始 JSON 仍在 `goal-pilot-plan-1201`；本文件不把它伪造成当前目录产物。`pilot-149-click-1202`、`verify-148-1202` 等目录未找到额外的成功 Semi MCP 调用记录。续跑未改前端实现；交接事实说明续跑中曾尝试用 semi MCP 查询 `Tooltip`、`Typography`、`Select` 的 2.104.0 文档，但工具调用被非交互权限拒绝。`run.log` 只能看到通用 `rejected a tool call that requires confirmation` warning，不能证明这些查询成功；因此它们不列为成功调用，也不冒充已发生。

## 6. 中断与续跑事实

- `status.log` 记录了 start 后继续 resume #1 至 #4。
- `run.log` 记录了 connection error、free model rate limit，以及多次非交互模式下工具调用需要确认而被拒绝的 warning。
- 本续跑完成的是 #149 的推送、reviewer、product-check 与 merge 收口；本次文档收尾只写 `RESULT.md`，没有改实现、没有改门禁、没有提交/推送/合并。

## 7. 偏差、矛盾与红线说明

1. `task.md` 写了“本目录 AGENTS.md”，但 `/Users/supdger/agent-work/assistant/goal-batch1a-finish-1202/AGENTS.md` 不存在；这点不掩盖。仓库副本内存在 `sandadmin/AGENTS.md`，本收尾遵守其仓库规则，但它不是任务书字面所说的工作目录 AGENTS。
2. #149 在 `.specs/` 下没有独立任务包；`TASK-20261201-01` 属于 #147。`agy/neon-149-review.txt` 已明确说明其验收口径：以 #149 PR 自述范围、与 #147 施工单分工互证，以及通用硬约束为准。这里不把 #149 伪装成有独立 `.specs` 任务包。
3. 任务书说 #147 在 #148 后基线上 rebase；实际在不 force push、不改别人分支历史的约束下，采用把已含 #148 的目标分支非破坏性 merge 进 PR 分支的方式。`agy/neon-147-review.txt` 已核验这是合理实现，且最终三点 diff 干净。
4. #149 本地 `evidence/149-premerge-fast.exit` 为 1，原因是 `UserSelect.test.tsx` 一次 userEvent 时序 flake；`evidence/149-userselect-rerun.log` 单文件重跑 3/3 passed，CI 同一套快档在同一 head 全绿。该事实已列入后续建议，不作为本目标阻断。
5. #148 的净 diff 确实包含 `tools/dev-only-paths.txt`，这是该单自身的发布剔除修正；#147 和 #149 的最终净 diff 均未触碰该文件。门禁断言没有被改或放水。
6. 未建库、未迁移、未改编号表；#147/#149 为前端展示层与测试证据闭环，#148 为发布剔除基础设施修正。未做部署上线或线上验证，因为本目标只要求合进 `feat/fe-batch1a-1129`。

## 8. 剩余/后续建议（均非本目标阻断）

来自 `agy/neon-149-product.txt` 的 3 条非阻断产品建议：

1. 数据字典左栏插件组标签“插件：流程…”自身被截断，本次 Tooltip 只覆盖组名；建议后续给标签也补悬停全文或放宽宽度。
2. 账号管理左侧部门树中“运营部（已停用）”在窄栏内断行位置不自然；建议另案优化状态标签或缩进。
3. 账号管理首行“管理员”的操作列灰色“暂未开放”对普通用户不够明白；建议后续改成说明性禁用 Tooltip 或更明确措辞。
4. 另有一条仅记录观察：字典右侧空态副文案沿用共享 Empty 的“这里还没有内容”，与“在左边选一个选项组”略有重复感。

来自 `agy/neon-149-review.txt` 的非阻断工程观察：

1. 稳定化 `UserSelect.test.tsx` 的 userEvent 时序 flake，避免后续切片被误伤。
2. `web/e2e/` Playwright 冒烟尚未接入强制门禁；建议另单补齐，不要让新增回归只靠本地自觉运行。
3. DictPage 组名与 UsersPage 筛选值的 Tooltip 目前未截断时也会弹出，可后续改为仅截断时启用。
4. 相关 Tooltip 对纯键盘用户不可达，属于轻微可访问性欠账。
5. PageHeader 分隔符“ — ”硬编码在组件内；多语言化时再考虑进语言包。

来自 #147 验收的非阻断观察：深色模式下数据字典左栏既有选项组标题对比度偏低；该处不在 #147 净 diff 内，建议另案排修。

## 9. 文档收尾自检

- 本文件首段为 5 句大白话，先说结论、PR 链接与状态、三关结果和剩余事项。
- 本文件引用的 PR URL 来自 `gh pr view`，不是手写猜测。
- 截图统计已复核：51 张全在 `shots/`，最大 143,302 字节，全部小于 400KB。
- 本文件只记录证据路径、commit、检查状态和组件查询名；未写密码、凭证或密钥明文。
- 本收尾未修改实现、测试、门禁、截图或仓库内容，未执行提交/推送/合并。

=== RUN COMPLETE ===
