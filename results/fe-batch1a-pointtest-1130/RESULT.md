# RESULT — sandadmin PR #141 第一批前端页面点测

## 结论

**不通过；证据可以交技术总监核。**

本轮不是全绿：主流程里工作台、岗位、账号普通路径、回收站、参数保存、故障弹窗、浅色/深色都有真实浏览器证据，但当前 head 仍有两个阻止本批切片的问题：

1. **数据字典未满足“新建字典项后，相关下拉能选到”**。在系统自带「用户状态」字典新增「点测状态项」后，账号管理的状态筛选仍只有「已启用 / 已停用」；只读扫描也未发现本批其他页面消费字典 API。对应第一节一-4判 **不通过**。
2. **部门—账号联动人数错误，导致有成员部门可被删除**。在空部门新建成员后，部门行人数仍为 0；删除预检未拦截，确认后该有成员部门被删除进回收站。对应第一节一-2判 **部分通过**。

另：参数配置普通保存和安全边界通过，但参数空态、参数页专属失败态没有形成真实界面证据，第一节一-5判 **部分通过**。

逐条操作、结果和截图对照见 `POINTTEST.md`。

## 验收行统计

统计口径：只含清单第一节 1–8 项，以及「四、本批人工验收」第 1、2、3、4、7、8 条，共 14 行。人工验收第 5、6 条按任务约定留给 1b，未测且不纳入失败判定。

| 结果 | 行数 | 条目 |
| --- | ---: | --- |
| 通过 | 11 | 一-1、一-3、一-6、一-7、一-8；人工 1、2、3、4、7、8 |
| 部分通过 | 2 | 一-2、一-5 |
| 不通过 | 1 | 一-4 |

## 固定环境

- 远程分支 `feat/fe-batch1a-1129`：`83ba2276b67d7b3ca1ad100f5b8f605f3ef22e7d`
- 远程 PR `refs/pull/141/head`：`83ba2276b67d7b3ca1ad100f5b8f605f3ef22e7d`
- 本地独立 worktree：`/Users/supdger/agent-work/assistant/fe-batch1a-pointtest-1130/worktree`
- 本地 HEAD：`83ba2276b67d7b3ca1ad100f5b8f605f3ef22e7d`
- 点测 URL：`http://127.0.0.1:5173/login?dev=1`；故障入口：`/system/user?mock_fault=1`
- 浏览器：Playwright 1.65.0 自带 Chromium，headless，主视口 1280×800
- Node：`v26.13.0`；pnpm：`12.16.1`
- 数据：非生产 MSW mock / dev-login；mock 写操作持久化在浏览器 localStorage
- 清单核验：`1x-第一批可先做页面-1129.md` 为 18444 字节，SHA-256 `e197b1ff47120310ab779ba1b4528e33b7648f18a682b5f8b0d27392e43c324e`
- `pnpm typecheck`：退出码 0（`typecheck.out`）
- Semi 依赖：`@douyinfe/semi-ui`、`semi-icons`、`semi-illustrations`、`semi-vite-plugin` 均为 `2.104.0`；入口含 `react19-adapter` 与 `ConfigProvider locale={zh_CN}`（`dependency-check.out`）

## 证据统计

- 主流程：`run-pointtest-main.out` / `pointtest-main-log.json`，30/30 pass。注意：这只代表主脚本当时断言，不能覆盖后续补充点测发现的失败。
- 受控空态：`run-empty-states.out` / `pointtest-empty-log.json`，3/3 pass。空态是通过受控空 mock localStorage 种子取得，已如实标注，不伪装成纯手工点击。
- 字典/工作台补测：`run-pointtest-gapcheck.out` / `pointtest-gapcheck-log.json`，2 pass、1 fail；失败项为 `dict-related-dropdown-user-status`。
- 部门—账号联动补测：`run-pointtest-deptuser-check.out` / `pointtest-deptuser-log.json`，3 fail。
- 回收站空态：`run-recycle-empty.out`，pass。
- 截图：`screens/` 共 37 张有效 PNG。

## 阻止问题明细

### F1：数据字典未接到本批相关下拉（一-4，不通过）

- 操作：在「用户状态」字典新增「点测状态项」，再打开账号管理的状态筛选。
- 实际：字典页可见新增项，但账号状态筛选仍只有「已启用 / 已停用」。
- 输出：`run-pointtest-gapcheck.out` 中 `[fail] dict-related-dropdown-user-status`。
- 截图：`screens/32-dict-user-state-item-created.png`、`screens/33-user-status-dropdown-after-dict-item.png`。
- 旁证：`worktree/web/src/pages/org/users/UsersPage.tsx` 状态筛选硬编码 `enabled/disabled`；`worktree/web/src/mocks/handlers/data.ts` 有「用户状态」字典组。
- 判定说明：即使「用户状态」字典与账号状态被认为不是同一业务语义，本批也没有其他已接线的相关下拉能证明「新建字典项后能选到」，所以该验收条不能通过。

### F2：有成员部门人数不更新且可被删除（一-2，部分通过中的阻止缺陷）

- 操作：新建「联动点测部门」；在该部门新建成员；回部门页查看人数；尝试删除该部门并确认。
- 实际：人数仍为 0；删除预检未拦截；确认后部门从表格消失，而部门内刚创建的账号仍存在。
- 输出：`run-pointtest-deptuser-check.out` 三条 `[fail]`。
- 截图：`screens/34-dept-user-count-after-create.png`、`screens/35-dept-delete-with-member-attempt.png`、`screens/36-dept-with-member-delete-confirmed.png`。
- 旁证：mock 创建用户不更新部门 `user_count`，删除检查直接读取 `dept.user_count`。
- 判定说明：清单没有逐字写「有成员部门不能删除」，但这是本批部门与账号链路中的数据一致性风险，并与删除保护逻辑相冲突。

## 其他观察与限制

1. **参数显示名称只证明持久化，未证明壳层生效**：`screens/13-params-after-reload.png` 中输入框保存后仍为「点测系统名称」，但左上角品牌仍显示 `SandAdmin`。按书面验收「保存后刷新仍是新值」不另行判失败；是否要求立即改左上角/标题，需技术总监裁定。
2. **浏览器报错不能写零**：主点测 `pageerror=0`，但 `console.error=2`；两条均为故意访问 `mock_fault=1` 注入 500 导致的资源加载失败，不是意外前端异常。
3. **回收站红色确认截图有复拍对象差异**：`21-recycle-purge-red-confirm-no-verifier.png` 是稳定复拍，图中对象为「点测确认部门」；主日志中原始彻底删除对象为「点测选项甲改」。该图证明红色确认样式和无验证器，原对象名以 `pointtest-main-log.json` 的文本证据为准。
4. **参数空态/参数页专属失败态未验证**：当前 mock 会固定补回普通参数，`mock_fault=1` 只注入账号列表故障。此项不作为独立产品失败定论，但一-5不能算完全通过。
5. **Semi 官方用法核对层级有限**：版本、React 19 adapter、ConfigProvider 和 `tsc` 已核对；未逐组件对照官方 2.104.0 文档做源码审计。

## 已通过的关键截图索引

- 工作台浅色/深色：`screens/01-workbench-light.png`、`screens/04-workbench-dark.png`
- 头像菜单：`screens/02-shell-avatar-menu.png`
- 工作台新建账号跳转：`screens/03-workbench-create-account-jump.png`
- 工作台提醒跳转：`screens/30-workbench-reminder-user-target.png`、`screens/31-workbench-reminder-params-target.png`
- 部门 CRUD/空态/深色：`screens/06-dept-created.png`、`screens/07-dept-edit-after-reload.png`、`screens/27-empty-dept-state.png`、`screens/24-dark-dept.png`
- 岗位 CRUD/恢复/空态：`screens/08-post-created.png`、`screens/09-post-edit-after-reload.png`、`screens/20-post-restored-after-reload.png`、`screens/28-empty-post-state.png`
- 字典 CRUD/空态：`screens/10-dict-new-type-empty.png`、`screens/11-dict-item-edit-after-reload.png`、`screens/29-empty-dict-state.png`
- 参数保存：`screens/12-params-light.png`、`screens/13-params-after-reload.png`
- 账号列表、空部门建号、刷新、编辑、深色：`screens/14-user-list-light.png` 至 `screens/18-user-edit-after-reload.png`、`screens/26-dark-user.png`
- 回收站：`screens/19-recycle-list.png` 至 `screens/22-recycle-after-purge.png`、`screens/37-empty-recycle-state.png`
- 故障弹窗：`screens/23-fault-modal.png`
- 两项阻止问题：`screens/32` 至 `screens/36`

## 未测范围

- 人工验收第 5、6 条：依赖第二节页面，按任务约定留给 1b，不纳入本单失败判定。
- 真实登录、找回、待确认批准、高危验证器核验、恢复码。
- 真实后端数据和权限。
- 账号回收项/账号彻底删除：页面无可达入口，未实际执行；只能确认未出现“不验证即可彻底删除账号”的假成功入口。

## 结束状态

- 未修改候选代码；未提交、推送、合并或发布。
- 本任务启动的 dev server 已停止；当前 5173 端口由另一任务 `fe-batch1b-b1-1130` 的 vite 进程监听，按边界未动。
- 候选工作树最终 `git status --short` 输出为空。
- 候选工作树 HEAD 最终仍为 `83ba2276b67d7b3ca1ad100f5b8f605f3ef22e7d`。
