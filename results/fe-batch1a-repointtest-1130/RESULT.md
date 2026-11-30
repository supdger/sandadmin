# sandadmin PR #141 返工头复测结果（fe-batch1a-repointtest-1130）

日期：2026-11-30  
性质：只点、只记录、只截图；未改代码、未提交、未推送、未改 PR 分支、未合并、未发布、未出生产包。  
本文只陈述事实与逐项结果，**不宣布整单验收通过**；请技术总监核证据后判定。

## 一、范围与环境核对

| 项 | 实测 |
| --- | --- |
| 远程 PR 分支 | `feat/fe-batch1a-1129` = `a285fd839df7a95d7a03c63c451cfab23fd656a6` |
| 远程 base | `main` = `b012dad91fed413b9e0fa6bc0b95dbd636820704` |
| 本地工作树 | 本任务独立 clone：`repo/`；HEAD = `a285fd839df7a95d7a03c63c451cfab23fd656a6` |
| 工作树状态 | 开工、结束 `git status --short` 均为空 |
| 产品清单 | `product-checklist.md`，18444 字节，SHA-256 `e197b1ff47120310ab779ba1b4528e33b7648f18a682b5f8b0d27392e43c324e` |
| 前端依赖安装 | `pnpm install --frozen-lockfile` 成功 |
| 静态检查补充 | `cd repo/web && pnpm typecheck` 退出码 0；证据 `evidence/91-typecheck.out` |
| 实际测试地址 | `http://localhost:5174/` |

**端口偏差事实**：`localhost:5173` 被禁止复用的旧工作树 `fe-batch1a-complete-pointtest-1130/worktree/web` 的 Vite 进程占用（PID 96021）。本轮未进入、未复用、未停止该进程。正确仓库的 Vite 因 5173 被占自动监听 5174（PID 5808，进程路径属于本任务 `repo/web`）。独立核查确认全量网络摘录中的正式请求均为 5174，无 5173 请求；该偏差不影响证据指向正确工作树。

## 二、六个必改项点测表

| 项 | 结果 | 操作步骤 | 实际结果 | 关键截图 / 证据 |
| --- | --- | --- | --- | --- |
| 1. 数据字典接到账号管理状态筛选 | 通过 | 在 `/data/dict` 的「用户状态」新建 `RT1130状态`，再编辑为 `RT1130状态改`；刷新确认仍在；进入 `/system/user` 打开状态筛选并选择该项；整页刷新。 | 新字典项出现在账号状态筛选中，可选中；刷新后筛选框仍显示 `RT1130状态改`，URL 为 `/system/user?status=opt_101`。因没有账号使用该新存储值，列表为空；这是数据结果，不影响“能选到、刷新仍在”。 | `02-dict-user-status-created.png`；`03-dict-user-status-edited.png`；`04-dict-user-status-after-reload.png`；`05-user-status-dropdown-open.png`；`06-user-status-selected.png`；`07-user-status-selected-after-reload.png`；`evidence/07-user-status-after-reload.json` |
| 2. 部门人数与删除保护 | 通过 | 新建空部门 `RT1130部门` 并编辑为 `RT1130部门改`；在其中新建普通账号；回部门页看人数；尝试删除有成员部门；点人数进入账号筛选；另建父/子部门并观察父部门删除入口；查看回收站。 | 人数从 0 立即变 1。有成员时删除被中文弹窗拦住，未进回收站；点人数跳到该部门精确筛选，接口 `total:1`，页面只列 `RT1130账号`。有子部门时删除菜单禁用并提示先处理下级部门，父部门未进回收站。 | `14-dept-count-zero-before-user.png`；`16-dept-count-one.png`；`17-dept-delete-blocked-member.png`；`18-user-filtered-by-dept.png`；`19-user-filtered-after-reload.png`；`20-dept-child-created.png`；`21-dept-delete-blocked-child-menu.png`；`25-recycle-with-test-items.png`；`evidence/18-users-filtered-by-dept-response.json` |
| 3. 未登记错误码纯中文、系统故障走 6 位编号 | 通过（附限制） | ① 在隐藏路由 `/system/role` 尝试新建 `RT1130边界角色`，触发写边界；同浏览器上下文直连 `POST /api/admin/v1/roles`；② 打开 `/?mock_fault=1` 看系统故障弹窗并复制查询编号。 | 角色写操作返回 HTTP 403、未登记码 `BATCH_WRITE_UNAVAILABLE`，UI toast 只显示纯中文 `当前版本暂未开放这个操作，请等高危核验接口就绪后再试`，页面未露出英文码。系统故障弹窗为中文白话，编号 `RZWENF` 为 6 位，剪贴板精确为 `查询编号：RZWENF。把查询编号告诉客服即可。` | `75-unregistered-code-role-write-blocked.png`；`60-workbench-fault-modal.png`；`61-workbench-fault-copy.png`；`evidence/75-unregistered-code-role-write-blocked.txt`；`evidence/75-unregistered-code-admin-post.json`；`evidence/61-workbench-fault-copy.json` |
| 4. 写边界不放行日常登录提交 | 通过 | 在 `/login` 用错误口令提交普通登录；在页面上下文实际发 `POST /api/auth/login` 与 `POST /api/auth/captcha/verify`；再用 `/login?dev=1` 一键进入；从头像菜单退出。 | 普通登录未进入后台。两个 POST 均为 HTTP 200 信封但业务 `code:4030`、`data:null`、无 token，中文提示未成功；`/login?dev=1` 可进入工作台，退出后回 `/login`。 | `70-login-plain-submit-blocked.png`；`72-dev-login-success.png`；`73-logout-menu.png`；`74-logout-back-login.png`；`evidence/71-write-boundary-auth-posts.json` |
| 5. 工作台失败态 | 通过 | 打开 `/?mock_fault=1`，等待账号汇总请求失败并关闭系统故障弹窗；查看卡片区和提醒区；点「重试」。 | 「在用账号数」卡原位显示 `账号汇总没能加载出来` 和「重试」，没有误导性 `0 人`；提醒区也原位显示白话说明和「重试」。重试后第三次请求放行，卡片恢复数字。 | `62-workbench-fault-state.png`；`63-workbench-fault-retry-recovered.png`；`evidence/62-workbench-fault-state.txt` |
| 6. 参数页空态、校验、fault 恢复、安全策略不可保存 | 通过 | 清空「系统显示名称」观察校验；改回 `RT1130演示后台` 保存并刷新；直接 PUT 安全键；打开 `/system/params?mock_fault=1` 后点原位「重试」；写入显式空列表后刷新并点「重新加载」。 | 只有当前清空项出现 `这一项需要填写`，未串到其他文本项；普通参数保存后刷新仍在。安全键 PUT 返回 422/`VALIDATION_FAILED`，未保存。fault 页先原位失败，点重试后 URL 不变仍为 `/system/params?mock_fault=1` 并恢复。显式空列表出现空态和「重新加载」。 | `31-params-single-validation.png`；`32-params-after-save-reload.png`；`50-params-fault-modal.png`；`51-params-fault-state.png`；`52-params-fault-retry-recovered.png`；`53-params-empty-state.png`；`54-params-empty-after-reload-click.png`；`evidence/31-params-validation.json`；`evidence/33-params-security-write-attempt.json`；`evidence/52-params-fault-retry.json` |

## 三、人工验收第 1、2、3、4、7、8 条

| 条 | 结果 | 实际结果 | 关键截图 / 证据 |
| --- | --- | --- | --- |
| 1. 工作台是企业 IT 系统工作台，无开通/停用律所服务 | 通过 | 浅色首页标题为「系统工作台」，副标题为管理本单位账号、插件与系统运行状态；页面文本未出现「律所」，未见开通或停用律所服务入口。 | `01-workbench-light.png`；`evidence/01-workbench-light.txt` |
| 2. 新建部门、岗位、字典，保存后刷新还在 | 通过 | 部门 `RT1130部门`→`RT1130部门改`、岗位 `RT1130岗位`→`RT1130岗位改`、字典 `RT1130状态`→`RT1130状态改`；新建和编辑后整页刷新均仍在。 | `04-dict-user-status-after-reload.png`；`10-post-after-reload.png`；`13-dept-after-reload.png`；`evidence/21-storage-after-org-flow.json` |
| 3. 空部门新建普通账号，刷新还在，按部门能筛到 | 通过 | 在人数 0 的 `RT1130部门改` 新建 `RT1130账号`；点人数后账号页只列该账号；整页刷新后仍按部门筛选并显示该账号。 | `16-dept-count-one.png`；`18-user-filtered-by-dept.png`；`19-user-filtered-after-reload.png`；`evidence/18-users-filtered-by-dept-response.json` |
| 4. 回收站可见、恢复一条、彻底删除一条且只红色确认无验证器 | 通过 | 删除测试字典/部门后回收站可见；`RT1130恢复部门` 恢复后回部门列表且刷新仍在；对 `RT1130状态改` 彻底删除只出现红色危险确认，无验证器/验证码/动态口令，确认后消失。 | `25-recycle-with-test-items.png`；`26-recycle-restore-confirm.png`；`27-dept-restored.png`；`28-recycle-purge-red-confirm.png`；`29-recycle-after-purge.png` |
| 7. 故障有白话说明、下一步、查询编号和复制内容，无英文错误码 | 通过 | 故障弹窗文案为中文白话，有「复制查询编号」；编号 `RZWENF`；复制内容精确为 `查询编号：RZWENF。把查询编号告诉客服即可。`；未露出英文错误码。 | `60-workbench-fault-modal.png`；`61-workbench-fault-copy.png`；`evidence/61-workbench-fault-copy.json` |
| 8. 组件按 Semi Design 2.104.0 官方用法，结构文案流程以产品方案为准 | 通过（限本次核查层级） | 静态证据：Semi 相关依赖均为 `2.104.0`，React 为 `19.1.10`；`main.tsx` 引入 `react19-adapter`；`App.tsx` 使用 `ConfigProvider locale={zh_CN}`；`pnpm typecheck` 退出码 0。本轮页面观察未发现结构/文案/流程被官方示例擅改的明显冲突。未逐组件对照官方文档做完整源码审计。 | `evidence/90-semi-static-check.txt`；`evidence/91-typecheck.out` |

第 5、6 条依赖第二节，按本单范围未测，也未作为失败依据。

## 四、指定回归

| 项 | 结果 | 证据 |
| --- | --- | --- |
| 部门 / 岗位 / 字典新建、编辑、刷新仍在 | 通过 | `04-dict-user-status-after-reload.png`；`10-post-after-reload.png`；`13-dept-after-reload.png` |
| 普通账号新建、编辑、刷新仍在 | 通过 | `76-account-edit-before.png`；`77-account-edit-after-refresh.png`；`evidence/76-account-edit-refresh.txt`；`supplement-account-edit.md` |
| 回收站恢复与单条彻底删除 | 通过 | `26-recycle-restore-confirm.png`；`27-dept-restored.png`；`28-recycle-purge-red-confirm.png`；`29-recycle-after-purge.png` |
| 普通参数保存后刷新仍在 | 通过 | `32-params-after-save-reload.png`；`evidence/32-params-after-save-reload.json` |
| 浅色关键页可读 | 通过 | `40-light-workbench.png`；`41-light-users.png`；`42-light-depts.png`；`43-light-params.png` |
| 深色关键页可读 | 通过 | `44-dark-workbench.png`；`45-dark-users.png`；`46-dark-depts.png`；`47-dark-params.png` |

## 五、独立核查结论摘要

独立验收子代理未参与复测执行，已核对环境、截图、文本/JSON 证据、全量网络摘录和部分源码机制：

- 远程 / 本地 SHA、清单哈希、5174 进程归属均一致；正式网络证据未指向 5173。
- 关键 JSON 的 `request_id` 与全量网络摘录能交叉咬合，未发现张冠李戴。
- 初查认为必改 3 的动态未登记码证据不足；随后补充的 `/system/role` 写边界证据真实触发未登记码 `BATCH_WRITE_UNAVAILABLE`，用户界面只显示纯中文，必改 3 改判为“证据支持逐项声明”。
- 普通账号编辑刷新回归补测成立。
- typecheck 补证属实，退出码 0。
- 未宣布整单验收通过。

详见：`verification-report.md`、`verification-addendum.md`。

## 六、仍需技术总监注意的事实 / 限制

1. **端口偏差**：正式证据来自 5174 的正确仓库进程；5173 由禁止复用旧工作树占用。独立核查认为不影响本次证据有效性，但这是环境事实。
2. **未登记码证明范围有限**：动态证据覆盖真实未登记码 `BATCH_WRITE_UNAVAILABLE` 在角色新建写边界路径上的用户可见表现；它不是“任意未登记码、任意入口”的通用证明。用户所见中文来自后端返回 message；前端“无中文 message 时的兜底函数”本身未被动态触发。
3. **mock 边界**：本轮是浏览器 demo/mock 证据，不证明真实后端行为。
4. **删除保护交互不完全一致**：有成员时是中文拦截弹窗；有子部门时是删除菜单禁用加提示。两者均能阻止删除，本处只记录事实。
5. **新字典状态筛选为空**：新建字典项可被选且刷新仍在，但因没有账号使用该新存储值，筛选结果为空；本单要求未包含把新字典值映射到既有账号状态。
6. **安全策略证明范围**：验证了一条安全键 PUT 被 422 拒绝且页面提示安全设置不开放，未覆盖完整安全策略矩阵。
7. **人工 8 核查层级**：版本、adapter、中文 ConfigProvider、typecheck 与本轮页面观察均正常；未逐组件做官方文档级完整源码审计。
8. **dependency-audit**：按任务书属已知基线，本轮未作为结论依据，也未为此改代码。

## 七、简短结论（事实，不是验收判定）

在本轮覆盖路径内，6 个必改项均逐项记录为通过，原先已通过的第一节主路径回归未见改坏；人工验收第 1、2、3、4、7、8 条均有对应证据。上述结论受第六节限制约束。是否认定 PR #141 复测通过，请技术总监核 `screens/`、`evidence/`、`tester-report.md`、`verification-report.md`、`verification-addendum.md` 后决定。

## 八、产物索引

- 本结果：`RESULT.md`
- 逐项复测原始报告：`tester-report.md`
- 独立核查：`verification-report.md`、`verification-addendum.md`
- 补测：`supplement-unregistered-code.md`、`supplement-account-edit.md`、`supplement-typecheck.md`
- 截图：`screens/`（66 张；含入口探查图，正式索引见 `tester-report.md`）
- 文本 / JSON / 网络证据：`evidence/`（58 个文件）
- 环境搭建：`setup-report.md`、`pnpm-install.log`、`dev-server-retest.log`
