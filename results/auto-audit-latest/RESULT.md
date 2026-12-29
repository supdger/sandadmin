# 本机自动巡检审合最新快照

- 更新时间：2026-12-29 11:16:26 EST
- 本轮合入主干：#250(Sol) #254(Sol)
- 本轮退回/未合：#260(Sol_reject)

## Sol 批次 (250 254 260)
- 审定顺序：MERGE_ORDER: 250 254

MERGE_ORDER: 250 254

以本地 `origin/main` `32fd9a8` 为基线，逐步模拟了全部 6 种合并排列。`250 → 254` 和 `254 → 250` 均无冲突，最终 Git 树相同。加入 #260 后，没有能无冲突合入三个 PR 的顺序。审查未修改 `./repo`，未重跑双库、构建或部署测试。

- **#250 `5981b97`｜通过。** 核对了 sudo 的会话绑定与限流、组织权限边界、MCP 高危操作门禁和双库迁移配对。未发现 P0/P1 阻断。有一项 P2 并发风险：角色删除与用户更新的加锁顺序相反，可能导致其中一个事务被数据库中止。修复验收以双库并发测试确认事务原子性且无未处理死锁。[RoleService.php:208](https://github.com/supdger/sandadmin/blob/5981b97/server/plugin/sandadmin/src/Module/Org/RoleService.php#L208) · [UserService.php:190](https://github.com/supdger/sandadmin/blob/5981b97/server/plugin/sandadmin/src/Module/Org/UserService.php#L190)
- **#254 `9263c63`｜通过。** 核对了 `KernelApp` 启动入口、装配验签和路径限制、Worker 快照冻结，以及发布脚本保留启动入口的逻辑。变更涉及的 37 个 PHP/CLI 文件及发布脚本通过语法检查，未发现 P0/P1 阻断。
- **#260 `a5e43af`｜不通过。** 有三项 P1 和一项累计合入阻断。

  1. **插件迁移被静默跳过。** 生产工厂传入空迁移端口，含迁移的安装或升级仍可报告成功。最低验收是通过生产工厂在 PostgreSQL 和 MySQL 验证真实迁移、对象所有权和失败恢复，缺少迁移实现时必须拒绝执行。[LifecycleExecutorFactory.php:72](https://github.com/supdger/sandadmin/blob/a5e43af/server/plugin/sandadmin/src/Module/Lifecycle/LifecycleExecutorFactory.php#L72) · [PackageExecutor.php:1358](https://github.com/supdger/sandadmin/blob/a5e43af/server/plugin/sandadmin/src/Module/Package/PackageExecutor.php#L1358)
  2. **失去租约的 Worker 仍可回滚共享状态。** 异常分支仍能恢复文件并覆盖插件账本。最低验收是用两个 Worker 验证租约接管，确认旧 Worker 失租后无法再修改文件、发布指针和账本。[PackageExecutor.php:1467](https://github.com/supdger/sandadmin/blob/a5e43af/server/plugin/sandadmin/src/Module/Package/PackageExecutor.php#L1467) · [PackageExecutor.php:1588](https://github.com/supdger/sandadmin/blob/a5e43af/server/plugin/sandadmin/src/Module/Package/PackageExecutor.php#L1588) · [PackageExecutor.php:1613](https://github.com/supdger/sandadmin/blob/a5e43af/server/plugin/sandadmin/src/Module/Package/PackageExecutor.php#L1613)
  3. **装配无法原子发布或回退。** 候选构建直接写当前生成物，激活和回退只更新进程内状态。最低验收是候选构建期间保持当前制品可用，发布时原子切换，失败或进程重启后可核验并恢复实际制品。[ContractBuild.php:236](https://github.com/supdger/sandadmin/blob/a5e43af/server/plugin/sandadmin/src/Contract/Build/ContractBuild.php#L236) · [ContractAssemblyPort.php:92](https://github.com/supdger/sandadmin/blob/a5e43af/server/plugin/sandadmin/src/Module/Package/ContractAssemblyPort.php#L92)
  4. **累计合入有 13 个冲突文件，双方还占用了双库宿主迁移编号 `0041`。** 最低验收是在 #250、#254 合入后的基线上消除全部冲突，保留已合入的 `0041`，为后续迁移分配连续且唯一的编号，重生成两库结构契约，并通过双库升级、回退、再升级验证。[BuildKind.php:21](https://github.com/supdger/sandadmin/blob/a5e43af/server/plugin/sandadmin/src/Infra/BuildKind.php#L21) · [PluginsPage.tsx:282](https://github.com/supdger/sandadmin/blob/a5e43af/admin-web/src/pages/system/plugins/PluginsPage.tsx#L282) · [PostgreSQL 结构契约:2177](https://github.com/supdger/sandadmin/blob/a5e43af/server/plugin/sandadmin/database/migrations/schema-contract.json#L2177) · [MySQL 结构契约:1832](https://github.com/supdger/sandadmin/blob/a5e43af/server/plugin/sandadmin/database/migrations/mysql/schema-contract.json#L1832)

模型记录（请求与实际一致）  
主 Agent `gpt-6.2-sol / high / openai`。子任务 #250 审查、#254 审查和累计合并验证均为 `gpt-6.1-sol / high / openai`，#260 审查为 `gpt-6-astra / medium / openai`。

=== RUN COMPLETE ===
