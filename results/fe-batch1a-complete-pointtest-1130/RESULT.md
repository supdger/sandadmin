# RESULT — sandadmin PR #146 第一批页面正式点测汇总

汇总时间：2026-11-30（本机）。本文件只汇总 `ENVIRONMENT.md`、`POINTTEST-UI.md`、`MACHINE-CHECKS.md`、`FOLLOWUP-REG1-DELETE404.md`、`FOLLOWUP-PARAMS-REG6.md`、`FOLLOWUP-RELOAD-PERSISTENCE.md` 及截图证据；不修改候选实现，不提交、不推送、不合并、不发布、不 build。是否达到交付门槛由技术总监核证据后判定。

## 1. 环境与完整性

| 项 | 事实 |
| --- | --- |
| 目标分支 / HEAD | `feat/fe-batch1a-complete-1130` 远程分支头与任务 worktree HEAD 均为 `7d8b0d14fd4cfdcb4955675d20b22fdf430cb9b2` |
| base 记录 | `feat/fe-batch1a-1129` 远程为 `a285fd839df7a95d7a03c63c451cfab23fd656a6` |
| 输入稿 | `inputs/1x-第一批页面-对照成熟后台-1130.md` 33684 字节，SHA-256 `40478f809d8cb38d0e397f0a698125839c12ed75a72ccaa0ae586724f39a5ccf`；`inputs/1x-第一批可先做页面-1129.md` 18444 字节，SHA-256 `e197b1ff47120310ab779ba1b4528e33b7648f18a682b5f8b0d27392e43c324e`；两份均与任务书一致 |
| worktree 状态 | 点测/机器检查开始与结束 `git status --short` 均为空（clean）；报告写入任务目录，不进入候选 worktree |
| 服务 | vite dev + MSW mock，`http://localhost:5173/login?dev=1` HTTP 200；只做非生产模拟数据与一键进入 |
| 浏览器 | 真实 Chromium（Playwright），视口 1280×800；浅色走查后切深色看关键页 |
| 证据目录 | `evidence/screenshots/` 当前共 80 张 PNG；另有脚本、console 与机器日志证据 |
| 边界 | 未做真实登录链；未执行 build；未改源码/PR 分支；未动隔离库 |

## 2. 点测表

### 2.1 正式稿短验收清单第 1–8 条

| 条 | 判定 | 操作步骤 | 实际结果 | 截图文件名 |
| --- | --- | --- | --- | --- |
| 1. 工作台 | 通过 | 打开 `/login?dev=1` 一键进入工作台，查看首屏四卡、说明、下半屏和是否有律所开通/停用入口 | 四卡数字随数据变化记录为在用账号 26→27 人（新建账号后变化）、在线 4 人、插件 2 个、服务状态运行正常，均有白话说明；下半有待办与安全提醒、最近动态，不是大片空白；未见开通或停用律所入口 | `light-01-workbench.png`；深色复核 `dark-01-workbench.png` |
| 2. 新建部门/岗位/字典并刷新；部门状态筛 | 通过 | 新建 `PT1130空部门`、`PT1130验收岗位`、字典项 `PT1130状态`；保存后刷新查看；部门列表切「已停用」再清空筛选 | 部门创建后 toast+行出现，刷新仍在；岗位 `PT1130验收岗位` 新建后进入岗位列表，并经真实浏览器整页 reload 后仍在；`用户状态` 字典项由 3 条变 4 条，新建项 `PT1130状态` 也经真实浏览器整页 reload 后仍在；部门状态筛选 URL 为 `status=disabled`，能出停用部门与结构父级，「清空筛选条件」可还原 | `light-02-dept-before-create.png`、`light-04-dept-after-reload.png`、`light-03-dept-filter-disabled.png`、`light-05-position-before-create.png`、`light-06-position-created.png`、`followup-position-after-reload.png`、`light-07-dict-initial.png`、`light-08-dict-user-status.png`、`light-09-dict-user-status-item-created.png`、`followup-dict-after-reload.png` |
| 3. 空部门新建普通账号；多维筛选；账号底栏/操作列；1280 左树 | 通过 | 进入 `PT1130空部门` 空态，点「在此部门新建账号」创建 `PT1130测试员/pt1130tester`；刷新；分别按全部/已启用/已停用、部门树、角色、最近进入日期筛选并清空；查看 1280 宽左树、表格列、底栏和操作列 | 空态文案与就地新建入口正确；账号保存刷新仍在，显示「还没进入过」、状态「正常」；启用、停用空态、角色、日期筛选均生效，日期 2026-06-01 得 `共 2 条`，清空回 `共 29 条`；默认左侧部门树可见且可收展；表底有总条数和每页条数；操作列文字按钮「编辑」清楚可见 | `light-10-account-overview.png`、`light-11-account-empty-dept.png`、`light-12-account-created-in-empty-dept.png`、`light-13-account-after-reload.png`、`light-14-account-filter-enabled.png`、`light-15-account-filter-disabled-empty.png`、`light-16-account-filter-role.png`、`light-17-account-filter-cleared.png`、`light-18-account-filter-date.png`、`light-19-account-filter-cleared-after-date.png`；深色 `dark-02-account.png` |
| 4. 改列表默认每页条数并保存 | 通过 | 参数页把「列表默认每页条数」改为 10 并保存；到账号/字典/回收站列表看底栏；刷新后再看 | 保存后账号、字典、回收站 footer 均变为 `每页条数：10`；账号列表刷新后仍保持 10；参数本身刷新后仍是新值 | `light-20-settings-before.png`、`light-21-settings-saved-page-size-10.png`、`light-22-account-page-size-10.png`、`light-23-account-page-size-10-after-reload.png` |
| 5. 删除进回收站、按类型找、恢复、彻底删除 | 通过（附间歇故障事实/风险） | 删除字典项/部门；回收站切「字典」类型分别找选项组和选项；执行「恢复到原位置」；再执行「彻底删除」并检查确认框；随后对同一路径做多轮新增→删除→刷新复核 | 删除、统一「字典」类型查找（覆盖选项组 `PT1130回收选项组` 和选项 `PT1130状态`）、恢复到原位置、彻底删除红色确认链路最终均走通；恢复后行消失且部门树重现，彻底删除确认按钮为红色危险样式、无验证器/OTP 输入。**但事实必须保留：首次删除字典项曾真实出现一次 MSW service worker 生命周期/竞态导致的 vite 空 404、全局故障弹窗和删除未生效，刷新后该项回来；后续同一浏览器会话自然复测删除 3/3 成功，且删除路由本身存在，不是删除路由稳定缺失。** | 首次故障：`light-26-dict-item-delete-confirm-click-issue.png`、`light-27-fault-copy-clicked.png`、`light-29-dict-after-delete-reload.png`；后续成功/回收站：`light-45-dict-item-delete-retry.png`、`light-46-recycle-with-item.png`、`light-47-recycle-dict-filter-item.png`；部门删除/恢复/彻底删除：`light-36-recycle-dept-delete-confirm.png`、`light-37-recycle-dept-deleted.png`、`light-38-recycle-with-dept.png`、`light-40-restore-confirm.png`、`light-41-after-restore.png`、`light-42-dept-tree-after-restore.png`、`light-43-purge-red-confirm.png`、`light-44-after-purge.png`；复测：`followup-delete-corrected0-after-delete.png`、`followup-delete-corrected0-after-reload.png`、`followup-delete-corrected1-after-delete.png`、`followup-delete-corrected1-after-reload.png`、`followup-delete-corrected2-after-delete.png`、`followup-delete-corrected2-after-reload.png` |
| 6. 故障弹窗白话、下一步、查询编号 | 通过 | 用 `?mock_fault=1` 触发故障；查看全局弹窗文案、查询编号、复制按钮与下一步；复制查询编号；对照静态/单测规则 | 弹窗为「系统出了点问题，请稍后再试。」；观察到查询编号 `272B33`（6 位大写字母数字）；有「复制查询编号」按钮和「把查询编号告诉客服即可」指引；机器证据确认字符集排除 `0/1/I/L/O`，复制文本句式为「查询编号：272B33。把查询编号告诉客服即可。」，UI 不露英文错误码 | `light-27-fault-copy-clicked.png`、`light-48-workbench-fault.png`；参数页补充 `followup-params-mockfault-error.png`；深色 `dark-04-params-fault.png` |
| 7. 壳子默认左侧菜单 + 顶栏 | 通过 | 跨工作台、账号、回收站、参数页查看默认壳层；查是否必须切换布局才能使用 | 默认即左侧菜单+顶栏，跨页一致；未观察到必须切换三种布局或依赖布局切换器才能用的情况 | `light-01-workbench.png`、`light-10-account-overview.png`、`dark-02-account.png`、`dark-03-recycle.png` |
| 8. 文件页分段上传 | 本单不测 | 不操作 | 正式稿第 8 条属于后 10 项文件页范围；本单任务书明确不测、不做；不因没有文件页扣分 | 无 |

### 2.2 完整度可验收项（单独对照）

| 项 | 判定 | 操作步骤 | 实际结果 | 截图文件名 |
| --- | --- | --- | --- | --- |
| 壳和内容区必须是成品 | 通过 | 在 1280×800 下查看工作台、账号、回收站、参数关键页；切深色复核 | 左侧菜单能看出当前页，内容区有标题、主按钮、筛选/表格/底栏或真实设置表单；工作台下半屏不是空白；深色关键页可读，无刺眼白底 | `light-01-workbench.png`、`light-10-account-overview.png`、`dark-01-workbench.png`、`dark-02-account.png`、`dark-03-recycle.png`、`dark-04-params-fault.png` |
| 账号页筛选外露且能清空 | 通过 | 在账号页查看筛选行，依次使用状态、搜索/角色/部门/日期筛选，再点清空 | 状态分段、搜索、角色、部门树、最近进入日期、岗位、刷新、清空筛选均外露；筛选后能通过「清空筛选条件」回到未筛选列表（示例回 `共 29 条`） | `light-10-account-overview.png`、`light-14-account-filter-enabled.png`、`light-15-account-filter-disabled-empty.png`、`light-16-account-filter-role.png`、`light-17-account-filter-cleared.png`、`light-18-account-filter-date.png`、`light-19-account-filter-cleared-after-date.png` |
| 账号表 8 列不变 | 通过 | 查看账号表头和列内容，核对是否合并姓名/登录名、是否加入手机/邮箱、是否用创建时间替代最近进入时间 | 8 列齐全：姓名、登录名、所属部门与岗位、分配角色、双因素状态、最近进入时间、状态、操作；姓名与登录名仍分列；未见手机/邮箱列；最近进入时间未被创建时间替换 | `light-10-account-overview.png`、`light-13-account-after-reload.png` |
| 操作列文字按钮宽度够用 | 通过 | 查看账号操作列并点/悬停「编辑」入口 | 操作列可见文字按钮「编辑」，不是只剩三点菜单、破折号或窄图标；编辑抽屉可打开的事实另有表单截图佐证 | `light-10-account-overview.png`、`light-54-account-edit-sheet.png` |
| 岗位/账号/字典项/回收站底栏有「共 N 条」+ 每页条数 | 通过 | 分别查看岗位、账号、字典项、回收站列表底栏；改默认条数后再看账号列表 | 岗位底栏新建前见 `共 6 条`、新建后见 `共 7 条`；账号清空筛选后见 `共 29 条`；`用户状态` 字典项由 `共 3 条` 变 `共 4 条`；回收站删除部门后见 `共 2 条`；这些列表均带每页条数控件，参数改为 10 后账号底栏显示 `每页条数：10` | 岗位 `light-05-position-before-create.png`、`light-06-position-created.png`；账号 `light-17-account-filter-cleared.png`、`light-22-account-page-size-10.png`；字典 `light-08-dict-user-status.png`、`light-09-dict-user-status-item-created.png`、`light-25-dict-items-bottom.png`；回收站 `light-30-recycle-initial.png`、`light-38-recycle-with-dept.png` |
| 部门树可不分页 | 通过 | 查看部门管理/账号左树的树形结构和账号页默认布局 | 部门以树展示，未因「不分页」造成列表底栏缺项；账号页 1280 默认能看到左侧部门树且可收展 | `light-03-dept-filter-disabled.png`、`light-10-account-overview.png`、`light-42-dept-tree-after-restore.png` |

### 2.3 #141 六个必改回归项

| 回归项 | 判定 | 操作步骤 | 实际结果 | 截图文件名 |
| --- | --- | --- | --- | --- |
| 1. 账号状态筛接「用户状态」字典且新建项可选到 | **不通过** | 先确认 `用户状态` 字典中已有新建项 `PT1130状态`；再打开账号管理，检查 `[aria-label="账号状态"]` 筛选控件可选项 | 正确口径是「账号列表状态筛选控件接用户状态字典，新建字典项应可在筛选控件选到」，不是要求账号表单必须有状态字段。当前状态列能用字典文案，mock 查询也能接受字典存储值；但可见筛选控件只有硬编码「全部/已启用/已停用」，页面中 `PT1130状态` 计数为 0，无法选到。`light-53/54` 只证明账号表单无状态字段这一事实，不作为本项扣分依据 | `followup-reg1-account-status-filter.png`；字典项存在见 `light-09-dict-user-status-item-created.png`；表单事实仅参考 `light-53-account-create-dialog.png`、`light-54-account-edit-sheet.png` |
| 2. 部门人数与有成员/子部门删除保护 | 通过 | 在有成员的部门上点删除；再检查含子部门的父部门删除入口；结合机器测试核对部门人数/保护逻辑 | 有成员部门弹出保护说明「里面还有 1 个人。先把人调到别的部门，再来删除。」并有「知道了/去看这 1 个人」；有子部门的父部门删除菜单项禁用；机器证据含部门人数随成员变化、有成员删除返回 `DEPT_NOT_EMPTY`、有子部门禁用删除的测试 | `light-32-dept-delete-member-protection.png`、`light-33-dept-delete-disabled-with-child.png`、`light-34-parent-more-menu.png` |
| 3. 未登记错误码不露出英文码 | 通过（覆盖范围如实限定） | 触发 `mock_fault` 故障并查看 UI；核对 `errorMessages`、全局故障弹窗、查询编号相关源码和定向单测 | 观察到的故障/空 404 路径均渲染中文大白话+查询编号，未把英文错误码露到 UI；单测证明未登记码兜底为纯中文，故障弹窗不出现 HTTP、路径、堆栈、英文码，复制文本正确。该通过只覆盖本轮观察到的故障路径和静态/单测证据，不能夸大为证明所有未来页面路径 | `light-27-fault-copy-clicked.png`、`light-48-workbench-fault.png`、`followup-params-mockfault-error.png` |
| 4. 写边界不放行 `POST /auth/login` 与 `POST /auth/captcha/verify` | 通过（机器/静态证据） | 检查 `_batch1aWriteBoundary` 白名单与顺序；运行定向 `batch1a-persistence` 测试 | `POST /auth/login` 与 `POST /auth/captcha/verify` 不在 legacy 写白名单；定向 MSW 测试断言二者均抛 `ApiError code=4030` 且 message 含「暂未开放」；`/auth/dev-login` 与 `/auth/logout` 仍放行。未做真实登录链，本项不是浏览器真实登录证据 | 无直接界面截图；一键进入环境仅见 `light-01-workbench.png`（不作写边界证据） |
| 5. 工作台失败态与原位重试，不用失败时的 0 人 | 通过 | 打开 `/?mock_fault=1`；观察账号/在线卡片；关闭/处理故障后点卡内「重试」 | 账号相关两卡显示「账号汇总没能加载出来」和卡内「重试」，不显示误导性的 `0 人`；插件数/服务状态卡不受同一失败影响；重试后原位置恢复 27 人/4 人 | `light-48-workbench-fault.png`、`light-49-workbench-after-retry.png` |
| 6. 参数空态有重新加载、校验按项判断、显式空列表可点到、`mock_fault` 原位重试 | 通过（mock 验收控制辅助验证） | 按 mock 明示验收控制把 `sandadmin.mock.v1.params` 设为 `[]` 后刷新参数页并点「重新加载」；在正常表单分别清空文本项/数字项看逐项校验；打开 `/system/params?mock_fault=1` 并重试；复核后恢复原 localStorage | 显式空列表在真实 Chromium 中进入空态，出现「还没有可配置的普通参数」和可点「重新加载」，点击后真实发出 `GET /api/admin/v1/params` 且返回空列表 envelope；逐项校验只提示被改坏的一项；`mock_fault=1` 下首载失败留在原位，但浏览器中全局故障弹窗会叠在页内错误区上，需先关闭弹窗再点页内「重试」，随后确在原 URL 原位恢复表单。显式空列表不是普通用户路径，而是候选 mock 明确写的 `sandadmin.mock.v1.params=[]` 验收控制；复核后原值已逐字节恢复 | `followup-params-empty.png`、`followup-params-empty-after-reload-click.png`、`followup-params-validation-text.png`、`followup-params-validation-number.png`、`followup-params-mockfault-error.png`、`followup-params-mockfault-retried.png`、`followup-params-restored.png`；早前故障/恢复 `light-50-params-fault.png`、`light-51-params-after-retry.png`、正常表单 `light-52-params-normal.png` |

## 3. 机器检查与 CI 事实（辅助证据）

| 检查 | 结果 | 说明 |
| --- | --- | --- |
| `pnpm typecheck`（`worktree/web`） | 退出码 0 | `tsc --noEmit` 无错误输出 |
| `pnpm lint`（`worktree/web`） | 退出码 0 | `eslint .` 无诊断输出 |
| `pnpm test`（`worktree/web`） | 退出码 0 | Test Files 129/129 passed；Tests 585 passed、2 skipped、0 failed |
| 回归定向 Vitest | 退出码 0 | `batch1a-persistence`、`errorMessages`、`WorkbenchPage`、`SystemParamsPage` 共 41/41 passed |
| 系统故障定向 Vitest | 退出码 0 | `SystemErrorHost`、`SystemErrorNotice` 共 10/10 passed |
| `php tests/http-error-data-test.php` | 退出码 0 | 11 条 `[PASS]`，`ALL HTTP-ERROR-DATA ASSERTIONS PASSED` |
| `pnpm build` | 未运行 | 任务边界禁止本单 build/出包 |

### `dependency-audit` 当前状态

- 当前 head `7d8b0d14fd4cfdcb4955675d20b22fdf430cb9b2` 上 `dependency-audit` 仍失败；失败发生在 release pipeline self-check 的 web `tsc --noEmit`。
- 精确错误为 3 条 `TS2339: Property 'enableMocks' does not exist on type 'AppEnv'`（`src/layouts/AnnouncementPopup.tsx` 2 处、`src/lib/adminClient.ts` 1 处）以及 `ELIFECYCLE Command failed with exit code 2`。
- 与 #141 头/base `a285fd839df7a95d7a03c63c451cfab23fd656a6` 的同类日志做规范化 diff：无差异。按用户口径，这属继承基线，不作为本单新引入缺陷，也不为此改代码；但它仍是当前 PR 上存在的一条 CI 红灯事实。
- 机器检查数字只作辅助，不能替代浏览器证据或技术总监判定。

## 4. 截图索引（完整目录 80 张）

以下按主题列关键证据；完整 PNG 均在 `evidence/screenshots/`。

| 主题 | 关键截图文件名 |
| --- | --- |
| 工作台浅色/深色 | `light-01-workbench.png`、`dark-01-workbench.png` |
| 账号管理：左树、筛选行、底栏、深色 | `light-10-account-overview.png`、`light-14-account-filter-enabled.png`、`light-15-account-filter-disabled-empty.png`、`light-16-account-filter-role.png`、`light-17-account-filter-cleared.png`、`light-18-account-filter-date.png`、`light-19-account-filter-cleared-after-date.png`、`light-22-account-page-size-10.png`、`light-23-account-page-size-10-after-reload.png`、`dark-02-account.png` |
| 空部门新建账号与刷新 | `light-11-account-empty-dept.png`、`light-12-account-created-in-empty-dept.png`、`light-13-account-after-reload.png` |
| 岗位底栏/新建 | `light-05-position-before-create.png`、`light-06-position-created.png`、`followup-position-after-reload.png` |
| 字典项列表、底栏、新建项 | `light-07-dict-initial.png`、`light-08-dict-user-status.png`、`light-09-dict-user-status-item-created.png`、`followup-dict-after-reload.png`、`light-25-dict-items-bottom.png` |
| 参数保存后列表条数变化 | `light-20-settings-before.png`、`light-21-settings-saved-page-size-10.png`、`light-22-account-page-size-10.png`、`light-23-account-page-size-10-after-reload.png` |
| 部门状态筛选与树恢复 | `light-03-dept-filter-disabled.png`、`light-04-dept-after-reload.png`、`light-42-dept-tree-after-restore.png` |
| 回收站按类型查找 | `light-30-recycle-initial.png`、`light-31-recycle-filter-dict.png`、`light-38-recycle-with-dept.png`、`light-39-recycle-groundtruth.png`、`light-46-recycle-with-item.png`、`light-47-recycle-dict-filter-item.png`、`dark-03-recycle.png` |
| 恢复/彻底删除确认 | `light-40-restore-confirm.png`、`light-41-after-restore.png`、`light-43-purge-red-confirm.png`、`light-44-after-purge.png` |
| 首次删除间歇故障与后续成功 | `light-26-dict-item-delete-confirm-click-issue.png`、`light-27-fault-copy-clicked.png`、`light-29-dict-after-delete-reload.png`、`light-45-dict-item-delete-retry.png`、`light-46-recycle-with-item.png`、`followup-delete-corrected0-after-delete.png`、`followup-delete-corrected0-after-reload.png`、`followup-delete-corrected1-after-delete.png`、`followup-delete-corrected1-after-reload.png`、`followup-delete-corrected2-after-delete.png`、`followup-delete-corrected2-after-reload.png` |
| 故障弹窗与查询编号 | `light-27-fault-copy-clicked.png`、`light-48-workbench-fault.png`、`dark-04-params-fault.png`、`followup-params-mockfault-error.png` |
| 工作台失败态/重试恢复 | `light-48-workbench-fault.png`、`light-49-workbench-after-retry.png` |
| 参数空态、逐项校验、mock_fault 重试 | `followup-params-normal.png`、`followup-params-empty.png`、`followup-params-empty-after-reload-click.png`、`followup-params-validation-text.png`、`followup-params-validation-number.png`、`followup-params-mockfault-error.png`、`followup-params-mockfault-retried.png`、`followup-params-restored.png` |
| 账号表单事实（仅事实参考） | `light-53-account-create-dialog.png`、`light-54-account-edit-sheet.png` |

## 5. 简短结论（事实，不作整单判定）

- 短清单第 1–4、6、7 条本轮记录为通过；第 5 条记录为「通过（附间歇故障事实/风险）」；第 8 条文件页按任务边界「本单不测」。
- #141 六项回归中，记录到 **1 项回归不通过**：账号列表状态筛选控件未接「用户状态」字典，新建项 `PT1130状态` 在筛选控件中不可选。
- 其余回归项按现有证据记录为通过或带限定语通过：回归 3 的覆盖限于观察到的故障路径+静态/单测；回归 4 只有机器/静态证据，未做真实登录链；回归 6 的显式空列表依赖 mock 明示验收控制，且 `mock_fault` 下需先关闭全局故障弹窗再点页内重试。
- 另有 **2 个需技术总监注意的事实/风险**：
  1. 非生产 MSW service worker 生命周期/竞态曾真实造成一次 vite 空 404、故障弹窗和删除未生效；后续同一删除链路自然复测 3/3 成功，证据不支持「删除路由稳定缺失」，但该间歇可靠性风险不能隐去。
  2. `dependency-audit` 当前仍红，错误与 #141 头 `a285fd83` 规范化 diff 无差异，按口径属继承基线而非本单新引入缺陷；是否影响交付门槛由技术总监判定。
- 深色关键页（`dark-01`～`dark-04`）均可读，未见刺眼白底；壳层默认左侧菜单+顶栏，未见必须切换布局才能使用。

## 6. 未测 / 限制

1. 真实登录链未做；写边界回归只覆盖 MSW/静态/单测证据，未对真实后端发送登录或验证码请求。
2. 第 8 条文件页分段上传本单不测，不因没有文件页扣分。
3. 非 1280×800 尺寸、移动布局未测。
4. console 未做穷尽统计；MSW request/response 日志噪声大，本轮只记录已发现的关键事件。
5. MSW service worker 自然终止的瞬间根因无法直接观察；分类依据是 console 时间线、MSW 源码机制、受控关闭 worker 后的同形 404 复现。
6. Vitest/jsdom/MSW 不是真实后端、真实浏览器或真实登录链；机器检查数字只是辅助证据。
7. 未执行 build，未本地复跑 release 剔除链；`dependency-audit` 结论来自 GitHub Actions 只读日志与静态核对。

## 7. 收尾核对

- 本文件只写入任务目录 `RESULT.md`；未修改 worktree/源码。
- 汇总依据的报告均记录结束时 worktree clean、HEAD 仍为 `7d8b0d14fd4cfdcb4955675d20b22fdf430cb9b2`。
- 未提交、未推送、未合并、未发布、未 build。
