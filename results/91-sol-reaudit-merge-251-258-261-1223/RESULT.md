# 核心三连 PR #251/#258/#261 Sol 终审与合入主干结果（第 91 批）

- Sol 退出码：0
- Sol 审定顺序：MERGE_ORDER: NONE
- 实际合入主干：无
- 合入失败：无
- 跳过项：无

---

MERGE_ORDER: NONE

以含 #268 的 `origin/main@a090a06` 为基线，核对了三个 PR 的三点差异、头提交源码和只读三方合并结果。#251、#258 单独合入时无 Git 冲突，但均有 P1。#261 与当前主干有两处内容冲突。

### #251 · `b008782` · CI 9/9

- **P1｜旧卸载日志仍可误删重装目录。** `PackageJournal.php:138–147` 根据旧 `committed` 日志删除当前同名目录，未核对安装代次。`PackageExecutor.php:129–135` 在提交卸载后清理失败会留下日志，而 `:460–470` 仍允许重装。最低验收是在提交卸载后注入清理故障，经真实 CLI 重装，再连续执行两次恢复，确认新目录、版本、manifest、账本状态及执行资格均保持。旧回滚快照也不得覆盖新代账本。
- **生命周期入口未达标。** `DbalPluginRegistry.php:69–93` 和 `contract/openapi.yaml:159` 将首装、重装直接落到 `enabled`。最低验收是从正式入口分别完成首装和重装，观察到 `disabled`，再经可调用的启用入口进入 `enabled`。
- **通过。** #268 的 AI 清退完整保留，单独合入无契约冲突。PG 和 MySQL 的 `0015–0040` 共 104 份正向及回退迁移，文件内容零变化。[PR #251](https://github.com/supdger/sandadmin/pull/251)

### #258 · `8ac974a` · CI 10/10

- **P1｜正式发行仍固定零插件。** `tools/build-release.sh:167–168` 固定 `host_baseline`，`AssemblyConfig.php:47–48` 明确拒绝该模式下的非空插件集合。最低验收是从正式发行入口产出含受管插件的签名归档，解压后用匹配账本启动和重启，核对插件路由与就绪检查指向同一代次。
- **P1｜并发升级可破坏已激活代次。** `tools/contract-build:276–291` 在取得发布租约前覆盖共享产物，`:341–344` 在激活失败后可恢复旧快照，覆盖另一进程刚激活的产物。最低验收是双升级竞争中失败方退出后，成功代次仍能完整验签并重启。
- **P1｜验签前可加载装配目录中的 PHP。** `server/support/bootstrap.php:65` 在 `:102–138` 启动守卫前加载配置，锁定版本的 Webman 主进程也会提前扫描配置树。最低验收是实际启动主进程和 worker，确认候选、历史及现役装配中的未登记 PHP 均不会被执行。
- **通过。** #268 的 AI 清退和契约保留。`.publish` 有删除、归档前检查及归档排除。正式构建支持外部签名命令，签名结果进入受信验签链。[PR #258](https://github.com/supdger/sandadmin/pull/258)

### #261 · `3aeea1b` · 头提交检查 10/10

- **合并阻断。** `server/plugin/sandadmin/bin/migrate.php:17–32` 和 `server/plugin/sandadmin/src/Http/BizKernel.php:118、172–178` 与当前主干冲突。最低验收是基于 `a090a06` 解决冲突，保留外置 `.env` 加载、主干的主体注入及错误响应、#261 的鉴权读主路径，并在新头提交上重跑门禁。当前全绿记录对应分支头。
- **源码与测试断言已核对。** 外置 `.env` 已贯通发布入口和独立迁移入口，失锁断言限定为连接故障，会话与授权绑定主库，副本连接故障回退主库，超预算停止主进程，Windows 外置路径采用绝对路径及数组参数，`--reconfigure` 支持同库更换账号。Windows 本轮未实跑。
- **物理释放证据有限。** `ProcessDatabase.php:473–490` 已作废 DBAL 语句和结果的租约，但 `ProcessPdoConnection.php:142–145` 仍能返回原生 PDO。要确认物理会话彻底释放，最低验收是在 PG 和 MySQL 注入回滚失败、保留外部引用，并从独立连接确认旧服务端会话消失。[PR #261](https://github.com/supdger/sandadmin/pull/261)

**换序无法绕过冲突。** #251 与 #258 任一先合，另一张都有 24 个生成文件冲突，例如 `admin-web/src/api/v1/contract.generated.ts:4`。合并契约后须重新生成并通过 `contract-build --check`。同时，#258 的 `AssemblyPluginSetProvider.php:62` 仍筛选 `installed`，而 #251 会将旧状态迁成 `enabled`。最低验收是双库迁移后，装配构建和启动校验均能识别已启用插件。若 #258 先合，#261 还会在 `tools/build-release.sh:71–80` 冲突。

本轮只读，仓库状态和四个引用核对前后一致。未重跑构建或运行测试，未提交、合并或部署。

模型记录。主 Agent 为 `gpt-6.2-sol / high / openai`。子任务 `solhigh__pr251`、`solhigh__pr258`、`solhigh__pr261`、`solhigh__merge_order` 均请求 `gpt-6.1-sol / high`，实际均为 `gpt-6.1-sol / high / openai`。
=== RUN COMPLETE ===
