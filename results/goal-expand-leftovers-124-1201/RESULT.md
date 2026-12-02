# 第一批 8 页体验验收遗留 3 项修复结果

## 结论

- 状态：**通过；独立验收已通过；已提交、推送并创建 PR，未合并**。
- 分支：`feat/fe-batch1-leftovers-1201`
- 基线 SHA：`21eadd4a7e75f807e020e4820e71e79bd89c74f6`
- 实现提交 SHA：`7594bed60f460463a772ffe27a1b91cafe95c50f`
- PR 链接：https://github.com/supdger/sandadmin/pull/149
- PR 状态：`OPEN`；base=`feat/fe-batch1a-1129`，head=`feat/fe-batch1-leftovers-1201`，GitHub 返回 `mergeable=MERGEABLE`。
- 未做事项：未合并、未发布、未出生产包、未建库、未改 #141 本身、未改 #142–#145、未碰 #147 已完成项。

## 修改文件（仓库内仅 5 个）

1. `web/src/components/PageHeader.tsx`
   - 共享页头改为同一 flex 行：`标题 — 说明`。
   - 标题与分隔符不收缩；说明占剩余空间，窄屏时单行省略并悬停显示全文。
2. `web/src/pages/data/DictPage.tsx`
   - 字典左侧组名保留必要截断，同时增加悬停全文 Tooltip。
3. `web/src/pages/org/users/UsersPage.tsx`
   - 账号搜索框由 150px 加宽到 170px，占位「搜姓名或登录账号」可完整显示。
   - 角色、部门、岗位筛选由固定 width 改为 minWidth + 内容自适应宽度，并保留 `maxWidth: 100%` 防止撑破页面。
   - 三个筛选的已选值增加悬停全文 Tooltip；实测点击后下拉仍能正常打开。
4. `web/src/pages/org/depts/DeptsPage.tsx`
   - 负责人列由 112px 加宽到 144px。
   - 「负责人已停用」禁止折行，客服部该提示保持一行。
5. `web/e2e/menu-smoke.spec.ts`
   - 新增回归测试「第一批页标题一行展示，关键截断能看全」。
   - 覆盖 7 个有共享页头的第一批路由（壳本身无独立页头）、字典组名截断可读、账号搜索占位、筛选选中值、客服部负责人停用提示。

## 三项修复与验证

### 1. 各页标题改成「标题 — 说明」一行

- 实现位置：`web/src/components/PageHeader.tsx`。
- 浏览器核查路由：`/`、`/system/user`、`/system/dept`、`/system/post`、`/data/dict`、`/system/params`、`/system/recycle`。
- 实测每个页头文本均为「标题 — 说明」，行容器高度约 28px，未出现标题/说明上下两行；1280px 宽无页面级横向滚动。
- 独立验收在 1280px、1024px、768px 三档宽度复核上述路由，24 组测量均确认同一行且无页面横向滚动；`/` 即标题为「系统工作台」的 IT 工作台，「壳」本身不是独立标题页。
- Playwright 回归逐路由断言：存在分隔符，页头行高不超过 32px。

### 2. 字典左侧组名、账号搜索占位、部分筛选值截断

- 字典组名：
  - `审批状态` 在左栏仍为截断视觉，但悬停已出现完整 Tooltip「审批状态」。
  - 这符合任务允许的「完整展示或悬停看到全文」。
- 账号搜索占位：
  - 输入框宽度 170px；浏览器 canvas 量得占位文本约 112px，可用文本宽度约 124px，可完整显示。
- 筛选值：
  - 实测选中值：
    - 角色「技术负责人」控件约 116px，文本 70px，`scrollWidth === clientWidth`；
    - 部门「客服部」控件约 122px，文本 42px，`scrollWidth === clientWidth`；
    - 岗位「高级后端工程师」控件约 144px，文本 98px，`scrollWidth === clientWidth`。
  - 三个已选值都有悬停全文兜底；实测角色/部门/岗位点击后下拉均能打开。
  - 独立验收额外造长值复核：超长岗位 448/448px 完整展示；极端超长岗位发生省略时 `scrollWidth=784`、`clientWidth=744`，悬停可见全文且下拉仍可打开；超长部门 560/560px 完整展示。
  - 独立验收扫描第一批其余筛选控件：部门/岗位状态、回收站类型、任务状态均为固定短枚举，现有宽度足够，未发现另一个明显会因固定宽度截断动态选中值的控件。
  - 1280px 宽无页面级横向滚动。

### 3. 客服部「负责人已停用」不再两行

- 实现位置：`web/src/pages/org/depts/DeptsPage.tsx`。
- 浏览器实测客服部负责人单元格宽 144px，「负责人已停用」文本宽 84px、高 20px，`scrollWidth === clientWidth`，不再折成两行。

## 已运行检查

在 `web/` 下：

- `corepack pnpm typecheck`：通过（`tsc --noEmit` 无错误）。
- `corepack pnpm lint`：通过（`eslint .` 无错误）。
- `corepack pnpm test`：通过；130 个测试文件通过，598 个测试通过、2 个跳过。
- `corepack pnpm test:smoke`：通过；5/5 passed。包含新增的标题/截断/负责人单行回归，以及既有菜单页无报错、无空白、1280 宽无页面级横向滚动检查。
- 手工浏览器核查：上述 7 个页头路由、字典 Tooltip、账号筛选控件、客服部负责人提示均已核查；筛选下拉交互未受 Tooltip 影响。
- 命名自查：
  - `naming_check.py code --diff -`：无 FAIL/WARN 输出。
  - `naming_check.py notes --diff -`：无 FAIL/WARN；仅有注释占比 INFO。
  - `naming_check.py terms naming-terms.tsv --diff -`：无 FAIL/WARN 输出。
- 未运行生产 build：按任务与 Vite 前端规则，本地验证不出生产包。

## 提交前质量审查与 hook 状态

- 提交前核对 `git status` / `git diff --name-only`：只有上述 5 个已授权文件，无新增或无关变化。
- 已审查实际暂存差异：变更均为第一批后台体验验收的长期产品代码或回归测试；没有新增文件、临时产物、过程证据或密钥。
- `python3 /Users/supdger/.codex/tools/scan_change_quality.py <repo>`：`SUMMARY changed_paths=5 code_paths=5 failures=0 review_leads=0 incomplete=0 exit=0`。
- repository review 流程：
  - `--repository-review prepare` 生成 staged tree `c4bb87156c36ef838cc68757b6dbce0091f9b1d5`，`risk_paths={}`；
  - 已把长期用途结论写到仓库外 `/tmp/goal-expand-leftovers-124-1201-repository-review.json`；
  - `--repository-review record` 成功；
  - `--repository-review check` 输出 `Repository content review matches actual staged tree c4bb87156c36ef838cc68757b6dbce0091f9b1d5.`
- pre-commit hook：`core.hooksPath` 未设置；`.git/hooks/` 只有 Git 自带 `*.sample`，仓库未发现 `.husky`、可执行 `pre-commit` 或 `.pre-commit-config.yaml`。因此本仓实际未接入 pre-commit hook；提交未使用 `--no-verify`，也没有发明或改动 hook。
- 通用 `scripts/security/run-security-baseline.sh` 在本仓不存在，未运行。

## 提交、推送与 PR

- 只暂存 5 个指定文件，未使用 `git add -A` / `git add .`。
- 提交：`7594bed60f460463a772ffe27a1b91cafe95c50f`（`fix(web): 修正第一批页头与截断可读性`）。
- push 前 `git ls-remote --heads origin feat/fe-batch1-leftovers-1201` 无输出，远端同名分支不存在。
- push 结果：创建远端新分支 `origin/feat/fe-batch1-leftovers-1201` 并设置 upstream。
- PR 创建前确认无同 head 的既有 PR；创建后得到 #149。
- PR 复核：base=`feat/fe-batch1a-1129`、head=`feat/fe-batch1-leftovers-1201`、state=`OPEN`、commit=`7594bed60f460463a772ffe27a1b91cafe95c50f`。
- 未合并 PR。

## 本地服务状态

- 验证用 dev server / Playwright webServer 已停止。
- 最终复核 `lsof -iTCP:19100 -sTCP:LISTEN` 无输出，端口 19100 无监听进程。
- 未发现本任务遗留的 dev server / Playwright 运行进程。

## 模型与子代理记录

- 主会话：请求/运行目标为 SWE-2.1 High；`sessions.db` 的 `sessions.model` 字段为空，但当前会话多条 assistant 消息的 `metadata.generation_model` 记录为 `swe-2-1-high`，因此主会话实际模型按 `swe-2-1-high` 记录。
- 实现子代理：档案 `dv-implementer`，指派要求 `swe-2-1-high`；`sessions.db` 中实现完成消息节点 674/675 与提交/PR 完成消息节点 1128 的 `metadata.generation_model` 均为 `swe-2-1-high`。
- 独立验收子代理：档案 `dv-verifier-swe`，指派要求 `swe-2-1-high`；`sessions.db` 中验收完成消息节点 1035 的 `metadata.generation_model` 为 `swe-2-1-high`。
- 未使用 Fable、Opus、Sonnet 或其他 Claude 模型。

## 剩余风险 / 未验证项

- 新增 e2e 对超长筛选值 Tooltip 与点击交互的固化仍偏弱；独立验收已用浏览器脚本实际造长值复核通过，后续可把长岗位/长部门用例固化进 e2e。
- Tooltip 主要是悬停路径；字典组名 DOM 保留完整文本，筛选值也可打开下拉查看完整选项，本轮不作为缺陷。
- PR 尚未合并，线上/生产环境未验证；这是任务边界内状态。
