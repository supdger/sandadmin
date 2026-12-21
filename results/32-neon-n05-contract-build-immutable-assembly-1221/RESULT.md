# 32-neon-n05-contract-build-immutable-assembly-1221
exit_code: 0

正在运行本地全量快档门禁 `bash tools/pre-merge.sh --fast`，等待执行结果返回。
正在重新执行 `bash tools/pre-merge.sh --fast` 验证修复结果，等待完成通知。
正在运行最终提交后的全量快档门禁 `bash tools/pre-merge.sh --fast`（含 diff 命名自查、前端三道、PHPStan、deptrac 与 PHPUnit 单元测试），等待完成通知。
已完成 N05「契约生成与不可变 assembly 原子装配」全部开发、测试、本地门禁验证与 PR 提交。

### PR 链接
- https://github.com/supdger/sandadmin/pull/258 （分支 `feat/1x-n05-contract-build-immutable-assembly-1221` → `main`，已带 DCO `Signed-off-by`）

### 修改与新增文件清单（严格限定在 N05 独占范围内）
**修改文件：**
- [ContractBuild.php](file:///Users/supdger/agent-work/assistant/32-neon-n05-contract-build-immutable-assembly-1221/repo/server/plugin/sandadmin/src/Contract/Build/ContractBuild.php)：新增 `collectManaged()` 严格按受管插件集合收集，彻底移除无契约片段插件走旧 `config/route.php` 扫描兜底。
- [ConflictCheck.php](file:///Users/supdger/agent-work/assistant/32-neon-n05-contract-build-immutable-assembly-1221/repo/server/plugin/sandadmin/src/Contract/Build/ConflictCheck.php)：增强冲突硬拦截，覆盖路由前缀强隔离、命名连接重名与保留名、系统保留词干与跨插件词干冲突、插件错误码 `SAND_<STEM>_` 前缀约束。
- [SourceHash.php](file:///Users/supdger/agent-work/assistant/32-neon-n05-contract-build-immutable-assembly-1221/repo/server/plugin/sandadmin/src/Contract/SourceHash.php)：`sourcesOf()` 支持显式 `$managedPlugins` 集合收集，新增 `hashFile()` 与 `hashPluginSet()`。
- [GeneratedIntegrity.php](file:///Users/supdger/agent-work/assistant/32-neon-n05-contract-build-immutable-assembly-1221/repo/server/plugin/sandadmin/src/Contract/GeneratedIntegrity.php)：默认校验清单补全静态 `PluginHttpInvoker.php`、中文错误翻译包及插件路由表源哈希与绑定一致性；新增 `assertAssembly()` 对激活指针及不可变代次做全量摘要校验。
- [ContractIntegrityGuard.php](file:///Users/supdger/agent-work/assistant/32-neon-n05-contract-build-immutable-assembly-1221/repo/server/plugin/sandadmin/src/Bootstrap/ContractIntegrityGuard.php)：启动期接入装配指针（`SAND_ASSEMBLY_POINTER` / `SAND_ASSEMBLY_REQUIRED` / 默认指针）fail-closed 全量摘要校验。
- [contract-build](file:///Users/supdger/agent-work/assistant/32-neon-n05-contract-build-immutable-assembly-1221/repo/tools/contract-build)：新增 `--assembly`、`--activate`、`--release-id`、`--managed-plugins`、`--max-connections`、`--verify-assembly` 参数支持。

**新增文件：**
- [AssemblyConfig.php](file:///Users/supdger/agent-work/assistant/32-neon-n05-contract-build-immutable-assembly-1221/repo/server/plugin/sandadmin/src/Contract/Build/AssemblyConfig.php)：不可变装配构建配置与代次标识校验。
- [AssemblyManifest.php](file:///Users/supdger/agent-work/assistant/32-neon-n05-contract-build-immutable-assembly-1221/repo/server/plugin/sandadmin/src/Contract/Build/AssemblyManifest.php)：11 份必需成员清单、HMAC 签名及 `verifyDirectory()` 全量 fail-closed 摘要/额外 PHP 载荷/静态调用器一致性校验。
- [AssemblyBuilder.php](file:///Users/supdger/agent-work/assistant/32-neon-n05-contract-build-immutable-assembly-1221/repo/server/plugin/sandadmin/src/Contract/Build/AssemblyBuilder.php)：在独占暂存目录完整聚合全部产物、校验连接预算上限、中断自动清理且绝不修改第三方插件源码。
- [AssemblyPublisher.php](file:///Users/supdger/agent-work/assistant/32-neon-n05-contract-build-immutable-assembly-1221/repo/server/plugin/sandadmin/src/Contract/Build/AssemblyPublisher.php)：激活前全量摘要校验、前置代次比对、同文件系统设备号校验、原子 `rename` 切换激活指针与历史代次回退（纯数据读取，零动态 `require`）。
- [AssemblyStageObserver.php](file:///Users/supdger/agent-work/assistant/32-neon-n05-contract-build-immutable-assembly-1221/repo/server/plugin/sandadmin/src/Contract/Build/AssemblyStageObserver.php)：静态类型构建阶段观察者接口（符合 TypePHP 约束）。
- [ImmutableAssemblyTest.php](file:///Users/supdger/agent-work/assistant/32-neon-n05-contract-build-immutable-assembly-1221/repo/server/plugin/sandadmin/tests/Unit/Contract/ImmutableAssemblyTest.php)：覆盖受管集合收集、旧机制兜底移除、第三方插件源码零修改、全量成员摘要篡改拒启、额外 PHP 载荷拒启、构建中断自动清理不污染现役版本、原子切换与回退、冲突与连接预算上限硬拦截等 10 项核心用例。

### 契约核对
- 对齐 `contract/openapi.yaml` `x-assembly-contract` 全部必需成员（`assembly-manifest.json`、`routes.json`、`plugin-routes.json`、`permissions.json`、`permission-tree.json`、`errors.json`、`mcp-tools.json`、`connection-budget.json`、`frontend-manifest.json`、`translations/zh_CN/error.php`、`PluginHttpInvoker.php`）与清单字段。
- 对齐 `design_contract.md` P0-15 / N05 验收条款：移除旧机制路由扫描兜底、不修改第三方插件包源码、未登记 PHP 载荷拒启、静态调用器与路由绑定一致性校验、同文件系统原子切换与回退。

### 本地门禁验证结果
- `php tools/contract-build --check`：**PASS**（产物与契约源一致）
- `php tools/contract-build --assembly ... --activate ...` & `--verify-assembly`：**PASS**（CLI 端到端构建、激活与校验通过，临时目录已清理）
- `bash tools/pre-merge.sh --fast`：**全部门禁通过（退出码 0）**
  - PHP 语法检查 / 模块测试目录 / 路由权限 / 安全扫描 / dev-only / 双库迁移门禁：全绿
  - TypePHP 禁用写法扫描（diff 模式）：`FAIL=0, WARN=0`
  - PHPStan level max：`[OK] No errors`
  - deptrac：`Violations 0, Errors 0`
  - 命名自查（`origin/main...HEAD`）与基线只减不增：`0 FAIL`
  - 前端 `pnpm install` + `tsc --noEmit` + `eslint` + `vitest`：全绿
  - PHPUnit unit 套件：`Tests: 1953, Assertions: 11418`，全部通过（已清理 `.phpunit.cache`）

> 状态说明：以上为「已修改文件 + 已通过本地快档门禁 + 已提交并推送创建 PR」；未涉及生产部署与人工全站页面验收。

=== RUN COMPLETE ===
