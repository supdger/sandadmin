# RESULT — fe-batch1b-pointtest-1130 汇总点测记录（返工版）

**这是对 PR #143 / #144 / #142 / #145 指定 head 的验收环境点测记录，不是写稿、不是方案评审、也不是最终验收。**

本汇总工作只生成并返工此 RESULT.md：未改代码、未改各 POINTTEST 分单/补测报告、未改 worktree、未提交、未推送、未合并、未发布、未出生产包。全部点测数据为非生产 mock（MSW + 浏览器 localStorage），一键进入，未做真实登录链，未执行真实高危动作。分单明细见 `POINTTEST-b1.md`、`POINTTEST-b2.md`、`POINTTEST-b3.md`、`POINTTEST-b4.md`，人工验收四-3 补测见 `POINTTEST-supplement-manual3.md`；本文件合并其全部判定行，本身可作为点测表使用。

**返工说明（本轮相对上一版的改动）**：
1. 并入 `POINTTEST-supplement-manual3.md`：人工验收四-3 进入覆盖矩阵、主点测表（新增 4 行）、截图统计。
2. 故障弹窗/查询编号/复制证据从误标的「四-6 旁证」改归**人工验收四-7**；四-6 只保留登录日志/审计详情/任务记录/服务监控/插件说明抽屉一条。
3. b1 行数统一为实际行数（原表实际 28 行；其自报「29 行/C 节 8 行」与实际不符，如实记录）。
4. 全面核对并修正主表/矩阵/问题表之间的编号错配。
5. `pnpm dev` 端口参数问题改为有证据的精确表述（b1/b2 有踩坑记录，b3/b4 无证据）。
6. b1 复制文案不再过度断言「精确」：b1 剪贴板回读被浏览器权限拒，只写可见复制源/复制路径证据；b2/b3/b4 有精确回读才写精确。
7. 截图栏全部改为精确文件名（含 b2 数字编号展开为完整文件名、分页两图拆开列）。
8. 远程 base 表述改为「SETUP 当时核验」；固定点测口径仍是任务指定 base `83ba2276b67d7b3ca1ad100f5b8f605f3ef22e7d`。
9. 按用户口径重理解「第 1–4、7 条轻量回归」：指**人工验收四-1、四-2、四-3、四-4、四-7**，不是第一节页面编号；覆盖矩阵与主表回归行已全部重映射（备注注明「分单原表按页面编号记录，汇总按用户口径重映射」）。

**第三轮返工（独立复核记录的 4 处一致性问题）**：
1. `pnpm dev` 表述改准：分别列明 b1 最终命令 `pnpm dev --port 5311 --strictPort --host 127.0.0.1`、b2 用 `node scripts/collect-plugin-pages.mjs && pnpm exec vite …`、b3/b4 直接用 `pnpm exec vite`；机制只据实写「`pnpm dev -- --port` 参数未按预期传给 vite/落在 5173」，不再断言脚本内 `--` 截断（dev 脚本原文无字面 `--`）。
2. manual3 补测时间按文件证据修正为约 12:05–12:09 PST（补测报告自写 12:05–12:35 与 mtime 不符）。
3. 「第 8 条」口径改正为人工验收四-8（Semi Design 2.104.0 官方用法）：覆盖矩阵 2.4 重写、1.5 表补四-8 行、b4-C12 明确归四-8；工作台证据归四-1，并在备注说明清单第一节页面 8「企业 IT 工作台」与人工验收四-8 不是同一条。
4. b2 行数口径写明压缩规则：原报告 27 个判定行，深色专项 3 行压缩为 1 行（b2-C8）后计 25 行，+ manual3 1 行 = 26 行；其余三单 1:1 转入，无默默删行。

---

## 1. 环境与范围

### 1.1 四单分支、head、工作树、端口

| 单 | PR | 分支 | head SHA（开工与收尾均核对一致） | worktree | 端口/启动方式 |
| --- | --- | --- | --- | --- | --- |
| b1 文件与站内通知 | #143 | `feat/fe-batch1b-b1-1130` | `e4f8f1f317543c6a1900e68585791e55f9a6181c` | `worktrees/b1`（detached） | 5311；最终命令 `pnpm dev --port 5311 --strictPort --host 127.0.0.1`（首次用 `pnpm dev -- --port` 写法时端口参数未按预期传给 vite、起在默认 5173，立即停掉后换上述命令固定成功，有分单报告记录） |
| b2 外观与个人中心 | #144 | `feat/fe-batch1b-b2-1130` | `ae5ca7b17897f3c73d6b97ee34c794f0d3c4af3f` | `worktrees/b2`（detached） | 5321；最终命令 `node scripts/collect-plugin-pages.mjs && pnpm exec vite --port 5321 --strictPort`（首次 `pnpm dev -- --port 5321 --strictPort` 的端口参数同样未按预期传给 vite、起在 5173，立即停掉自己这路后换上述命令固定成功，有分单报告记录） |
| b3 登录日志/在线用户/操作审计 | #142 | `feat/fe-batch1b-b3-1130` | `1a62c52883ecfcc77709c7cf3784de641324fe4f` | `worktrees/b3`（detached） | 5331；直接使用 `pnpm exec node scripts/collect-plugin-pages.mjs` 后 `pnpm exec vite --host 127.0.0.1 --port 5331 --strictPort`，分单报告无踩坑记录 |
| b4 定时任务/监控/插件与版本 | #145 | `feat/fe-batch1b-b4-1130` | `6d5c3f928c6aa88a070bfdc8feb83d148250f78f` | `worktrees/b4`（detached） | 5341；直接使用 `pnpm collect:plugins && pnpm exec vite --host 127.0.0.1 --port 5341 --strictPort`，分单报告无踩坑记录 |

- 四单 base 口径：任务指定 base 为 `feat/fe-batch1a-1129` / `83ba2276b67d7b3ca1ad100f5b8f605f3ef22e7d`。**SETUP 在 2026-11-30 08:04 当时核验远程 base 与该 SHA 一致；此后远程 base 已前进，但本次点测钉死的口径不变**——四个 worktree 均按完整 SHA detached 检出，点测对象不随远程移动。
- 四单同一时刻只跑一路，按 b1→b2→b3→b4 顺序；依赖 `pnpm install --frozen-lockfile`（pnpm 12.16.1，各 603 包），未 build，未动其他会话已在用的 19101/5199 端口进程。
- 进入方式统一 `/login?dev=1` 一键进入，不填口令；`?mock_fault=1` 制造故障。**明确：模拟数据 / 非生产 / 一键进入，不做真实登录链。**
- manual3 补测（四-3）环境：同四 worktree、同 SHA、同端口（5311/5321/5331/5341），启动方式统一为 `pnpm exec vite --port`（未用 `pnpm dev -- --port`），2026-11-30 约 **12:05–12:09 PST**（按文件证据修正：截图 mtime 12:05:03–12:08:08、报告 mtime 12:09:40；补测报告自写「12:05–12:35」与文件时间不符，本汇总以文件证据为准），全新浏览器上下文，详见 `POINTTEST-supplement-manual3.md` 第 1 节。

### 1.2 清单原件核验（SETUP 记录）

复制件 `checklist-1x-第一批可先做页面-1129.md`：18444 字节，SHA-256 `e197b1ff47120310ab779ba1b4528e33b7648f18a682b5f8b0d27392e43c324e`，与原件逐字节一致，核验通过。

### 1.3 既定口径（不按失败判）

- **未挂总菜单是既定收口事项**：四单页面均未挂总菜单，按直接地址进入（`/data/file`、`/notifications`、`/system/settings`、`/profile`、`/system/login-log`、`/system/online-users`、`/system/audit-log`、`/system/tasks`、`/system/monitor`、`/system/plugins`、`/system/update`），不因菜单缺失判失败。
- **#141 三个已知底问题**（字典新建项后账号状态筛选选不到、部门加成员后人数仍为 0、有成员部门能被删）属 1a 已确认问题，不记为 1b 不通过。
- 铃铛弹层「标已读」被 1a 写边界拦截是任务书已写的跨路已知事项；但清单要求「列表里能看、能标已读」仍测了且 b1 树通过。
- b3「强制下线」按页面演示态验收确认流程，**不验收真实会话吊销**。
- 任务书「第 8 条能看就记，不因未做完整 Semi 审计而单独判失败」指**人工验收四-8**（组件按 Semi Design 2.104.0 官方用法）：本轮以 b4-C12 的只读版本核对为记录，未做完整 Semi 审计，不判失败。注意清单第一节也有页面编号 8「企业 IT 系统工作台」，与本任务所说的人工验收四-8**不是同一条**；工作台页面的证据归人工验收四-1 映射。

### 1.4 跨树观察的重要读法

b2/b3/b4 各自独立工作树里看到的其他单页面（文件页、通知页、任务中心、插件管理等）是该树内 **base 基底旧版**，不是对应责任单 head 的实现；相关观察一律记为「跨路观察」，不作为其他单 head 的结果，也不代表四单合流后的状态。归因栏已逐行区分「本单问题 / 跨路观察 / 1a 已知 / 既定事项」。

### 1.5 人工验收四-1~四-7 与轻量回归的对应口径

任务书「第 1–4、7 条轻量回归」承接「『四、本批人工验收』第 5、6 条」，指**人工验收四的编号**：

| 人工验收条目 | 内容 | 本轮口径 |
| --- | --- | --- |
| 四-1 | 进工作台：企业 IT 系统工作台、无开通/停用律所服务 | 轻量回归：用各单工作台/全站壳证据映射 |
| 四-2 | 新建部门、岗位、字典各一，保存后刷新还在 | 轻量回归：用各单部门/岗位/字典证据映射 |
| 四-3 | 空部门新建普通账号，保存后刷新还在，按部门能筛到 | **已由 manual3 补测覆盖，四单均通过** |
| 四-4 | 删除字典或部门→回收站可见→恢复一条→彻底删除一条（红色确认、无验证器） | 轻量回归：用各单回收站证据映射 |
| 四-5 | 改外观或普通参数、上传文件、看站内通知，保存或刷新后状态还在 | 主点测（b1/b2 责任项 + 各树可点部分） |
| 四-6 | 打开登录日志、操作审计详情、定时任务记录、服务监控、生产插件说明抽屉：能看懂、无启停开关、敏感信息打码、无查看明文被揭开 | 主点测（b3/b4 责任项） |
| 四-7 | 故意制造一次失败或打开故障弹窗：白话说明和下一步、查询编号和复制内容符合已定规则、无英文错误码 | 各单 `mock_fault=1` 证据映射 |
| 四-8 | 组件按 Semi Design 2.104.0 官方用法；页面结构、文案和操作流程仍以《产品界面总方案》为准 | 能看就记：以 b4-C12 只读版本核对为记录，未做完整 Semi 审计不判失败 |

---

## 2. 覆盖矩阵

### 2.1 清单第二节第 9–18 项逐项覆盖

| 清单项 | 责任单 | 覆盖情况 | 证据 |
| --- | --- | --- | --- |
| 9. 文件 | b1（主测）；b2/b3/b4 树内基底旧版有跨路观察 | **b1 树：通过**（上传刷新仍在+下载逐字一致、分段进度可见、失败重试/取消不卡死、易读单位、空态出口、深浅色、清理确认框共 7 行全通过）。**跨路观察：b2/b3/b4 树 base 版上传假成功 Toast（严重，见问题总表 P-01）** | b1：`files-upload-persist-after-refresh.png` 等；跨路：b3 `light-manual-file-uploaded.png`、b4 `light-file-uploaded.png`、b2 `55-files-after-upload-light.png` |
| 10. 站内通知 | b1（主测） | **b1 树：列表页通过**（能看、标已读刷新仍已读、空态白话、待确认条目无批准入口、铃铛进列表）。**铃铛弹层「全部标为已读」部分通过**：被 1a 写边界拦截 403 且 UX 弹故障窗（跨路既定事项，P-04）。跨路观察：b2/b3/b4 树 base 版单条/全部标读无效、徽标恒 25（P-03） | b1：`notifications-read-persist-after-refresh.png`、`bell-markall-fault-dialog.png`；跨路：b3 `light-manual-notification-mark-all.png`、b4 `light-notification-after-reload.png` |
| 11. 系统设置·外观与基础信息 | b2（主测） | **b2 树：通过**（名称/欢迎语/标志保存刷新仍在、标签切换不闪、安全策略与凭证三类标签均只说明无可保存控件、空值校验、还原按钮 5 行全通过） | b2：`14-settings-after-reload-light.png`、`47-settings-logo-after-reload-light.png`、`15-settings-tab-security-light.png` |
| 12. 登录日志 | b3（主测） | **b3 树：通过**（只读无新建/删除/查看明文、本人/全部两身份、结果+时间筛选、空态、分页、详情中文+IP 打码、失败态故障弹窗 7 行全通过） | b3：`light-login-log-list.png`、`light-login-log-viewer-self.png`、`light-login-log-detail.png` |
| 13. 在线用户 | b3（主测） | **b3 树：通过**（列表地区文案诚实、强制下线先确认可取消、确认后按模拟变已下线刷新仍在、空态、失败态）。筛选入口不适用（清单原文未要求，记观察 P-07）；空态/分页类场景需 MSW 会话内注入才能覆盖（演示数据问题 P-06） | b3：`light-online-users-list.png`、`light-online-users-confirm.png`、`light-online-users-offline-reload.png` |
| 14. 操作审计 | b3（主测） | **b3 树：通过**（白话列表无删除/查看明文/导出/清理、按操作人/类型/时间筛选、空态、分页、详情白话改前改后「启用→停用」、手机号/邮箱/凭证/IP 全打码、失败态 7 行全通过） | b3：`light-audit-detail-contact-masked.png`、`light-audit-detail-credential-masked.png`、`light-audit-detail-status.png` |
| 15. 定时任务 | b4（主测） | **b4 树：通过**（白话列表失败行标红、执行记录抽屉白话卡点、无启停/立即执行/死信重放/密钥轮换入口 3 行全通过）。跨路观察：b2/b3 树 base 版任务中心露英文 token（`user.export`/`done/error`），b4 head 上已无（P-08） | b4：`light-tasks-list.png`、`light-tasks-runs-drawer.png`；跨路：b2 `60-tasks-light.png`、b3 `light-manual-tasks.png` |
| 16. 服务监控 | b4（主测） | **b4 树：通过**（四卡齐全绿/黄/红分清、有处理建议、无密集曲线、无处理入口、深浅色） | b4：`light-monitor-cards.png`、`dark-monitor-cards.png` |
| 17. 插件与系统版本 | b4（主测） | **b4 树：通过**（生产查看页页头/横幅/唯一主按钮、4 插件中文名+用途+版本+底座范围+状态、升级新装说明抽屉纯说明、使用说明抽屉排版无 md 源码、底栏仅关闭、`/system/update` 同页无上传/在线升级/卸载/启停 4 行全通过）。跨路观察：b2/b3 树 base 版有「安装」「升级到 1.6.0/上传升级包」入口，属改造前基底（P-08） | b4：`light-plugins-list.png`、`light-plugins-guide-drawer.png`、`light-update-view.png`；跨路：b2 `61-plugins-light.png`、`62-update-light.png` |
| 18. 个人中心 | b2（主测） | **b2 树：注销时限说明/只读/无导出改密入口均通过**；**手机号邮箱明文无打码记部分通过（待裁决，见问题表 P-02）** | b2：`21-profile-basic-light.png`、`22-profile-security-light.png` |

### 2.2 人工验收四-5、四-6 逐项覆盖（主点测）

| 条目 | 覆盖 | 结果摘要 |
| --- | --- | --- |
| 四-5 改外观或普通参数刷新仍在 | 四树均测（b2 测外观+参数；b1/b3/b4 测 `/system/params` 普通参数） | **全部通过**（b1 `params-save-persist-after-refresh.png`；b2 `14-settings-after-reload-light.png`、`47-settings-logo-after-reload-light.png`、`52-params-after-reload-light.png`；b3 `light-manual-params-after-reload.png`；b4 `light-params-saved-reload.png`） |
| 四-5 上传文件刷新仍在 | b1 树（责任单） | **b1 树通过**（`files-upload-persist-after-refresh.png`） |
| 四-5 上传文件（跨路） | b2/b3/b4 树 base 版 | **不通过（跨路观察）**：上传失败却弹「已上传 1 个文件」成功 Toast、刷新后文件不在（b2 `55-files-after-upload-light.png`、`56-files-upload-after-reload-light.png`；b3 `light-manual-file-uploaded.png`；b4 `light-file-uploaded.png`）。归因 b1/1a 写边界交叉，见问题 P-01 |
| 四-5 看通知标已读 | b1 树（责任单） | **b1 树通过**（列表页标读刷新仍已读；铃铛弹层全部标读被 1a 拦截属既定事项 P-04） |
| 四-5 看通知（跨路） | b2/b3/b4 树 base 版 | **不通过/部分通过（跨路观察）**：单条/全部标读无效、徽标恒 25；b3 树全部标读有「暂未开放」提示未假成功、b4 树单条标读静默失败（b3 `light-manual-notification-mark-all.png`；b4 `light-notification-after-reload.png`；b2 `59-notifications-after-reload-light.png`）。见问题 P-03 |
| 四-6 登录日志/操作审计详情、定时任务记录、服务监控、生产插件说明抽屉：能看懂、无启停开关、敏感信息打码、无查看明文被揭开 | b3 树（日志/审计）+ b4 树（任务/监控/插件抽屉） | **通过**：b3 详情中文业务词、敏感字段打码、无查看明文、无删除日志入口（`light-login-log-detail.png`、`light-audit-detail-contact-masked.png`）；b4 任务失败白话卡点、监控四卡建议、插件说明排版仅关闭、无启停开关（`light-tasks-runs-drawer.png`、`light-monitor-cards.png`、`light-plugins-guide-drawer.png`） |

### 2.3 人工验收四-1、四-2、四-3、四-4、四-7 轻量回归矩阵（各树）

| 人工验收条目 | b1 树 | b2 树 | b3 树 | b4 树 |
| --- | --- | --- | --- | --- |
| 四-1 工作台（企业 IT、无开通/停用律所） | 通过（页头/四卡/待办/新建后台账号齐，深浅色，`workbench-light.png`、`workbench-dark.png`） | 通过（同左，`10-workbench-light.png`、`70-workbench-dark.png`） | 通过（`light-regression-workbench.png`） | 通过（`light-workbench-shell.png`） |
| 四-2 新建部门/岗位/字典刷新还在 | 通过（三类均新建刷新仍在） | 通过（三类均新建刷新仍在） | 通过（轻量：列表与新建弹窗正常，未跑完整保存刷新链） | 通过（三类新建+编辑刷新仍在） |
| 四-3 空部门新建普通账号、刷新在、按部门筛到 | **通过（manual3）** | **通过（manual3）** | **通过（manual3）** | **通过（manual3）** |
| 四-4 删除→回收站可见→恢复→彻底删除红色确认无验证器 | 通过（部门全链） | 通过（部门全链） | 通过（轻量：空态文案+无清空回收站；未重跑恢复/彻底删除链） | 通过（部门+岗位全链：恢复一条、彻底删除一条） |
| 四-7 故障弹窗白话/下一步/查询编号/复制/无英文错误码 | 通过（编号 26YWX3/47NJ2A 合规；**复制动作成功路径已走、toast 可见，但剪贴板回读被浏览器权限拒，未逐字验证**） | 通过（编号 TD368S，剪贴板**精确**逐字回读合规） | 通过（编号 9DGETM，剪贴板**精确**逐字回读合规） | 通过（编号 MCP6FY，剪贴板**精确**逐字回读合规；另记录弹窗与内联错误并存层次重复 P-05） |

四树均未观察到本路把 1a 已有页点坏；#141 已知问题未记为任何一单失败。

### 2.4 人工验收四-8 Semi Design 2.104.0 官方用法（能看就记）

| 条目 | 覆盖 | 结果摘要 |
| --- | --- | --- |
| 四-8 组件按 Semi Design 2.104.0 官方用法 | b4 树只读核对（b4-C12） | **仅记录**：`@douyinfe/semi-ui`、`semi-icons`、`semi-illustrations`、`semi-vite-plugin` 均为 `2.104.0`，页面使用 Semi Button/Table/SideSheet/Card/Tag 等组件；未做完整 Semi 官方用法审计，按任务书「能看就记」不单独判失败 |

备注：清单第一节的页面编号 8 是「企业 IT 系统工作台」页面，与人工验收四-8（Semi 用法）**不是同一条**。工作台页面的证据（页头「系统工作台 — 管理本单位账号、插件与系统运行状态」、四卡、待办与安全提醒、「新建后台账号」主按钮、无开通/停用律所入口、深浅色可读）已在上方四-1 矩阵行映射，此处不重复计。

---

## 3. 主点测表（合并四分单全部判定行 + manual3 四-3 补测 4 行，共 124 行）

说明：标注「四-1/四-2/四-4/四-7/四-8」的回归行，分单原表按第一节页面编号（一-1/一-2/一-3/一-4/一-7）或自有标题记录，**汇总按用户口径重映射**到人工验收四的编号；行内容未改。截图文件名均为精确文件名，b2 单报告原用数字编号处已展开为完整文件名。

两处口径特别说明：
- 各行备注中「分单原表按『一-8』记录」指的是**清单第一节页面编号 8「企业 IT 系统工作台」**；这些行在汇总中映射到**人工验收四-1**（工作台验收点）。该第一节页面 8 与**人工验收四-8（Semi 2.104.0 用法）不是同一条**，人工验收四-8 只有 b4-C12 一行记录。
- 行数压缩规则：b1/b3/b4 原表所有判定行 1:1 转入（b1 实际 28 行、b3 33 行、b4 34 行）；**b2 原报告共 27 个判定行，其中「深色模式专项」3 行（切深色/深色关键页可读/刷新后深色持久）在汇总时压缩为 1 行 b2-C8**，工作台行（原 D 节）并入回归节，故汇总计 25 行；四单各加 manual3 四-3 补测 1 行。合计 28+25+33+34+4 = **124 行**，无默默删行。

### 3.1 b1 / PR #143（文件与站内通知）— 29 行（原表实际 28 行 + manual3 1 行）

#### A. 本单范围

| 行 | 清单项 | 结果 | 操作步骤 | 实际结果 | 截图 | 归因/备注 |
| --- | --- | --- | --- | --- | --- | --- |
| b1-A1 | 9 文件：上传成功刷新仍在、能下载 | 通过 | `/data/file` 上传 dummy-note.txt，完成后 reload，再下载 | 条目「已完成」进列表第一行；刷新仍在；下载内容与原件逐字一致 | files-upload-persist-after-refresh.png | 本单 |
| b1-A2 | 9 文件：分段上传进度可见 | 通过 | 上传 60MB big-g.bin 途中截图+DOM 轮询 | 进度条 25%+「上传中…」+取消；轮询 0→13→25→…→75% 步进 | files-upload-chunked-progress-25.png | 本单 |
| b1-A3 | 9 文件：失败重试/取消不卡死 | 通过 | 上传 fail-test.txt；另传 fail-cancel.txt 点取消 | 失败原位白话提示+重试/取消；重试传完进列表；取消条目消失不残留 | files-upload-failed-state.png、files-upload-cancel-after.png | 本单 |
| b1-A4 | 9 文件：易读单位不混写 | 通过 | 观察列表与页头 | 41 B/102 KB/1.8 MB/页头「已用 718 MB→1.2 GB」同一套单位 | files-list-light.png | 本单 |
| b1-A5 | 9 文件：空/失败原位给下一步 | 通过 | 搜索不存在关键词 | 原位空态「没有找到符合条件的文件」+「清空筛选条件」 | files-search-empty-state.png | 本单（主文案「这里还没有内容」稍笼统，P-11） |
| b1-A6 | 9 文件：深浅色进度失败可读 | 通过 | 深色重传 fail-test.txt | 深色失败红字、按钮清晰，无刺眼白底 | files-list-dark.png、files-upload-failed-state-dark.png | 本单 |
| b1-A7 | 9 文件：清理入口确认框 | 通过（记录） | 点「清理没用的旧文件」后取消 | 确认框白话说明，「再想想」正常关闭未执行 | files-cleanup-confirm-dialog.png | 本单，纯 mock 未确认 |
| b1-A8 | 10 通知：能看能标已读、刷新仍已读 | 通过 | `/notifications` 点未读条目；点「全部标为已读」；分别 reload | 点条目原位变已读、未读 tab 消失；reload 后已读保持；全部已读后 reload 仍全部已读 | notifications-list-light.png、notifications-read-persist-after-refresh.png | 本单；列表 mock 走本地持久化不经被拦接口 |
| b1-A9 | 10 通知：空状态白话 | 通过 | 全部已读后切未读 tab | 「消息都看过了 — 有新提醒时，会先出现在未读里」 | notifications-unread-empty-state.png | 本单 |
| b1-A10 | 10 通知：待确认条目不能走完批准 | 通过 | 点「流程审批等你处理」「请假申请」条目 | 只标已读，无批准/拒绝按钮，全程留 `/notifications` | notifications-list-light.png | 本单，符合清单 |
| b1-A11 | 10 通知：铃铛进列表 | 通过 | 顶栏铃铛→弹层→「查看全部」 | 弹层列最近通知，跳转 `/notifications` | notifications-bell-dropdown.png | 本单 |
| b1-A12 | 10 通知：铃铛弹层全部标已读 | 部分通过 | 铃铛弹层点「全部标为已读」 | POST 被 1a 写边界拦截 403 BATCH_WRITE_UNAVAILABLE，弹系统故障弹窗 | bell-markall-fault-dialog.png | 跨路既定事项；UX 弹故障窗而非「暂未开放」，P-04 |
| b1-A13 | 11 外观（b2 范围） | 不适用 | — | b1 树无 `/system/settings` 路由 | — | 非本路失败 |
| b1-A14 | 12–14 日志类（b3 范围） | 不适用 | 直访三个地址 | 均 404「页面不存在」，b1 树无此路由 | — | 非本路失败 |
| b1-A15 | 15–17 任务/监控/插件（b4 范围） | 不适用 | 直访 | `/system/monitor` 404；其余三页为 base 旧版 | — | 非本路失败 |
| b1-A16 | 18 个人中心（b2 范围） | 不适用 | — | `/profile` 为 base 既有，验收归 b2 | — | 非本路失败 |

#### B. 人工验收四-3/四-5/四-6/四-7

| 行 | 清单项 | 结果 | 操作步骤 | 实际结果 | 截图 | 归因/备注 |
| --- | --- | --- | --- | --- | --- | --- |
| b1-M3 | 四-3 空部门新建普通账号、刷新在、按部门筛到 | 通过 | `/system/dept` 新建 `m3-b1空部门`→刷新仍在；`/system/user` 选中该部门→空态点「在此部门新建账号」（称呼 `m3b1测试账号`、登录名 `m3b1test01`、主部门预选、普通角色运营专员）→创建→浏览器刷新→重新无筛选进入再按部门筛选 | 空态「这个部门还没有后台成员」+入口按钮正确；toast「已新建」；刷新后账号仍在；重新按部门筛选能筛到（详见 POINTTEST-supplement-manual3.md） | manual3/b1：user-empty-dept.png、user-create-form.png、user-created.png、user-persist-after-reload.png、user-filtered-by-dept.png（另 dept-create-form.png、dept-created.png、dept-persist-after-reload.png） | manual3 补测；未触发 #141 已知问题，不记 1b |
| b1-B1 | 四-5 上传文件刷新仍在 | 通过 | 见 b1-A1 | 上传刷新仍在 | files-upload-persist-after-refresh.png | 本单 |
| b1-B2 | 四-5 看通知标已读状态在 | 通过 | 见 b1-A8 | 标读刷新仍已读 | notifications-read-persist-after-refresh.png | 本单 |
| b1-B3 | 四-5 改外观或普通参数刷新仍在 | 部分通过 | `/system/params` 改工作台提示语→保存→reload | 刷新后仍是新值 | params-save-persist-after-refresh.png | 普通参数通过；「外观」属 b2 本树无入口 |
| b1-B4 | 四-6 日志/审计详情/任务记录/监控/插件抽屉 | 不适用 | — | 均属 b3/b4 范围，本树点不到验收对象 | — | 不假成功 |
| b1-B5 | 四-7 故障弹窗白话/查询编号/复制/无英文错误码 | 通过（记录） | `/system/user?mock_fault=1` 制造失败 | 原位失败态「用户列表没能加载出来」+「复制查询编号」「重试」按钮；故障弹窗「系统出了点问题，请稍后再试。」查询编号 26YWX3（6 位、无 0/O/1/I/L）合规；点「复制查询编号」出 toast「查询编号已复制」（**复制动作成功路径已走、复制源文案在界面可见，但浏览器剪贴板读权限被拒，未能回读逐字内容**）；界面无英文错误码、无请求编号外露；另一次铃铛触发的弹窗编号 47NJ2A 同样合规 | mockfault-users-page.png、bell-markall-fault-dialog.png | 本树通用能力；复制文案逐字精确性在 b1 未验证，b2/b3/b4 有精确回读（见各自行） |

#### C. 人工验收四-1/四-2/四-4 轻量回归（重映射）与附加记录

| 行 | 清单项 | 结果 | 操作步骤 | 实际结果 | 截图 | 归因/备注 |
| --- | --- | --- | --- | --- | --- | --- |
| b1-C1 | 附：全站壳与深色（支撑证据） | 通过 | 一键进入看骨架/头像/深浅切 | 菜单/顶栏/面包屑齐全；头像有个人中心/退出；深浅色均可读 | workbench-light.png、workbench-dark.png、shell-avatar-menu.png | 分单原表按「一-1」记录，汇总列为附加支撑证据 |
| b1-C2 | 四-2 新建部门刷新在（重映射） | 通过 | 新建「b1回归测试部」→reload→删除确认 | 刷新仍在；删除确认后进回收站 | regression-dept-created-persist.png、regression-dept-delete-confirm.png | 分单原表按「一-2」记录 |
| b1-C3 | 四-2 新建岗位刷新在（重映射） | 通过 | 新建「b1回归测试岗」→reload | 刷新仍在 | regression-post-created-persist.png | 分单原表按「一-3」记录 |
| b1-C4 | 四-2 新建字典项刷新在（重映射） | 通过 | 备用选项组新建「b1回归选项」→reload | 刷新仍在 | regression-dict-item-persist.png | 分单原表按「一-4」记录 |
| b1-C5 | 四-4 回收站全链（重映射） | 通过 | 删部门→回收站恢复→再删→彻底删除 | 倒序可见；恢复确认后回部门列表；彻底删除红色危险确认无验证器；无清空回收站 | regression-recycle-shows-deleted-dept.png、regression-dept-restored.png、regression-recycle-purge-red-confirm.png | 分单原表按「一-7」记录，全链符合清单 |
| b1-C6 | 四-1 工作台（重映射） | 通过（轻量） | `/` 浅色+深色 | 页头/四卡/待办/新建后台账号齐；数字右对齐；无律所开通停用 | workbench-light.png、workbench-dark.png | 分单原表按清单第一节页面 8「企业 IT 工作台」记录（与人工验收四-8 Semi 用法非同一条，见第 3 节开头说明） |
| b1-C7 | 附：账号管理页可打开（支撑四-3） | 通过（记录） | `/system/user` 正常打开 | 有新建账号按钮与列表，无加载错误 | regression-users-page-light.png | 附加记录；四-3 完整链见 b1-M3 |

### 3.2 b2 / PR #144（外观与个人中心）— 26 行（原报告 27 行，深色专项 3 行压缩为 1 行后计 25 行，+ manual3 1 行；压缩规则见第 3 节开头说明）

#### A. 本单范围

| 行 | 清单项 | 结果 | 操作步骤 | 实际结果 | 截图 | 归因/备注 |
| --- | --- | --- | --- | --- | --- | --- |
| b2-A1 | 11 外观：名称/欢迎语保存刷新仍在 | 通过 | `/system/settings` 改名称与欢迎语→保存→整页刷新 | toast「设置已保存」；刷新后仍是新值 | 12-settings-dirty-light.png、13-settings-saved-toast-light.png、14-settings-after-reload-light.png | 本单；保存栏底部 sticky，改动后才启用 |
| b2-A2 | 11 外观：标志上传保存刷新仍在 | 通过 | 选 40×40 PNG→预览→保存→刷新 | 刷新后 logo 图仍在 | 46-settings-logo-picked-light.png、47-settings-logo-after-reload-light.png | 本单；空态「还没有设置标志」正确 |
| b2-A3 | 11 安全策略/凭证/开放接口不可保存；切标签不闪 | 通过 | 依点三个标签 | 切换只写 `?tab=` 无整页刷新；三标签均「本批暂不提供」白话说明、无可保存控件、保存禁用 | 15-settings-tab-security-light.png、16-settings-tab3-light.png、17-settings-tab4-light.png | 本单，符合清单 |
| b2-A4 | 11 非法/失败态可读 | 通过 | 清空系统名称；试超长 | 红字「这一项不能为空」+保存禁用；maxlength 截 80 字 | 18-settings-validation-empty-light.png、18b-settings-validation-long-light.png | 本单 |
| b2-A5 | 11 还原按钮 | 通过 | 改动后点还原 | 回到服务器端值「SandAdmin 后台」；未改时禁用 | 19-settings-after-restore-light.png | 本单 |
| b2-A6 | 18 个人中心：头像菜单进入 | 通过 | 头像→菜单→个人中心 | 落到 `/profile` | 20-avatar-menu-light.png、21-profile-basic-light.png | 本单 |
| b2-A7 | 18 注销时限说明 | 通过 | 打开 `/profile` | 顶部横幅「账号本人申请注销后，须在 15 个工作日内办完匿名化。」 | 21-profile-basic-light.png、72-profile-dark.png | 本单，符合清单原文 |
| b2-A8 | 18 只读不可误改 | 通过 | 全页查控件 | 两页签 input 0、编辑/保存/导出按钮 0；只读提示清楚 | 21-profile-basic-light.png、22-profile-security-light.png | 本单 |
| b2-A9 | 18 无不核验导出/改密/双因素入口 | 通过 | 安全页签与全页排查 | 只读展示「上次修改 2026-10-31」+「当前不能修改密码」；「导出」全页 0 命中 | 22-profile-security-light.png | 本单，无禁止项假成功 |
| b2-A10 | 18/敏感信息：手机邮箱打码 | 部分通过 | 读基本资料页 | 手机号 `13800000001`、邮箱 `admin@example.com` 明文，无打码 | 21-profile-basic-light.png、72-profile-dark.png | 本单待裁决：清单 18 原文未要求个人中心打码（打码要求写在 12/14），但派发重点提到敏感信息打码，P-02 |
| b2-A11 | 菜单挂载 | 不适用（既定事项） | 展开系统设置菜单 | 组内仅参数配置/回收站，外观与个人中心未挂 | 30-menu-expanded-light.png | 既定收口事项 P-09 |

#### B. 人工验收四-3/四-5/四-6

| 行 | 清单项 | 结果 | 操作步骤 | 实际结果 | 截图 | 归因/备注 |
| --- | --- | --- | --- | --- | --- | --- |
| b2-M3 | 四-3 空部门新建普通账号、刷新在、按部门筛到 | 通过 | 同 b1-M3 流程；部门 `m3-b2空部门`、称呼 `m3b2测试账号`、登录名 `m3b2test01` | 部门保存刷新仍在；空态文案正确；创建后主部门预选、toast「已新建」行可见；刷新后账号仍在；重新进入按部门筛选能筛到；表单顶部有诚实提示「真实登录方式还没接入」未把登录链做成已成功（详见 POINTTEST-supplement-manual3.md） | manual3/b2：同上 8 张（dept-create-form.png、dept-created.png、dept-persist-after-reload.png、user-empty-dept.png、user-create-form.png、user-created.png、user-persist-after-reload.png、user-filtered-by-dept.png） | manual3 补测 |
| b2-B1 | 四-5 外观/参数刷新仍在 | 通过 | 外观三项+`/system/params` 改提示语→保存→刷新 | 均刷新仍在；参数页有「安全设置不在本批开放」提示 | 13-settings-saved-toast-light.png、14-settings-after-reload-light.png、47-settings-logo-after-reload-light.png、51-params-saved-light.png、52-params-after-reload-light.png | 本单+本树基础能力 |
| b2-B2 | 四-5 上传文件刷新仍在 | 部分通过（非 b2 交付页） | `/data/file` 上传 PNG | toast「已上传 1 个文件」但行内标红「失败」；刷新后列表无该文件 | 53-files-initial-light.png、55-files-after-upload-light.png、56-files-upload-after-reload-light.png | 跨路观察（b1 范围 base 旧版）；假成功 Toast 见 P-01 |
| b2-B3 | 四-5 看通知标已读 | 部分通过（非 b2 交付页） | `/notifications` 点通知/全部标读→刷新 | 列表可开可点；铃铛未读数刷新前后均 25（mock 静态） | 54-notifications-initial-light.png、57-notifications-after-click-light.png、58-notifications-markall-light.png、59-notifications-after-reload-light.png | 跨路观察（b1 范围 base 旧版）P-03 |
| b2-B4 | 四-6 日志/审计/监控 | 不适用 | 直访四地址 | 均 404 | 77-loginlog-noentry-light.png | 属 b3/b4 范围 |
| b2-B5 | 四-6 定时任务记录 | 部分通过（非 b2 交付页） | 打开 `/system/tasks` | 列表可看无启停无立即执行；但类型/阶段列露英文 `user.export`/`done/error` 等 | 60-tasks-light.png | 跨路观察（b4 范围 base 旧版）P-08 |
| b2-B6 | 四-6 插件说明抽屉/更新页 | 不通过（非 b2 交付页，仅记录） | 打开 `/system/plugins`、`/system/update` | 插件页有「安装」按钮；更新页有「升级到 1.6.0」「上传升级包」 | 61-plugins-light.png、62-update-light.png | 跨路观察（b4 范围改造前基底；防误伤 b2 而记录）P-08 |

#### C. 人工验收四-1/四-2/四-4/四-7 轻量回归（重映射）与深色专项

| 行 | 清单项 | 结果 | 操作步骤 | 实际结果 | 截图 | 归因/备注 |
| --- | --- | --- | --- | --- | --- | --- |
| b2-C1 | 附：全站壳（支撑证据） | 通过 | 一键进入看工作台/菜单/顶栏 | 菜单/铃铛/深浅切/头像齐全；10 秒能看出能去哪 | 10-workbench-light.png、30-menu-expanded-light.png | 分单原表按「一-1」记录，汇总列为附加支撑证据 |
| b2-C2 | 四-7 故障弹窗与复制（重映射） | 通过 | `/system/user?mock_fault=1` | 原位失败态+重试；查询编号 TD368S 合规（6 位、无 0O1IL）；**剪贴板精确逐字回读**为「查询编号：TD368S。把查询编号告诉客服即可。」；无英文错误码/请求编号 | 75-fault-users-light.png、76-fault-modal-light.png | 分单原表按「一-1」故障行记录；复制内容与既定规则一字不差 |
| b2-C3 | 四-2/四-4 部门新建+删除+回收站恢复全链（重映射） | 通过 | 新建→刷新→删除确认→回收站恢复→刷新 | 全链符合：刷新在、确认框白话、恢复后仍在 | 31-dept-initial-light.png、32-dept-create-modal-light.png、33-dept-after-reload-light.png、34-dept-row-more-light.png、35-dept-delete-confirm-light.png、39b-recycle-restored-done-light.png、39c-dept-restored-after-reload-light.png | 分单原表按「一-2」记录 |
| b2-C4 | 四-2 岗位新建刷新在（重映射） | 通过 | 新建「点测专员」→刷新 | 刷新仍在 | 42-post-create-filled-light.png、36-post-after-reload-light.png | 分单原表按「一-3」记录 |
| b2-C5 | 四-2 字典新建项刷新在（重映射） | 通过 | 请假类型组新建「点测选项甲」→刷新 | 刷新仍在 | 37-dict-initial-light.png、43-dict-type-selected-light.png、44-dict-item-modal-light.png、45-dict-item-after-reload-light.png | 分单原表按「一-4」记录；#141 已知未复测不记 |
| b2-C6 | 四-4 回收站彻底删除红色确认（重映射） | 通过 | 删除后恢复一条、彻底删除一条 | 红色危险确认无验证器；无清空回收站 | 38-recycle-after-delete-light.png、40-recycle-purge-confirm-light.png、41-recycle-after-purge-light.png | 分单原表按「一-7」记录 |
| b2-C7 | 四-1 工作台（重映射） | 通过（仅记录） | 落地页浅色+深色 | 页头/四卡/待办/主按钮齐；无律所入口；深色无刺眼白底 | 10-workbench-light.png、70-workbench-dark.png | 分单原表按清单第一节页面 8「企业 IT 工作台」记录（与人工验收四-8 Semi 用法非同一条，见第 3 节开头说明） |
| b2-C8 | 深色专项（切深色/关键页/刷新持久） | 通过 | 顶栏切深色后看设置/个人中心/回收站并刷新 | `theme-mode=dark` 持久；各页可读无发白边框 | 70-workbench-dark.png、71-settings-dark.png、72-profile-dark.png、73-recycle-dark.png、74-dark-after-reload.png | 本单 |

### 3.3 b3 / PR #142（登录日志、在线用户、操作审计）— 34 行（原 33 行 + manual3 1 行）

#### A. 本单范围

| 行 | 清单项 | 结果 | 操作步骤 | 实际结果 | 截图 | 归因/备注 |
| --- | --- | --- | --- | --- | --- | --- |
| b3-A1 | 12 登录日志：只读无新建无删除 | 通过 | 直开 `/system/login-log` 核首屏刷新 | 10 秒看出是登录记录；管理身份显示可查全部；6 行；账号 `ad***n`/`zh***san` 打码；无新建/删除/查看明文 | light-login-log-list.png | 本单 |
| b3-A2 | 12 本人/全部两身份 | 通过 | 换 `mock-viewer-token` 重进再恢复 | 普通身份只显示本人一行；管理身份全部范围 | light-login-log-viewer-self.png | 本单；仅替换 mock 身份 |
| b3-A3 | 12 结果筛选与清除 | 通过 | 下拉选「登录失败」再清除 | URL `result=failed`，只剩失败；清除恢复 | light-login-log-filter-failed.png | 本单 |
| b3-A4 | 12 时间筛选空态 | 通过 | 输 2000-01-01~01-02 | 「这个时间范围没有登录记录」+下一步；清除恢复 | light-login-log-empty.png | 本单 |
| b3-A5 | 12 分页 | 通过 | 默认 6 条无分页；会话内注入 12 条后翻页 | 第 1 页 10 行出分页；第 2 页 `?page=2` 两行 | light-login-log-pagination-page1.png、light-login-log-pagination-page2.png | 本单；注入补验，演示数据不足见 P-06 |
| b3-A6 | 12 详情中文+打码 | 通过 | 开第一行查看详情 | 全中文标签；IP `121.32.*.*`；无英文字段名 | light-login-log-detail.png | 本单 |
| b3-A7 | 12 失败态/四-7 故障弹窗/复制编号 | 通过 | `?mock_fault=1` 后点复制 | 原位失败+重试+复制；弹窗编号 9DGETM 合规；**剪贴板精确逐字回读**「查询编号：9DGETM。把查询编号告诉客服即可。」；无英文码 | light-login-log-fault-modal.png | 本树通用能力，兼四-7 证据 |
| b3-A8 | 13 在线用户：列表地区诚实刷新 | 通过 | 开 `/system/online-users` 核列刷新 | 姓名/进入时间/地区/设备/状态/操作齐；地区「山东济南/内网地址/未知地区」不编造；刷新仍在 | light-online-users-list.png | 本单 |
| b3-A9 | 13 筛选入口 | 不适用 | 核对控件 | 页面只有刷新，无筛选控件 | light-online-users-list.png | 清单 13 原文未要求筛选；派发口径待确认 P-07 |
| b3-A10 | 13 强制下线先确认可取消 | 通过 | 点张三强制下线→「再想想」 | 确认框明示「只用模拟数据演示确认流程，不会真的断开对方设备」；取消后不变已下线 | light-online-users-confirm.png | 本单；只验收演示态流程，不验收真实会话吊销 |
| b3-A11 | 13 确认后模拟变已下线刷新仍在 | 通过 | 再点并确认→浏览器刷新 | 「已按模拟数据把张三标记为已下线」；URL 带 `offline_ids`；刷新仍已下线 | light-online-users-offline.png、light-online-users-offline-reload.png | 本单；明确非真实吊销 |
| b3-A12 | 13 空状态 | 通过 | 会话内注入空 items 后刷新 | 「当前没有其他在线人员」+白话下一句 | light-online-users-empty.png | 本单；默认数据无空态入口 P-06 |
| b3-A13 | 13 失败态 | 通过 | `?mock_fault=1` | 原位失败+重试+复制+全局故障弹窗 | light-online-users-fault.png | 本树通用能力 |
| b3-A14 | 14 审计：白话列表无禁入项 | 通过 | 开 `/system/audit-log` 核首屏刷新 | 10 秒看到「停用了账号『张三』」；无删除/查看明文/导出/清理入口；刷新仍在 | light-audit-log-list.png | 本单 |
| b3-A15 | 14 按操作人/类型筛选清除 | 通过 | 输「李四」；再选「数据字典」类型 | 各只剩对应一条；清除恢复 | light-audit-log-filter-actor.png、light-audit-log-filter-module.png | 本单 |
| b3-A16 | 14 时间筛选空态 | 通过 | 输 2000-01-01~01-02 | 「没有查到改动记录」+下一步；清除恢复 | light-audit-log-empty.png | 本单 |
| b3-A17 | 14 分页 | 通过 | 注入 12 条后翻页 | 第 1 页 10 行；第 2 页两行 | light-audit-log-pagination-page1.png、light-audit-log-pagination-page2.png | 本单；注入补验 P-06 |
| b3-A18 | 14 详情白话改前改后 | 通过 | 开第一行查看改动详情 | 谁/何时/何地/何设备/做了什么齐；「启用 → 停用」非 `1 → 0`；无英文字段 | light-audit-detail-status.png | 本单 |
| b3-A19 | 14 手机号/邮箱/凭证/IP 打码 | 通过 | 开联系方式与凭证改动详情 | 手机 `138****0002`、邮箱 `li***@example.com`、IP `10.*.*.*`、凭证修改前后均 `[已打码]`；无查看明文 | light-audit-detail-contact-masked.png、light-audit-detail-credential-masked.png | 本单 |
| b3-A20 | 14 失败态 | 通过 | `?mock_fault=1` | 原位失败+重试+复制+全局故障弹窗 | light-audit-log-fault.png | 本树通用能力 |

#### B. 人工验收四-3/四-5/四-6

| 行 | 清单项 | 结果 | 操作步骤 | 实际结果 | 截图 | 归因/备注 |
| --- | --- | --- | --- | --- | --- | --- |
| b3-M3 | 四-3 空部门新建普通账号、刷新在、按部门筛到 | 通过 | 同 b1-M3 流程；部门 `m3-b3空部门`、称呼 `m3b3测试账号`、登录名 `m3b3test01` | 部门保存刷新仍在；空态文案正确；toast「已新建」行可见；刷新后账号仍在（筛选 chip 保持）；重新进入按部门筛选能筛到（详见 POINTTEST-supplement-manual3.md） | manual3/b3：同上 8 张（dept-create-form.png、dept-created.png、dept-persist-after-reload.png、user-empty-dept.png、user-create-form.png、user-created.png、user-persist-after-reload.png、user-filtered-by-dept.png） | manual3 补测；本条全在 1a 既有页面路径上 |
| b3-B1 | 四-5 普通参数刷新仍在 | 通过 | `/system/params` 改提示语→保存→刷新 | 刷新后仍是新值 | light-manual-params-save.png、light-manual-params-after-reload.png | 本树基础能力 |
| b3-B2 | 四-5 上传文件刷新仍在 | 不通过 | `/data/file` 传 txt→刷新 | 行内红「失败」、刷新后不在；同屏右上却弹「已上传 1 个文件」成功 Toast——假成功 | light-manual-file-uploaded.png、light-manual-file-after-reload.png | 跨路观察（b1 范围 base 版+1a 写边界）；严重，P-01 |
| b3-B3 | 四-5 看通知标已读 | 不通过 | `/notifications` 点单条；另轮点全部标读 | 徽标仍 25、蓝点仍在；全部标读出「当前版本暂未开放这个操作…」提示，未假成功 | light-manual-notification-read.png、light-manual-notification-mark-all.png | 跨路观察（b1 范围+1a 写边界），P-03 |
| b3-B4 | 四-6 日志/审计详情打码无查看明文 | 通过 | 复核 A1–A7/A14–A20 | 详情中文业务词；敏感字段打码；无查看明文；无删除日志入口 | light-login-log-detail.png、light-audit-detail-contact-masked.png、light-audit-detail-credential-masked.png、light-audit-detail-status.png | 本单核心通过 |
| b3-B5 | 四-6 定时任务记录 | 不适用 | 开 `/system/tasks` | b3 树为 base 旧版「任务中心」，有英文 token | light-manual-tasks.png | 跨路观察归 b4（P-08），不判 b3 |
| b3-B6 | 四-6 服务监控 | 不适用 | 开 `/system/monitor` | 404 页面不存在 | light-manual-monitor-unavailable.png | 属 b4 范围 |
| b3-B7 | 四-6 插件抽屉无上传启停 | 不适用 | 开 `/system/plugins` | base 旧版有「上传安装包/安装/升级」 | light-manual-plugins.png | 跨路观察归 b4（P-08），不判 b3 |

#### C. 人工验收四-1/四-2/四-4 轻量回归（重映射）

| 行 | 清单项 | 结果 | 操作步骤 | 实际结果 | 截图 | 归因/备注 |
| --- | --- | --- | --- | --- | --- | --- |
| b3-C1 | 附：全站壳/菜单/深色（支撑证据） | 通过 | 工作台/菜单/深浅切/`mock_fault=1` | 壳完整；深色三页可读；菜单确实无 b3 三项（既定 P-09） | light-regression-workbench.png、light-shell-menu-no-b3.png、dark-login-log.png、dark-online-users.png、dark-audit-log.png | 分单原表按「一-1」记录，汇总列为附加支撑证据；四-7 故障证据见 b3-A7 |
| b3-C2 | 四-2 部门（重映射，轻量） | 通过 | 开 `/system/dept` 点新建部门 | 列表正常、弹窗正常；未见新引入破坏 | light-regression-dept-create.png | 分单原表按「一-2」记录；轻量回归未跑完整保存刷新链 |
| b3-C3 | 四-2 岗位（重映射，轻量） | 通过 | 开 `/system/post` 点新建岗位 | 列表正常、弹窗正常 | light-regression-post-create.png | 分单原表按「一-3」记录 |
| b3-C4 | 四-2 字典（重映射，轻量） | 通过 | 开 `/data/dict` 点新建选项组 | 列表正常、弹窗正常 | light-regression-dict-create.png | 分单原表按「一-4」记录 |
| b3-C5 | 四-4 回收站（重映射，轻量） | 通过 | 开 `/system/recycle` 再返回部门 | 空态文案一字不差；无清空回收站；返回成功 | light-regression-recycle.png | 分单原表按「一-7」记录；空回收站下未重跑恢复/彻底删除链，矩阵按轻量口径 |
| b3-C6 | 四-1 工作台（重映射） | 通过 | 开 `/` 核对 | 页头/四卡/待办齐；无律所开通停用 | light-regression-workbench.png | 分单原表按清单第一节页面 8「企业 IT 工作台」记录（与人工验收四-8 Semi 用法非同一条，见第 3 节开头说明） |

### 3.4 b4 / PR #145（定时任务、服务监控、插件与系统版本）— 35 行（原 34 行 + manual3 1 行）

#### A. 本单范围

| 行 | 清单项 | 结果 | 操作步骤 | 实际结果 | 截图 | 归因/备注 |
| --- | --- | --- | --- | --- | --- | --- |
| b4-A1 | 15 任务：白话列表和状态 | 通过 | 直开 `/system/tasks` 核首屏刷新 | 10 秒看出只读页；白话名称/用途/周期/上次结果/状态齐；「备份数据库」标红上次执行失败；刷新正常 | light-tasks-list.png | 本单 |
| b4-A2 | 15 失败执行记录白话 | 通过 | 备份数据库行点「执行记录」 | 抽屉写清「卡在第三步：把打包好的备份写入备份存储」、失败原因白话、提示交运维 | light-tasks-runs-drawer.png | 本单 |
| b4-A3 | 15 无启停/立即执行/死信重放/密钥轮换 | 通过 | 扫页面与抽屉全部按钮 | 仅「刷新」和「执行记录」；抽屉仅关闭；无任何禁项入口 | light-tasks-list.png、light-tasks-runs-drawer.png | 本单 |
| b4-A4 | 16 监控：四卡与处理建议 | 通过 | 直开 `/system/monitor` | 数据库/缓存绿、队列黄、文件存储红；每卡白话摘要+处理建议+检查时间 | light-monitor-cards.png | 本单 |
| b4-A5 | 16 无处理入口无密集折线图 | 通过 | 扫按钮图形点刷新 | 仅刷新；无曲线图；刷新后正常 | light-monitor-cards.png | 本单 |
| b4-A6 | 17 插件版本：生产查看页首屏 | 通过 | 直开 `/system/plugins` | 页头副标题合规；唯一实心蓝主按钮「查看升级与新装插件说明」；生产提示横幅；版本 1.0.0 提示新版联系部署的人；4 插件中文名/用途/版本/底座范围/状态齐 | light-plugins-list.png | 本单 |
| b4-A7 | 17 升级新装说明抽屉 | 通过 | 点主按钮阅读后关闭 | 纯说明：升级/新装都联系部署的人；底栏仅关闭 | light-plugins-upgrade-guide.png | 本单 |
| b4-A8 | 17 单插件使用说明排版 | 通过 | 流程审批行点「使用说明」 | 标题/编号步骤/表格已渲染，无井号星号源码；底栏仅关闭 | light-plugins-guide-drawer.png | 本单 |
| b4-A9 | 17 `/system/update` 直址 | 通过 | 直开扫上传/升级/卸载/启停 | 与 `/system/plugins` 同一生产查看页；无任何禁项入口 | light-update-view.png | 本单；**即任务问的「插件/更新页核心是否真的没有启停上传升级」——b4 head 上确认没有** |
| b4-A10 | 15–17 深色关键页 | 通过 | 深色逐一开四页 | 四页深色可读、状态色可辨、无刺眼白底 | dark-tasks-list.png、dark-monitor-cards.png、dark-plugins-list.png、dark-update-view.png | 本单 |

#### S. 第二节 9–18 归属核对（b4 树）

| 行 | 清单项 | 结果 | 操作步骤 | 实际结果 | 截图 | 归因/备注 |
| --- | --- | --- | --- | --- | --- | --- |
| b4-S1 | 9 文件 | 不适用 | 核对范围 | 归 b1；b4 树仅 base 版，观察见 b4-B2 | light-file-uploaded.png | 不把 base 表现记为 b4 失败 |
| b4-S2 | 10 站内通知 | 不适用 | 核对范围 | 归 b1；观察见 b4-B3 | light-notification-opened.png | 同上 |
| b4-S3 | 11 外观 | 不适用 | 核对范围 | 归 b2；仅用 `/system/params` 覆盖四-5 参数 | light-params-saved.png | — |
| b4-S4 | 12 登录日志 | 不适用 | 核对范围 | 归 b3 | 无 | — |
| b4-S5 | 13 在线用户 | 不适用 | 核对范围 | 归 b3 | 无 | — |
| b4-S6 | 14 操作审计 | 不适用 | 核对范围 | 归 b3 | 无 | — |
| b4-S7 | 18 个人中心 | 不适用 | 核对范围 | 归 b2 | 无 | — |

#### B. 人工验收四-3/四-5/四-6

| 行 | 清单项 | 结果 | 操作步骤 | 实际结果 | 截图 | 归因/备注 |
| --- | --- | --- | --- | --- | --- | --- |
| b4-M3 | 四-3 空部门新建普通账号、刷新在、按部门筛到 | 通过 | 同 b1-M3 流程；部门 `m3-b4空部门`、称呼 `m3b4测试账号`、登录名 `m3b4test01` | 部门保存刷新仍在；空态文案正确；toast「已新建」行可见（截图同抓 toast 与列表行）；刷新后账号仍在；重新进入按部门筛选能筛到（详见 POINTTEST-supplement-manual3.md） | manual3/b4：同上 8 张（dept-create-form.png、dept-created.png、dept-persist-after-reload.png、user-empty-dept.png、user-create-form.png、user-created.png、user-persist-after-reload.png、user-filtered-by-dept.png） | manual3 补测 |
| b4-B1 | 四-5 普通参数刷新仍在 | 通过 | `/system/params` 改提示语→保存→刷新 | 「普通参数已保存」；刷新后仍新值 | light-params-saved.png、light-params-saved-reload.png | 本树基础能力 |
| b4-B2 | 四-5 上传文件刷新仍在 | 不通过 | `/data/file` 传 txt→刷新 | 行内红「失败」刷新后不在；同屏弹「已上传 1 个文件」假成功 Toast | light-file-uploaded.png、light-file-uploaded-reload.png | 跨路观察（b1+1a 写边界 403）；严重，P-01 |
| b4-B3 | 四-5 看通知标已读 | 不通过 | `/notifications` 点第一条→刷新 | 蓝点不消、徽标仍 25、刷新仍一样；单条标读失败被静默吞掉无下一步 | light-notification-opened.png、light-notification-after-reload.png | 跨路观察（b1+1a 写边界），P-03 |
| b4-B4 | 四-6 任务/监控/插件抽屉能看懂无启停 | 通过 | 复核 A1–A10 | 三项都看懂；任务失败白话卡点；监控四卡建议；插件说明排版仅关闭；无启停开关 | light-tasks-runs-drawer.png、light-monitor-cards.png、light-plugins-guide-drawer.png | 本单核心通过 |
| b4-B5 | 四-6 日志/审计打码 | 不适用 | 核对范围 | 归 b3，不复制 b3 结论 | 无 | 不假成功 |

#### C. 人工验收四-1/四-2/四-4/四-7 轻量回归（重映射）与通用状态

| 行 | 清单项 | 结果 | 操作步骤 | 实际结果 | 截图 | 归因/备注 |
| --- | --- | --- | --- | --- | --- | --- |
| b4-C1 | 附：全站壳（支撑证据） | 通过 | 一键进入看浅色壳切深色 | 菜单/铃铛/主题/头像/主内容齐；深浅可读 | light-workbench-shell.png、dark-tasks-list.png | 分单原表按「一-1」记录，汇总列为附加支撑证据 |
| b4-C2 | 菜单未挂 b4 页 | 仅记录 | 展开系统设置菜单 | 无 b4 四项入口，按直址进入 | light-menu-system-b4-absent.png | 既定收口事项 P-09 |
| b4-C3 | 四-7 故障弹窗与复制编号（重映射） | 通过 | `/system/user?mock_fault=1` 点复制读剪贴板 | 编号 MCP6FY 合规；**剪贴板精确逐字回读**「查询编号：MCP6FY。把查询编号告诉客服即可。」；无英文码 | light-users-system-fault.png、light-users-system-fault-copy.png | 分单原表按「一-1」故障行记录；弹窗与内联错误并存层次重复 P-05 |
| b4-C4 | 四-1 工作台（重映射） | 通过 | 开工作台核标题卡片主按钮 | 四卡整齐、待办在、无律所开通停用 | light-workbench-shell.png | 分单原表按清单第一节页面 8「企业 IT 工作台」记录（与人工验收四-8 Semi 用法非同一条，见第 3 节开头说明） |
| b4-C5 | 四-2 部门：搜索空态（重映射，附加证据） | 通过 | 搜「不存在b4」 | 原位空态+换词/清空出口 | light-dept-empty-search.png | 分单原表按「一-2」记录 |
| b4-C6 | 四-2 部门：新建编辑刷新在（重映射） | 通过 | 新建→刷新→编辑→刷新 | 两次刷新均在新值 | light-dept-created-reload.png、light-dept-edited-reload.png | 分单原表按「一-2」记录 |
| b4-C7 | 四-4 部门：删除确认进回收站（重映射） | 通过 | 更多→删除→确认 | 确认框白话「删除后会先进入回收站…」；确认后回收站可见 | light-dept-delete-confirm-visible.png、light-recycle-with-deleted-items.png | 分单原表按「一-2」删除行记录（早期动画前截图仅过程文件） |
| b4-C8 | 四-2 岗位：新建编辑刷新在（重映射） | 通过 | 新建→刷新→编辑→刷新 | 两次刷新均在新值 | light-post-created-reload.png、light-post-edited-reload.png | 分单原表按「一-3」记录 |
| b4-C9 | 四-4 岗位：删除确认进回收站（重映射） | 通过 | 更多→删除→确认 | 确认框含「如果只是不再使用，请用停用」；确认后回收站可见 | light-post-delete-confirm-visible.png、light-recycle-with-deleted-items.png | 分单原表按「一-3」删除行记录 |
| b4-C10 | 四-2 字典：新建组和项刷新在（重映射） | 通过 | 新建组+项→刷新重进 | 刷新仍在 | light-dict-created-reload.png | 分单原表按「一-4」记录；#141 已知未复测不记 |
| b4-C11 | 四-4 回收站：恢复/彻底删除（重映射） | 通过 | 恢复岗位一条、彻底删除部门一条 | 恢复普通确认；彻底删除红色危险确认无验证器；确认后消失；无清空回收站 | light-recycle-with-deleted-items.png、light-recycle-restore-confirm-visible.png、light-recycle-purge-confirm-visible.png、light-recycle-after-actions.png | 分单原表按「一-7」记录，全链符合清单 |
| b4-C12 | 四-8 Semi Design 2.104.0 官方用法（能看就记） | 仅记录 | 只读核 package.json | semi-ui/icons/illustrations/vite-plugin 均 2.104.0；页面使用 Semi Button/Table/SideSheet/Card/Tag 等组件 | 无 | 未做完整 Semi 官方用法审计，按任务书不单独判失败；分单原表按「Semi 版本核对」记录，汇总归人工验收四-8 |

---

## 4. 逐单简短结论（均非验收结论）

### b1 / PR #143 文件与站内通知
主要证据：上传/分段进度/失败重试取消/刷新持久/下载逐字一致 7 行全通过；通知列表标读刷新持久通过；深浅色、故障弹窗、回归全绿；manual3 四-3 通过。主要问题：铃铛弹层「全部标为已读」被 1a 写边界拦截 403 且 UX 弹的是系统故障窗而非「暂未开放」业务提示（部分通过，跨路既定事项 P-04，收口需核对 UX 口径）。未决/仅记录：文件页搜索空态主文案稍笼统（P-11 建议）；mock 分段速度快肉眼窗口短（P-11，人工验收建议用大文件）；复制文案在 b1 未能逐字回读（浏览器权限拒），仅有复制动作成功路径证据；未挂菜单既定（P-09）。**未发现 b1 阻断/严重新问题。**

### b2 / PR #144 外观与个人中心
主要证据：外观三项保存刷新持久、安全策略/凭证/开放接口三标签均不可保存、个人中心注销时限说明与全只读、无导出/改密/双因素入口、深浅色持久全通过；manual3 四-3 通过且表单有「真实登录方式还没接入」诚实提示。主要问题：个人中心手机号 `13800000001` 与邮箱 `admin@example.com` 明文无打码——**待裁决**（清单 18 验收原文未要求个人中心打码，打码要求写在 12/14 日志类条目；但派发重点提「敏感信息按要求打码」，需对照《产品界面总方案》裁决，P-02）。未决/仅记录：`pnpm dev -- --port` 端口参数未按预期传给 vite、起在 5173 的现象在 b2 有实测记录（P-10）；菜单未挂既定。其余不通过/部分行均为跨路 base 旧版观察，不伤 b2。**未发现 b2 阻断/严重问题。**

### b3 / PR #142 登录日志、在线用户、操作审计
主要证据：三页核心 20 行中 19 通过 1 不适用（筛选入口）；本人/全部两身份、白话改前改后、四类敏感信息打码含凭证 `[已打码]`、强制下线确认流（仅演示态、不验收真实吊销）全有证据；manual3 四-3 通过。主要问题：默认 mock 数据量不足——登录日志/审计默认不出分页、在线用户无空态入口，本轮靠浏览器会话内 MSW override 注入补验（演示数据覆盖不足，P-06 建议项）；在线用户页无筛选控件（清单原文未要求，派发口径待确认 P-07）。未决/仅记录：两个不通过行（文件上传假成功 P-01、通知标读无效 P-03）均属 b1/跨路写边界观察。**未发现 b3 核心阻断/严重新问题。**

### b4 / PR #145 定时任务、服务监控、插件与系统版本
主要证据：核心 10 行全部通过——任务白话失败卡点、监控四卡三色建议、插件生产查看页无任何启停/上传/在线升级/卸载/立即执行/死信重放/密钥轮换入口、说明抽屉排版无 md 源码、`/system/update` 同页、深浅色齐全；manual3 四-3 通过。**针对任务书重点追问「插件/更新页核心是否真的没有启停上传升级」：在 b4 head 上确认没有**（b2/b3 树见到的安装/升级入口是 base 改造前基底 P-08）。主要问题：无 b4 新增不通过项。未决/仅记录：mock 种子无普通操作可触发的空列表态（P-12）；故障弹窗与内联错误同屏层次重复（P-05 建议项）；菜单未挂既定。**未发现 b4 阻断/严重新问题。**

---

## 5. 问题总表（合并四单与 manual3，按严重度排序）

| 编号 | 严重度 | 问题 | 影响单/归因 | 证据 |
| --- | --- | --- | --- | --- |
| P-01 | **严重** | 文件上传实际失败且刷新后不存在，但同屏弹「已上传 1 个文件」成功 Toast，把未成功动作提示成成功。`POST /files` 被 1a 写边界 403 拦截，页面队列显示失败但成功计数 Toast 仍弹 | 跨路观察：b2/b3/b4 树 base 版文件页实测出现；b1 树 head 上文件上传走通未现此象。**归因 b1 文件页与 1a 写边界交叉**；不能误伤 b2/b3/b4，也不代表 b1 head 有此问题；b1 head 是否已消除该假成功路径需对照 b1 diff 确认（b1 报告未直接覆盖「写边界拦截下的 Toast 行为」用例） | b3 `light-manual-file-uploaded.png`+`light-manual-file-after-reload.png`；b4 `light-file-uploaded.png`+`light-file-uploaded-reload.png`；b2 `55-files-after-upload-light.png`+`56-files-upload-after-reload-light.png` |
| P-02 | 一般（**待裁决**） | 个人中心手机号/邮箱明文无打码。清单 18 验收原文（「能打开个人中心并看到注销时限说明；没有不核验就能导出个人信息」）**未要求打码**，打码要求写在清单 12/14 日志条目；但派发重点提「敏感信息按要求打码」。是否缺口需对照《产品界面总方案》由人裁决 | b2 本单 | b2 `21-profile-basic-light.png`、`72-profile-dark.png` |
| P-03 | 一般 | 通知标读跨路表现：b2/b3/b4 树 base 版点单条/全部标读均不生效、徽标恒 25；b4 树单条标读失败被静默吞掉无下一步；b3 树全部标读出「暂未开放」提示未假成功。**b1 树 head 上列表页标读走通且刷新持久**（mock 本地持久化不经被拦接口） | 跨路观察，归因 b1 范围 + 1a 写边界；不误伤 b2/b3/b4 | b4 `light-notification-opened.png`+`light-notification-after-reload.png`；b3 `light-manual-notification-read.png`+`light-manual-notification-mark-all.png`；b2 `59-notifications-after-reload-light.png` |
| P-04 | 一般（跨路既定/仅记录，按 b1 报告口径） | 铃铛弹层「全部标为已读」被 1a 写边界拦截 403，UX 弹系统故障窗（带查询编号）而非「暂未开放」业务提示——把写边界业务拒绝渲染成系统故障。任务书已写为跨路既定事项，记录即可；收口建议核对 UX 口径。b1 列表页标读不受此影响 | 跨路既定（1a 写边界）；b1 树观察到 | b1 `bell-markall-fault-dialog.png` |
| P-05 | 建议 | mock 5xx 时同屏出现全局故障弹窗与背后内联错误区，两处都有复制查询编号入口，层次重复（自动化首次误点后层被遮罩按钮）；真人可正常用弹窗复制 | 全站故障处理交叉观察（b4 记录；b1 报告同屏证据亦存在未单列） | b4 `light-users-system-fault.png`、`light-users-system-fault-copy.png` |
| P-06 | 建议 | b3 默认 mock 数据覆盖不足：日志/审计默认 6 条不出分页、在线用户恒 3 人无空态入口，本轮靠会话内 MSW override 注入补验（未改源码） | b3 演示数据层面，非功能失败 | b3 `light-login-log-pagination-page1.png`、`light-audit-log-pagination-page1.png`、`light-online-users-empty.png` |
| P-07 | 仅记录（口径待确认） | 在线用户页无筛选控件只有刷新；清单 13 原文未要求筛选，派发重点提到「筛选/刷新」 | b3 范围口径待确认，不判失败 | b3 `light-online-users-list.png` |
| P-08 | 仅记录（跨路观察） | b2/b3 树 base 版任务中心露英文 token（`user.export`/`done/error/exporting/queued`）；base 版插件页有「安装」「上传升级包/升级到 1.6.0」入口。**b4 head 上均已不存在**（b4-A3/A6/A9 通过），此仅为跨树基底观察，证明 b4 改造点真实存在 | 跨路观察归 b4 改造范围；不误伤 b2/b3 | b2 `60-tasks-light.png`、`61-plugins-light.png`、`62-update-light.png`；b3 `light-manual-tasks.png`、`light-manual-plugins.png` |
| P-09 | 仅记录（既定事项） | 四单页面均未挂总菜单，按直接地址进入 | 既定收口事项，不判任何一单失败 | b2 `30-menu-expanded-light.png`；b3 `light-shell-menu-no-b3.png`；b4 `light-menu-system-b4-absent.png` |
| P-10 | 仅记录（工具性） | 实测现象：`pnpm dev -- --port` 写法下端口参数未按预期传给 vite、进程起在默认 5173。b1（首次 `pnpm dev -- --port`）与 b2（首次 `pnpm dev -- --port 5321 --strictPort`）各有分单报告实测记录，均立即停掉自己起错的实例；此后 **b1 最终用 `pnpm dev --port 5311 --strictPort --host 127.0.0.1`（不带额外 `--`）固定成功，b2 改用 `node scripts/collect-plugin-pages.mjs && pnpm exec vite --port 5321 --strictPort`，b3/b4 自始至终直接使用 `pnpm exec vite` 方式启动、无踩坑记录**。dev 脚本原文为 `node scripts/collect-plugin-pages.mjs && vite`（其中无字面 `--`），本文不断言具体参数丢失机制，只记录「`pnpm dev -- --port` 参数未按预期生效」这一实测现象。若其他会话按文档用 `pnpm dev -- --port` 固定端口会落空 | 跨路工具性问题，非任何一路失败 | b1/b2 分单报告环境核验节 |
| P-11 | 仅记录 | b1 文件页搜索空态主文案「这里还没有内容」稍笼统（标题已能说明）；文件页 mock 分段快肉眼观察窗短 | b1 页面内建议，不影响通过 | b1 `files-search-empty-state.png` |
| P-12 | 仅记录 | b3/b4 只读页 mock 种子无普通操作可触发的空列表态；已覆盖失败任务/异常卡/5xx，未假造空态成功 | 演示数据覆盖限制，不判失败 | b4 `light-tasks-list.png` 等 |
| P-13 | 仅记录 | console 噪声：各树有预期内资源 500（有意 `mock_fault=1`）与 403（跨路写边界），无 pageerror | 预期测试噪声 | `b3-pointtest-results.json`、`pointtest-b4-results.json` |

manual3 补测报告自带 4 条「仅记录」（S-P1~S-P4：#141 未逐项复测、表单不收集密码/高危字段且明示未接登录、首轮脚本选择器工具问题已修正、测试数据只在浏览器会话内），均无新问题、不改变任何问题判定，详见 `POINTTEST-supplement-manual3.md` 第 3 节，此处不重复编号。

分单报告之间**未发现相互冲突的判定**；b1 与 b3/b4 对「通知标读」「文件上传」的描述差异均由「b1 树含 b1 head 修复、其他树为 base 基底」解释，已按跨路口径分列，未擅自合并裁决。

一处内部计数出入如实记录：POINTTEST-b1.md 第 5 节自称「共 29 行、C 节 8 行」，但其 C 节表格实际为 7 行（含账号管理附加行），全表实际 28 行；本汇总统一按实际行数（b1 原表 28 行），该出入不影响任何一行判定内容。

---

## 6. 截图与证据核查

核查方式：从四份 POINTTEST 报告与 manual3 补测报告抽取全部 `.png` 引用，逐一核对 `screenshots/` 下文件存在性（本返工轮重新核对）。

| 目录 | png 数 | 引用缺失 |
| --- | --- | --- |
| `screenshots/b1/` | 28 | 0 |
| `screenshots/b2/` | 58 | 0 |
| `screenshots/b3/` | 43（另有 `snapshots/` aria 快照目录） | 0 |
| `screenshots/b4/` | 38 | 0（报告中 `*-visible.png` 为 glob 表述非文件名，对应 `light-dept-delete-confirm-visible.png` 等实文件均存在） |
| `screenshots/manual3/b1` | 8 | 0 |
| `screenshots/manual3/b2` | 8 | 0 |
| `screenshots/manual3/b3` | 8 | 0 |
| `screenshots/manual3/b4` | 8 | 0 |
| **合计** | **199** | **0** |

manual3 四单文件名一致（每单 8 张）：`dept-create-form.png`、`dept-created.png`、`dept-persist-after-reload.png`、`user-empty-dept.png`、`user-create-form.png`、`user-created.png`、`user-persist-after-reload.png`、`user-filtered-by-dept.png`，已逐目录核对真实存在。

**证据缺口：0。** 未补造任何截图。b4 有 5 张过程文件（首轮动画前截图与 probe.png）分单报告已声明不作为判定证据。b1 `notifications-list-dark.png` 存在但未被报告索引引用（额外证据，非缺口）。机器记录原件：`b3-pointtest-results.json`、`b3-pointtest-supplement-results.json`、`pointtest-b4-results.json`、`b3-audit-credential-probe-results.json` 在任务目录；manual3 自动化脚本 `pwscripts/manual3.mjs` 在任务目录（不进仓）。

---

## 7. 服务与卫生收尾核查（本汇总轮只读复核）

| 项 | 结果 |
| --- | --- |
| 端口 5311（b1） | 无监听 ✓ |
| 端口 5321（b2） | 无监听 ✓ |
| 端口 5331（b3） | 无监听 ✓ |
| 端口 5341（b4） | 无监听 ✓ |
| 端口 5173（vite 默认） | 无监听 ✓ |
| `worktrees/b1` | HEAD = `e4f8f1f317543c6a1900e68585791e55f9a6181c` ✓；`git status --porcelain` 0 行 ✓ |
| `worktrees/b2` | HEAD = `ae5ca7b17897f3c73d6b97ee34c794f0d3c4af3f` ✓；porcelain 0 行 ✓ |
| `worktrees/b3` | HEAD = `1a62c52883ecfcc77709c7cf3784de641324fe4f` ✓；porcelain 0 行 ✓ |
| `worktrees/b4` | HEAD = `6d5c3f928c6aa88a070bfdc8feb83d148250f78f` ✓；porcelain 0 行 ✓ |

本任务（含 manual3 补测）全部点测服务均无残留监听、四个 worktree 均干净且 HEAD 仍为指定 SHA。未杀任何进程。其他会话的 19101/5199 端口进程属 `fe-batch1a-fix-1130` 与 b1 写稿会话，不属本任务，未动。点测浏览器 mock 存储中的回归测试数据只存在点测浏览器 profile 的 localStorage，不进仓、不影响其他路。

---

## 8. 收尾声明

**本文件未宣布最终验收通过；是否进入最终验收由人决定。**

本轮及本汇总未改代码、未提交、未推送、未合并、未发布、未出生产包、未改 PR 分支、未开新单、未使用 Cursor。
