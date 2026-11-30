# fe-batch1b-b1-1130

模型：swe-2-1-high。全新会话、独立工作目录。

按技术总监 2026-11-30 裁定：原 fe-batch1b-1129（后 10 项挤在一个对话）在尚未改页面代码时已停掉，拆成 4 路并行。本路只做下列指定条目，不要越界做其他组的页面。

从 `83ba2276b67d7b3ca1ad100f5b8f605f3ef22e7d` / 远程 `feat/fe-batch1a-1129`（即 PR https://github.com/supdger/sandadmin/pull/141 的分支）拉自己的新分支（建议分支名：`feat/fe-batch1b-b1-1130`）。不要复用分支 `feat/fe-batch1b-1129`。不要从 main 另起一套壳。不要用 1a、1b、点测的旧工作树。

开未合并修复单，base 对着 `feat/fe-batch1a-1129`（即 PR #141 的分支），不要对着 main。不合不发布；不做生产包；不要合并。交技术总监验收。不要改冻结项，不要另造计划外任务，不要改产品稿、范围稿、技术稿和本清单击。不要改仓库设置。

## 依据

以更新后的《sandadmin 1.x 第一批可先做页面》全文为准，不要只凭本任务书或他人摘要发挥。清单全文已放在本任务目录，开工前先核哈希：

- 源文件：`/Users/supdger/agent-work/grokbot/pm-1x-product-ui-scheme-1128/1x-第一批可先做页面-1129.md`
- 本目录副本：`1x-第一批可先做页面-1129.md`
- 18444 字节，SHA-256 `e197b1ff47120310ab779ba1b4528e33b7648f18a682b5f8b0d27392e43c324e`

做什么、不要做什么、验收看什么，以清单第二节对应条目和第三、四节为准。本目录另有官方 1b 任务书与派活说明副本，口径冲突时以本任务书（总监最新裁定）和清单击为准。

## 本路范围（b1：第 9、10 项）

只做清单第二节这两项，须按各条做完：

9. 文件
10. 站内通知

文件归属（各管自己的页面和自己新建的路由模块、mock、文案文件）：

- 只改 `web/src/pages/data` 下与文件直接相关的 `FilesPage.tsx`、`FilesPage.test.tsx`、`FileThumb.tsx`、`fileActions.ts`
- 以及 `web/src/pages/personal/NotificationsPage.tsx`、`NotificationsPage.test.tsx`
- 已有语言包 `files.ts`、`notifications.ts` 可改

不要动同目录里的字典、公告、Profile/待办，也不要动 data 目录里可能共用的 `format.ts`、`RichTextEditor`、hooks。不要做第 11–18 项，那些由 b2/b3/b4 负责。

## 四路都不要并行改这些总入口

现有路由模块已用 glob 自动加载，新模块、新 mock、新语言包放进既定目录即可被捡到。不要改：

- `web/src/routes/paths.ts`、`web/src/routes/index.tsx`
- 已有 `modules/system.tsx`、`personal.tsx`、`data.tsx`、`shell.tsx` 及其他已有路由模块
- `web/src/mocks/handlers/adminMenus.ts`、`index.ts`、`_batch1aWriteBoundary.ts`
- `web/src/layouts/menuTree.tsx` 及总菜单相关布局组件
- 公共语言包 `common.ts`、`shell.ts`，以及其他组的语言包
- 共用 mock：`personal.ts`、`data.ts` 不要并行改；缺模拟数据就新建自己的 handler 文件

新页面的路径常量写在自己的路由模块里（或新建 `paths-b1.ts`），不要改总表。已有路由的页面只改页面本身，不要改已有路由模块。写边界新增写到自己的 `_batch1b-b1-writeBoundary.ts`，不要改 1a 那份。菜单先不挂，页面用直接地址进，方便点验。

## Semi（必须执行，不是建议）

- 写 Semi 组件时，接到现在做页面的工具里用官方 MCP 和 Skills（https://semi.design/zh-CN/start/mcp-skills）。
- 按已定版本 Semi Design 2.104.0 查文档和推荐写法；查询时带版本号 2.104.0，不要用默认版或其他版本。
- 官方 Skills 已在本机：`/Users/supdger/.shared-skills/semi-ui-skills`（目录存在，内有 `SKILL.md`、`BEST_PRACTICES.md`、`WORKFLOWS.md`）。
- MCP 用 `@douyinfe/semi-mcp`。
- 注意：即使 `--permission-mode dangerous`，Semi 的 `mcp_call_tool` 仍可能因需确认被拒；被拒就改用命令行/已有 Skills 继续改文件，不要死等。
- 它们只帮把组件写对，不能替代已定的页面结构、文案和操作流程；和官方示例不一致时，以《产品界面总方案》为准。

## 共同约束

- 只用模拟数据把结构和操作流程走通；本页新建、编辑、保存、删除后刷新还在，不能只做点不动的静图。
- 进入后台：只用非生产包的「一键进入」或前端模拟已登录。在本工作树 `web/` 下执行 `pnpm install --frozen-lockfile && pnpm dev`，打开 `http://127.0.0.1:<Vite端口>/login?dev=1`，不填口令。不接真实登录、找回、验证器、恢复码，不接会话 12 小时 / 空闲 30 分钟到期提示和「继续工作」。
- 不做真实登录链、不做「待确认」整页、不做高危再验证的提交，也不要把这些做成「已经可以真用」或「已经执行成功」。清单第三节列出的条目本批一律不提交。第三节不进本批。
- 不做进销存，不画律序桌面端，不画 SandAI 内部页，不把工作流插件的办理、减签、并行做进来。
- 界面铁律：Semi Design 2.104.0、主色默认蓝、浅色和深色都要能看、页头左边标题加一句白话说明、全页只有一个实心蓝主按钮、10 秒内知道这页干什么、空/加载/失败都在原位并给出下一步、不露出英文标识或技术编号。系统故障弹窗一律用已定文案和「查询编号」规则（6 位，字符集为数字 2–9 与大写字母 A–Z，去掉 I、L、O，即去掉 0/O/1/I/L；按钮「复制查询编号」；复制内容只含「查询编号：7K2M9C。把查询编号告诉客服即可。」）。

## 验收与收口

- 清单第四节第 5、6 条不要求本路单独做完（它们跨组）；先按本路各条「验收看什么」做完，且不要改坏 1a 已做的页。
- 总菜单、总路径表、写边界收口等 4 个单都开出来后，由技术总监另派一次。不要现在先改那三处，也不要让本路做完就去改。
- 交验时工作树干净；只开未合并单，交总监验收。不合不发布。
