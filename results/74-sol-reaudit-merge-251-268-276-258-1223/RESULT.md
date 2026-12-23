# 根部核心 PR #251/#268/#276/#258 Sol 终审与合入主干结果

- Sol 退出码：0
- Sol 审定顺序：MERGE_ORDER: NONE
- 实际合入主干：无
- 合入失败：无
- 跳过项：无

---

MERGE_ORDER: NONE

**#251 退回（P1）** `8ad9fba4d1a1aef332a5f786b33fbb8bdf4b7ea3`

- `server/plugin/sandadmin/src/Module/Package/PackageJournal.php:126–188` 将旧版 `unregistered` 日志误判为回滚。恢复目录后，即使旧日志没有账本快照也会结案，留下目录存在、账本仍为 `uninstalled` 的状态。
- `server/plugin/sandadmin/src/Module/Package/PackageExecutor.php:102–118,161–164` 的卸载与恢复缺少互斥。恢复可以在卸载写账前还原目录并关闭日志，卸载随后仍写入 `uninstalled`。
- `server/plugin/sandadmin/src/Module/Package/DbalPluginRegistry.php:53–85` 将首装和重装记为 `disabled`，执行只接受 `enabled`，当前主干没有可达的后端启用入口。双库 `0001–0104` 账本清单与 SQL 摘要一致，降回 `0040` 的状态预检、逆回填与两态约束已接入。

**#268 退回（P1）** `9a10a7ed30aae4ae056c50edb9b6608d1ef7e29b`

- `server/plugin/sandadmin/src/Module/Org/RoleService.php:343–395,568–579` 的自动保留集已排除现有宿主权限，但显式提交仍可携带已有的树外宿主权限码，并跳过操作者权限检查。版本与旧授权都在事务外读取，事务内无版本条件，导致并发保存可恢复刚被撤销的权限。
- 候选前端生产源码未检出 SandAI 引用。合入后，主干 `admin-web/e2e/acceptance/specs/11-ai-stream-optional.spec.ts:12–30` 的默认冒烟仍会打开已删除的 `/ai/workbench` 并断言内置页面。

**#276 退回（P1）** `8fe9421fd109c6c088849d7acf441a1d193cd3f6`

- `server/plugin/sandadmin/src/Infra/Migration/MigrationRunner.php:1273–1275,1320` 在匹配历史计划前先用新结构清单摘要验证旧意图。PostgreSQL 和 MySQL 的清单摘要均已变化，升级前留下的开放意图无法结案，升级又被第 101 行挡住。
- 两库 104 份历史 SQL 已逐字节核对一致。执行、账本连续性检查和新批次恢复已共用退役规则。合入后也会触发 #268 所述的主干冒烟失败。

**#258 退回（P1）** `e7494ec9ecf7b9168b3b073c3326ea4fe789fc3c`

- `tools/build-release.sh:146–148,271–279` 已原子激活 `current.json`，并在归档前复核签名与摘要，但正式入口固定生成零插件装配。`server/plugin/sandadmin/src/Contract/Build/AssemblyManifest.php:547–563` 在装配与安装账本集合不一致时拒启，已有插件的实例无法用该制品升级。
- `server/plugin/sandadmin/src/Contract/Build/AssemblyPublishLease.php:32–38,198–205` 创建 `0700` 的 `.publish`，`tools/build-release.sh:294–295` 将其打入归档。解包属主与服务账号不同时，启动期递归读取配置可因权限失败。
- `tools/contract-build:195–205` 要求构建进程读取签名私钥本体，与 `server/plugin/sandadmin/docs/plugin-signing-keys.md:94–100` 的离线保管和签名接口要求冲突。整包回退仍由外层部署指针切换。

基线为本地 `origin/main` 的 `2e6c6db8ccbe6ea9fdffa2cd1e4782d60b6fb554`。四张 PR 单独与该基线均无直接文本冲突，各自存在 P1。工作树保持干净。本轮完成只读差异与源码核验，未实跑双库迁移、浏览器验收或正式出包。

主 Agent 实际记录为 `gpt-6.2-sol / high / openai`。子任务 `audit251`、`audit268`、`audit276`、`audit258` 均请求继承父配置。前三项记录证实同一配置，`audit258` 的脚本只返回根任务记录，独立配置未证实。
=== RUN COMPLETE ===
