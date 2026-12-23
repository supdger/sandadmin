# 根部 4 张 PR (#251/#268/#276/#258) Sonnet 5.6 返修后 Sol 终审与合入主干结果

- Sol 退出码：0
- Sol 审定顺序：MERGE_ORDER: NONE
- 实际合入主干：无
- 合入失败：无
- 跳过项：无

---

MERGE_ORDER: NONE

四个本地候选的完整提交 SHA 均与第 60/61 轮被退回的版本一致。以下结论来自本轮重新核对的 `origin/main...pr-<num>` 差异，基线为 `f362146d`。后端源码路径相对于 `server/plugin/sandadmin/src/`。

### #251（N01，`5b6c604d`）｜退回返修

- **原 P1 未闭环：卸载恢复仍可能错误结案。** `Module/Package/PackageExecutor.php:105–116` 在契约收集成功前写入 `unregistered`，失败后又在 `:125–152` 先恢复目录和账本，再撤销该标记。若目录已恢复、账本仍为 `uninstalled` 时进程退出，`Module/Package/PackageJournal.php:122–129,174–177` 会按卸载完成结案。即使日志仍待恢复，`PackageExecutor.php:169,200–214` 和 `tools/package-ops:308–316` 也可能返回成功。**返修验收** 在首次补偿前持久化回滚方向，契约收集通过后才持久化卸载决定并清理备份。覆盖标记写入失败、恢复目录后进程退出和重复恢复，确认未结案时 CLI 非零退出，结案后目录、`state` 和 `desired_state` 一致。
- **原 P1 未闭环：有历史插件的库仍无法完整降到 `0040`。** 双库 `backfill/legacy_plugin_state_to_enabled.sql:9–15` 将旧 `installed` 转成 `enabled`，`0081_add_plugin_state_check.down.sql:5–6` 只删除新约束，`0041_drop_plugin_state_check.down.sql:5–6` 恢复的旧约束会拒绝 `enabled`。**返修验收** 对可逆状态按持久记录逆向转换，在第一步回退前拒绝旧结构无法表示的状态。PG 和 MySQL 均用历史插件数据跑通 `0040 → 0104 → 0040 → 0104`。
- **单独合入会阻断首装和重装后的正常使用。** `Module/Package/DbalPluginRegistry.php:68–107` 将插件装成 `disabled`，`Infra/Db/Connection/PluginExecutionScope.php:215–222` 要求 `enabled`，但 `Http/PackageController.php:28–48` 和 `tools/package-ops:165` 尚无启用入口。**返修验收** 在同一可合入候选接通受控启用，双库验证首装和保留数据重装后均可由授权用户启用，未授权操作被拒绝。
- **已闭环项保持有效。** 旧状态回填、升级保留实际与期望状态、对象标识尾空格及外键支撑索引已复核。见 `Infra/Migration/MigrationRunner.php:682–685,752–755`、`Module/Package/DbalPluginRegistry.php:68–91` 和双库 `0078_create_plugin_object.sql:21–31`、`0083_add_plugin_object_request_index.sql:5–6`。

### #268（S07，`67c98cb1`）｜退回返修

- **原 P1 未闭环：仍生效的宿主权限无法通过角色保存撤销。** `Module/Org/RoleService.php:377–398` 把权限树外的旧码重新写回，再撤销旧会话。`system:file:cleanup` 仍由 `Contract/Generated/PermissionRegistry.php:37,76` 定义，并由 `Application/File/FileHttp.php:224–241` 实际检查，因此角色持有人重登后仍获授权。显式提交已有树外码也会通过 `RoleService.php:568–579`，并跳过 `:345–348` 的授予者权限检查。
- **最小返修与验收。** 按契约来源识别宿主权限和历史插件授权，同时修正自动保留与显式提交路径。验证保存空清单后旧会话失效、重登失去 `system:file:cleanup`、显式提交无法保住该码，且停用插件的合法历史授权仍保留。该分支已删除访问旧 AI 页面的宿主 E2E，整合时保留这部分删改。

### #276（N10，`a319709c`）｜退回返修

- **冻结 SQL 核验通过。** PostgreSQL 和 MySQL 的 `0015–0040` 各 52 份升级及回退 SQL，共 **104 份**，路径与 Git blob 均与主干一致。
- **原 P1 未闭环：接入 `0041+` 后，合法账本仍会被判为丢账。** `Infra/Migration/MigrationRunner.php:492–508` 跳过退役版本，`Infra/Migration/LedgerConsistency.php:63–85` 仍按完整目录检查前缀。运行候选的实际账本校验代码，`0014` 账本追加合法 `0041` 后从零条问题变为 27 条。`Infra/Health/ReadinessChecker.php:176–185,205–208` 会判未就绪，`MigrationRunner.php:1021–1032` 会阻断后续迁移。`MigrationRunner.php:1323–1343` 重建恢复计划时也会插回退役版本。候选已在 `:187–203` 拦截退役版本的 down 操作。
- **最小返修与验收。** 让执行、账本连续性、就绪和恢复重建共用退役规则，保留历史账本的 checksum 校验和全部冻结 SQL。双库覆盖空库、`0014`、部分历史区间、完整 `0040` 升到 `0041/0042`，再验后续升级、就绪、跨段中断恢复及允许范围内的回退。
- **整合时还有权限与 E2E 缺口。** `Module/Org/RoleService.php:377–390` 把 `PermissionRegistry::CODES` 当作宿主专属集合，但 `Contract/Build/ContractBuild.php:113–123,334–360` 同时收集宿主与落盘插件的权限。停用插件的树外授权因此可能被误删。按来源分类，并覆盖停用插件片段仍在时的角色保存。同步清理 `admin-web/e2e/sandai-fixture.ts:327–329,452–458` 对已删除工作台及供应商入口的访问。

### #258（N05，`c366b84b`）｜退回返修

- **原 P1 未闭环：正式编译包仍缺激活装配。** `tools/build-release.sh:55,69,220–235,248` 导出源码、标记 `compiled` 后打包，未生成、签署或激活装配。`Bootstrap/ExecutionAssemblyGuard.php:24–29` 进入 `Bootstrap/ContractIntegrityGuard.php:44–80` 后会因缺少随包 `current.json` 拒启。`server/support/bootstrap.php:142–154` 和 `Http/ReadinessProbe.php:33–43` 已接到同一进程代次。**返修验收** 在正式打包入口完成源码剔除和配置落位后，生成并签署装配，再原子激活。用正式制品启动和重启 Worker，确认路由、执行目录和就绪响应使用同一代次。
- **装配校验还有两处阻断。** `Bootstrap/ContractIntegrityGuard.php:26–32` 挂载后仍调用 `Contract/GeneratedIntegrity.php:44–49`，经 `Contract/SourceHash.php:132–148` 扫描全部插件片段，与 `Contract/Build/AssemblyBuilder.php:66–67,109` 的受管集合口径不同。`Contract/Build/AssemblyPluginSetProvider.php:23–28` 又只查 `installed`，接入 #251 的七态账本后，非空装配会在 `AssemblyManifest.php:547–562` 被错误拒绝。**返修验收** 统一使用权威受管集合校验，双库覆盖已有插件、停用插件、额外未纳管片段留存及 Worker 重启，确认未纳管入口不注册。

**组合预检。** #251 与 #276 在双库 `schema-contract.json` 和 `MigrationRunnerTest.php` 冲突。#268 与 #276 在权威 OpenAPI、`RoleService.php` 和工作台代码冲突。#258 与 #268、#276 均有生成物冲突。调换合入顺序无法消除这些冲突，返修后须在组合候选上统一生成契约并重跑门禁。

**验证范围。** 四组三点差异的 `git diff --check` 均通过，163 个变更 PHP 文件及入口通过语法检查，`./repo` 工作树干净。本轮未运行正式构建、真库迁移或 Worker 启动，也未提交、合入或部署。GitHub 查询无法连接，权限提升请求失败，远端最新 SHA 和 CI 状态未复核。

**模型实记。** 主 Agent 为 `gpt-6.2-sol / high / openai`。子任务 `pr251`、`pr268`、`pr276`、`pr258` 均请求继承主 Agent 配置，四项实记均为 `gpt-6.2-sol / high / openai`。
=== RUN COMPLETE ===
