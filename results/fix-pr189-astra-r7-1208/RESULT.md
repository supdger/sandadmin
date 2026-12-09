已修复并普通推送 `supdger/sandadmin` 的 `feat/step2-unified-1208`，新提交 `153f7b38`（基于 `17b09156`，未 force push）。
独立终审结论 PASS：整份 `PluginExecutionCatalog` 替换、启动前预绑恶意账本/目录/任务工厂、绕过宿主直接调用 scope 均 fail-closed。
指定验证通过：`tools/pre-merge.sh --fast`、连接注册表 42 个单测、PG15 集成 5/5、`python3 tools/naming_check.py code`。

## 交付内容

- 仓库：`supdger/sandadmin`
- 分支：`feat/step2-unified-1208`（PR #189）
- 提交：`153f7b38 fix(step2): 冻结插件执行装配并收口身份签发`
- 推送：`git push origin feat/step2-unified-1208` 已执行，远端 `17b09156..153f7b38` 正常快进；未新建 PR、未合并 PR、未 force push。
- 工作区最终状态：与 `origin/feat/step2-unified-1208` 一致，无未提交改动。

## 修复要点

1. `PluginExecutionCatalog` 固定宿主装配：
   - `ConnectionRegistry` 对插件执行登记表做首次绑定冻结。
   - 同一实例或内容完全一致的防御性副本可回落到冻结实例；替换整份、改写 handler、扩写路由均当场抛 `ConnectionAccessException`。
   - `BizKernel::fromRegistry()` / `fromConnection()` 及 HTTP/File 手工装配路径都会经冻结登记表解析，不再允许调用方换表。

2. `PluginExecutionScope` 身份签发边界重写：
   - 删除票据方案和通用 `dispatch(callable)` 攻击面；不再存在“任意回调换插件身份”的方法级入口。
   - 只保留 HTTP/File/Task 三个类型化入口：HTTP 按冻结目录反查并调用登记控制器；File 只执行冻结目录里的登记回调；Task 只从冻结宿主任务工厂解析登记处理器。
   - 三个入口恢复受信任调度方检查；普通“偷到 scope 直接调用”会拒绝。调用栈检查只作纵深，主防线是类型化输入槽加启动期冻结。

3. 启动期强制冻结：
   - `server/support/bootstrap.php` 在插件 autoload/bootstrap 可执行前调用 `freezeHostExecutionAssembly()`。
   - 首次冻结时若 scope/catalog/factory 任一已被预绑定，立即拒绝启动；首次成功绑定宿主真实装配后才允许后续幂等核验。
   - 装配来源固定为宿主权威来源：`DbalPluginRegistry`、契约产物 + 宿主 `file.plugin_file_usages`、宿主 memoize 任务工厂。

4. 测试补齐：
   - 单测覆盖替换整份 catalog、扩写路由、相同内容副本回落、启动冻结后恶意预绑、预绑 ledger/catalog/factory、偷 scope 直接调用、伪造调用栈后的能力边界、bootstrap 冻结位置契约。
   - PG15 真库集成覆盖“替换整份 `PluginExecutionCatalog` 试图让未登记控制器拿插件连接 -> 拒绝且不进入插件执行域”。

## 验证证据

- `cd server && vendor/bin/phpunit tests/Unit/Infra/Db/Connection/ConnectionRegistryTest.php`：OK，42 tests / 194 assertions。
- `cd server && vendor/bin/phpunit --testsuite unit`：OK，1616 tests / 10087 assertions；仅有 5 个既有 PHPUnit deprecation。
- `cd server && SAND_TEST_DB_URL='pgsql://postgres:gate_test_pw@127.0.0.1:15432/sand_test' vendor/bin/phpunit tests/Integration/Infra/Db/ConnectionRegistryIntegrationTest.php`：OK，5 tests / 137 assertions。
- `python3 tools/naming_check.py code`：exit 0，无 FAIL。
- `bash tools/pre-merge.sh --fast`：exit 0，全部门禁通过。期间曾遇到 `web/` 既有 vitest 并行 flaky，单跑通过且最终完整快档通过；本次未改 `web/`。
- 独立验收子代理终验：PASS；前两轮 PoC 攻击链（偷 ticket/通用 dispatch、预绑恶意 catalog/factory/ledger、偷 scope 直接调用、未登记 controller/handler 获取 victim plugin 身份）均闭环。

## 变更文件

- `server/src/Infra/Db/Connection/ConnectionRegistry.php`
- `server/src/Infra/Db/Connection/PluginExecutionScope.php`
- `server/src/Infra/Db/Connection/PluginConnectionIdentity.php`
- `server/src/Application/Plugin/PluginExecutionCatalog.php`
- `server/src/Http/BizKernel.php`
- `server/src/Application/File/FileRuntime.php`
- `server/src/Task/TaskExecutor.php`
- `server/src/Task/TaskRuntime.php`
- `server/support/bootstrap.php`
- `server/tests/Unit/Infra/Db/Connection/ConnectionRegistryTest.php`
- `server/tests/Integration/Infra/Db/ConnectionRegistryIntegrationTest.php`
- `tools/typephp-allow.txt`（仅既有豁免行号随动，无新增豁免）

未触碰 `pet_retail`、进销存、旧 `sand-package` 或封存 `0001-0007` SQL。

## 残余边界（终审记录，不阻断）

- PHP 同进程对象模型无法防反射/`Closure::bind` 对私有状态的地板级读写；本次修复保证不存在方法级可复用的“向任意代码签发身份”能力。
- 伪造调用栈后仍可能驱动冻结装配内已登记的 HTTP/File/Task 处理器，但不能让任意回调或未登记控制器获得插件身份。
- 恶意插件 config 可通过预绑定造成启动拒绝（DoS），但不能让邪恶装配存活；这是 fail-closed 取舍。
- CLI `TaskCli` / migrate 路径当前不走 webman bootstrap；现有代码中插件任务在该路径本就无连接注册表签发能力。未来插件任务扩展位落地时需回填同等冻结约束。

=== RUN COMPLETE ===
