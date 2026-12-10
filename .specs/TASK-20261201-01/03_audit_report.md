# TASK-20261201-01 独立审校报告

- **审校对象**：`supdger/sandadmin` PR #147（分支 `feat/goal-pilot-batch1-leftovers-1201`）
- **审校头 SHA**：`399c1164d278b732775c18e0c8f6e43470da6605`
- **对照基线**：`feat/fe-batch1a-1129` @ `21eadd4a7e75f807e020e4820e71e79bd89c74f6`
- **审校依据**：`01_spec.md`、`02_acceptance.yaml`、相对基线完整 diff、commits/files 清单，以及头 SHA 上的 `DeptsPage.tsx` 全文（不只看新增 hunk）
- **审校过程**：2026-12-01 18:23–18:35 PT，Antigravity 新会话 `gemini-4-neon-medium`（工作目录 `/Users/supdger/agent-work/grokbot/goal-pilot-neon-audit-1201/`，不续写稿会话）出初稿；2026-12-01 21:02 PT 起由技术总监对照完整文件独立核证并纠正一处误判后再定稿。

## 最终裁决（Verdict）
- **结论**：**REJECT**（打回，需执行层返工）
- **门禁核验**：automated_gates 全部为 PASS 且附带有效终端输出？**是**（`02_acceptance.yaml` 中 `GATE-01` 至 `GATE-05` 均已回填 `status: PASS`、`exit_code: 0` 与具体输出摘要）。打回原因不是门禁缺失，而是 `ASSERT-01` 越界。返工并去掉越界文件后，须在最终头 SHA 上重跑全部门禁并更新 `execution_proof`。

## 逐条断言核验（Semantic Assertions）

| 断言 ID | 核验结果 | 审校证据 / 发现的问题（精确到文件与行号） |
| :--- | :--- | :--- |
| ASSERT-01 | **FAIL** | **越界修改禁止触碰文件**：相对基线 diff 除任务包 3 个文件和允许的 5 个业务/测试文件外，还修改了 `tools/dev-only-paths.txt`（提交 `399c1164`，在约第 48–49 行新增注释和 `rm .specs`）。`01_spec.md` 第 20–30 行明确限定允许修改的业务/测试文件仅为上述 5 个，并将 `tools/**` 列入「禁止触碰（Read-Only）」；`ASSERT-01` 要求除任务包外实现 diff 只改这 5 个文件。即使改动目的是把施工单目录登记进发布剔除清单，也不能由本单执行层越界改只读文件。其余 5 个业务/测试文件及 3 个 `.specs/TASK-20261201-01/` 文件符合清单，未见改写门禁断言。 |
| ASSERT-02 | **PASS** | **底栏只出现在成功且非空分支，首次加载和空结果都不会渲染「共 0 条」。** 头 SHA 上 `web/src/pages/org/depts/DeptsPage.tsx` 第 615 行：`isFirstLoading = treeQuery.isPending && !treeQuery.data`。第 710–753 行是互斥分支：出错或暂停走 `OrgErrorState`（无底栏）；`isFirstLoading` 走另一张 `dataSource={[]}` 且 `loading` 的 `Table`（第 719 行，**没有** `footer`）；`depts.length === 0` 走既有 `Empty`（第 720–734 行，无底栏）；只有成功且非空才渲染带 `footer` 的 `Table`（第 736–752 行），文案为 `t('common:list.total', { count: allIds.length })`，`N` 来自当前响应树递归 `flattenIds`。因此 Neon 初稿把第 747–751 行的 `footer` 当成「无条件传入、首次加载会显示共 0 条」是误判，已纠正。`DEPT-T1..T4`（`DeptsPage.test.tsx`）覆盖了共 7/1/2 条、无结果不显示「共 0 条」、且无 `.semi-pagination`。刷新中非空列表仍走带底栏的表格（`loading={treeQuery.isFetching && !isFirstLoading}`），符合「仅成功且非空时显示」。 |
| ASSERT-03 | **PASS** | `web/src/pages/data/DictPage.tsx` 第 578–588 行：在 `!selectedTypeId` 且 `groups.length > 0` 时，于共享 `<Empty title={t('detail.noSelection')}>` 的 children 中按 `canCreate` 渲染 Semi `<Button type="primary" theme="solid" onClick={() => setTypeModal({ open: true, type: null })}>{t('group.add')}</Button>`；无硬编码浅色样式与文案，无权限不渲染按钮。`DictPage.test.tsx` 覆盖 `DICT-T1`（只打开新建弹窗、不自动选组、按钮本身不发 POST）与 `DICT-T2`（只读账号不显示按钮）。`GATE-02` 深色白底回归通过。 |
| ASSERT-04 | **PASS** | `web/src/i18n/locales/zh-CN/dict.ts` 新增 `deleteTypeSystemLockedHint: '系统自带字典正被系统功能使用，不能删除'`，并保留既有 `deleteTypeLockedHint`。`DictPage.tsx` 基于既有 `typeSourceKind(currentType)` 区分 `sourceKind === 'system'` 与其他非 `custom` 来源，分别作为 Tooltip 文案。`DICT-T3`（用户状态）、`DICT-T4`（客户来源）、`DICT-T5`（插件来源审批状态不误用系统专属文案）、`DICT-T6`（自建请假类型可用且无误弹窗）均已覆盖。 |
| ASSERT-05 | **PASS** | 全量 diff 未触碰 `contract/openapi.yaml`、`server/**`、`web/src/api/**`、`web/src/mocks/**`、`web/package.json`、`web/pnpm-lock.yaml`；未新增请求、未改权限码/错误码/接口类型，`id` 保持字符串处理；空态按钮只打开弹窗。`GATE-03` 与 `GATE-05`（`php tests/http-error-data-test.php` 11 项全过）均通过。越界文件是 `tools/dev-only-paths.txt`，记在 `ASSERT-01`，不重复记入本条。 |
| ASSERT-06 | **PASS** | 通读业务与测试 diff，无 `TODO`、`FIXME`、`.skip`、`.only`、`any` 逃逸、mock 写死返回值或删改/削弱既有测试断言；测试由基线 12 条增至 22 条（`DEPT-T1..T4` 4 条 + `DICT-T1..T6` 6 条），与 `GATE-01` 输出吻合。 |

## 边界漏洞与回归风险（挑刺区）
- **致命缺陷（Blocker，必须修复）**：
  1. **Blast Radius 越界（`tools/dev-only-paths.txt`，提交 `399c1164`）**：修改了 `01_spec.md` 第 30 行明确列为 Read-Only 的 `tools/**` 文件，直接违反 `ASSERT-01`。不能因为「为了过发布剔除检查」而放过执行层越界改只读清单。

- **次要建议（Non-blocking，可记录不阻塞）**：
  1. **CI 与基线检查记录**：本单快档 `pre-merge --fast`（2026-12-01 17:47 America/Los_Angeles）及 `phpunit`、`phpstan`、`security-regression`、`pg15`、`pg17`、`mysql8.4` 均已通过；`dependency-audit` 仍失败，属既有基线问题，不作为本单 REJECT 原因，但记录在案。
  2. **PR #147 标题与正文过时**：当前 PR 标题仍为「docs(specs): 第一批遗留三项施工单」，正文仍声明「只交付施工单、不包含业务实现、不进入实现阶段」，与实际已含业务实现提交矛盾；返工完成后应同步更新 PR 标题与说明。
  3. **首次加载测试未单列**：`DEPT-T1..T4` 未单独覆盖首次 loading 态。实现上该态已走无 `footer` 的另一张表格，不构成缺陷；若返工时顺便补一条延迟响应测试可以，但不是本单必改。
  4. **禁用项 Tooltip 键盘可访问性**：`Tooltip` 主要是悬停触发，测试也按悬停验证，已满足施工单「悬停或聚焦」的最低要求；后续若要补强键盘聚焦提示，可另排，不阻塞本单。
  5. **范围外声明**：本单不涉及一般 1/2/4、#142–#145 或后 10 项；本报告不建议将 #141 合入主线，也不建议发布。

## 返工指令（仅当 Verdict 为 REJECT 时填写）
直接给执行 Agent 的精准修复指令，禁止重新发散需求：

- `tools/dev-only-paths.txt`：越界修改了 `01_spec.md` 禁止触碰的 `tools/**` 文件 -> 将该文件完整还原至基线 `21eadd4a7e75f807e020e4820e71e79bd89c74f6`，确保本分支除 `.specs/TASK-20261201-01/` 外仅包含施工单允许的 5 个文件。若还原后发布剔除或同类检查失败，把失败证据交回，**禁止**再次修改 `tools/**`；须另走独立基础设施变更合入基线，或由规划层先正式修订 `01_spec.md` 的 Blast Radius 与只读清单后再做。不要在本单里「顺便」改门禁或施工单断言。
- `web/src/pages/org/depts/DeptsPage.tsx` 的底栏实现**不要改**。首次加载和空结果已经走无底栏分支，不存在「共 0 条」的首次加载漏洞；不要为这条误判再加一层重复守卫，也不要改查询参数、拖拽、删除、状态切换、权限判断或表格列。
- 不要修改 `01_spec.md`、`02_acceptance.yaml` 中的门禁定义和断言，不要改 `web/e2e/menu-smoke.spec.ts`、`web/src/mocks/**`、`web/src/api/**`、`server/**`、`contract/**` 或其他未列明文件。
- 返工完成后，必须在最终提交上重新执行全部 5 项门禁（`GATE-01` 至 `GATE-05`），并更新 `02_acceptance.yaml` 的 `execution_proof` 为最新真实终端输出摘要；同时把 PR 标题和正文改成与实际改动一致。
