# 29-neon-n04-kernel-paths-dual-mode-1221 执行结果

- 模型：gemini-4-neon-medium | 退出码：0 | 耗时：981s | 基线：origin/main
- 分支：feat/1x-n04-kernel-paths-dual-mode-1221（HEAD: cf22a69）
- PR：https://github.com/supdger/sandadmin/pull/254

## Neon 报告

已启动全量快速门禁 `bash tools/pre-merge.sh --fast`，等待门禁执行完成通知。
已使用隔离临时目录与 `pnpm` 路径重跑 `bash tools/pre-merge.sh --fast`，等待门禁执行完成通知。
已修正 `KernelPathsTest.php` 的 PHPStan level max 提示并重跑 `bash tools/pre-merge.sh --fast`，等待门禁执行完成通知。
已将 `ComposerKernelPackageAdapter` 重命名为 `ComposerKernelAdapter` 并消除命名检查告警，正在重跑完整 `bash tools/pre-merge.sh --fast`（含已提交 diff 的 `naming_check`），等待完成通知。
施工包 **N04（KernelPaths 与 Webman 双模装配入口）** 已完成开发、本地门禁验证、提交推送并创建 PR。

### 1. PR 链接与提交信息
- **PR**：https://github.com/supdger/sandadmin/pull/254
- **分支**：`feat/1x-n04-kernel-paths-dual-mode-1221`（基于已含 N00 冻结契约 `f362146` 的 `origin/main`）
- **提交**：`cf22a69`（已附 DCO `Signed-off-by`）
- **状态分级**：`modified` / `verified locally` / `committed`（尚未合并、尚未生产部署与人工验收）

---

### 2. 改动文件列表（严格限定在 N04 独占范围）

**新增文件（9 个）：**
- [KernelMode.php](file:///Users/supdger/agent-work/assistant/29-neon-n04-kernel-paths-dual-mode-1221/repo/server/plugin/sandadmin/src/Infra/KernelMode.php)：内核双模枚举（`Local` / `Vendor`）。
- [KernelPackageAdapterInterface.php](file:///Users/supdger/agent-work/assistant/29-neon-n04-kernel-paths-dual-mode-1221/repo/server/plugin/sandadmin/src/Infra/KernelPackageAdapterInterface.php)：正式发包模式（模式 V）适配接口。
- [ComposerKernelAdapter.php](file:///Users/supdger/agent-work/assistant/29-neon-n04-kernel-paths-dual-mode-1221/repo/server/plugin/sandadmin/src/Infra/ComposerKernelAdapter.php)：默认 Composer 适配实现，含 `installed.json` / 物理目录探测、版本读取与 D04 违规来源（软链、`path` 仓、`artifact` 仓）校验。
- [KernelLocationException.php](file:///Users/supdger/agent-work/assistant/29-neon-n04-kernel-paths-dual-mode-1221/repo/server/plugin/sandadmin/src/Infra/KernelLocationException.php)：fail-closed 位置异常（`KERNEL_MISSING`、`KERNEL_DUPLICATE`、`KERNEL_FORBIDDEN_VENDOR_SOURCE`、`KERNEL_INVALID_LAYOUT`、`KERNEL_INVALID_ASSEMBLY_POINTER`）。
- [KernelPathOptions.php](file:///Users/supdger/agent-work/assistant/29-neon-n04-kernel-paths-dual-mode-1221/repo/server/plugin/sandadmin/src/Infra/KernelPathOptions.php)：路径覆写选项（支持只读部署与测试隔离）。
- [KernelPaths.php](file:///Users/supdger/agent-work/assistant/29-neon-n04-kernel-paths-dual-mode-1221/repo/server/plugin/sandadmin/src/Infra/KernelPaths.php)：全仓唯一内核路径解析器（无可变静态状态，全程只读不落盘）。
- [KernelLocationGuard.php](file:///Users/supdger/agent-work/assistant/29-neon-n04-kernel-paths-dual-mode-1221/repo/server/plugin/sandadmin/src/Bootstrap/KernelLocationGuard.php)：主进程/Worker 双模互斥启动守卫（实现 `Webman\Bootstrap` 并提供 `assert()`）。
- [KernelPathsTest.php](file:///Users/supdger/agent-work/assistant/29-neon-n04-kernel-paths-dual-mode-1221/repo/server/plugin/sandadmin/tests/Unit/Infra/KernelPathsTest.php)：覆盖模式 L/V、自定义适配器、只读目录不落盘、`current.json` 指针穿越拦截、双份内核、缺失内核、结构残缺、D04 违规来源（软链/`path`/`artifact`）。
- [KernelLocationGuardTest.php](file:///Users/supdger/agent-work/assistant/29-neon-n04-kernel-paths-dual-mode-1221/repo/server/plugin/sandadmin/tests/Unit/Bootstrap/KernelLocationGuardTest.php)：覆盖守卫启动放行与双份/缺失内核 fail-closed 拦截。

**修改文件（3 个）：**
- [BuildKind.php](file:///Users/supdger/agent-work/assistant/29-neon-n04-kernel-paths-dual-mode-1221/repo/server/plugin/sandadmin/src/Infra/BuildKind.php)：移除 `dirname(__DIR__, 4)` 硬编码，改由 `KernelPaths` 定位 `build-manifest.json`，并保留单源约束。
- [process.php](file:///Users/supdger/agent-work/assistant/29-neon-n04-kernel-paths-dual-mode-1221/repo/server/config/process.php)：在主进程加载配置阶段执行 `KernelLocationGuard::assert(base_path())` 预检，并用 `KernelPaths` 替换 `monitorDir` 中的硬编码 `plugin/sandadmin` 路径。
- [bootstrap.php](file:///Users/supdger/agent-work/assistant/29-neon-n04-kernel-paths-dual-mode-1221/repo/server/support/bootstrap.php)：在加载任何内核配置/中间件/路由前执行 `KernelLocationGuard::assert(base_path())`；支持模式 V 内核 `config/` 显式挂载、自定义 `SAND_PLUGIN_DIR` 发现、`activeAssembly()` 优先路由清单，以及生产构建缺失路由清单时 fail-closed 拒启。

---

### 3. 核心契约核对项（对照 N04 / P0-16 / D04 / N00）
- **统一路径解析**：`KernelPaths` 完整实现 `hostRoot()`、`kernelRoot()`、`pluginDir()`、`kernelConfigDir()`、`hostContract()`、`kernelMigrations()`、`assemblyRoot()`、`activeAssembly()`、`runtimeRoot()`、`publicRoot()`，无可变静态属性，满足 `ResidentStateRule` 与 TypePHP 约束。
- **双份与缺失内核 fail-closed**：`KernelLocationGuard` 在主进程（`config/process.php`）与 Worker（`support/bootstrap.php`）均提前预检；双份并存时报告双方实际路径与版本，不自动删除、不按加载顺序静默选择。
- **Webman 目录铁律与 D04**：未修改 `server/composer.json`、`server/composer.lock` 与 `server/vendor/`；未发包代码不进入 `vendor/`；对软链、`path` 仓与 `artifact` 仓明确拦截；预留 `KernelPackageAdapterInterface`。
- **只读部署与资源边界**：分离只读宿主/配置目录与独立可写 `runtimeRoot`，实测 `0555` 只读宿主目录下零写入正常解析。
- **范围隔离**：未触碰 N01/N02/N03/N06 独占目录。

---

### 4. 门禁实跑结果（`verified locally`）
已完整跑通 `bash tools/pre-merge.sh --fast`（退出码 `0`）并清理 `.phpunit.cache` / `.deptrac.cache`：
- `php -l` 语法检查：PASS
- 模块测试目录检查（11 个模块）：PASS
- 契约一致性（`contract-build --check`）：PASS
- 路由权限门禁（129 条）：PASS
- 危险函数 / 输入输出三条禁令 / 出站 HTTP 原语 / dev-only 引用 / 双库迁移内容门禁：全部 PASS
- TypePHP 禁用写法扫描（diff 模式）：PASS（`FAIL=0 WARN=0`）
- strict types 与禁用写法：PASS
- **PHPStan level max**（含 `ResidentStateRule` / `RawSqlRule` / `MigrationDdlRule`）：PASS（`0 errors`）
- **deptrac** 依赖方向：PASS（`0 violations`）
- **naming_check**（`origin/main...HEAD`）+ 基线只减不增：PASS（`0 FAIL / 0 WARN`）
- 前端三道（`pnpm install --frozen-lockfile`、`tsc --noEmit`、`eslint`、`vitest run`）：全部 PASS
- **PHPUnit unit 套件**：PASS（`1957 tests, 11428 assertions`；本包 20 tests / 162 assertions 全部通过）
- Webman `support\App::loadAllConfig(['route', 'container'])` 加载 `server/config/process.php` 冒烟：PASS（`webman=Sandadmin\Process\Http monitorDirs=9`）

=== RUN COMPLETE ===
