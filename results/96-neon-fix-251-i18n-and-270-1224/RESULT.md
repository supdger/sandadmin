# Gemini 4 Neon 修复 PR #251（i18n 门禁）与 PR #270 结果（第 96 批）

- PR #251：pushed (66c76d79cb07f7ebdee207d05f70c13801e2b527)
- PR #270：pushed (2744875acaf7b8efe2e1e3f04adbd5461c647e51)

## PR #251 日志尾
print(os.listdir(os.path.expanduser('~/.antigravity-ide')) if os.path.exists(os.path.expanduser('~/.antigravity-ide')) else 'None')
")
    • unsandboxed(python3 -c "
import json
with open('/Applications/Antigravity IDE.app/Contents/Resources/app/product.json') as f:
    d = json.load(f)
print('nameShort:', d.get('nameShort'))
print('dataFolderName:', d.get('dataFolderName'))
print('applicationName:', d.get('applicationName'))
")
    ... and 36 more

Fix: replace "unsandboxed" with "command" (e.g. command(git status)), or remove the rule. Edit the file directly or use /permissions.
已将 PR #251 分支（`feat/1x-n01-lifecycle-db-schema-1221`）中 4 个文件新增的 15 处硬编码中文文案全部迁入插件包语言包，保持原中文提示与全部业务逻辑不变（未修改 0015–0040 历史迁移，卸载恢复与 `disabled -> enabled` 启用逻辑不变）。

### 改动明细
- [package.php](file:///Users/supdger/agent-work/assistant/96-neon-fix-251-i18n-and-270-1224/repo-251/server/plugin/sandadmin/resource/translations/zh_CN/package.php#L22-L44)：新增 14 条 `zh_CN` 文案键（`registry_restore_conflict`、`executor_enable_*`、`executor_plugin_not_installed`、`journal_uninstall_*`、`journal_registry_generation_mismatch`）。
- [DbalPluginRegistry.php](file:///Users/supdger/agent-work/assistant/96-neon-fix-251-i18n-and-270-1224/repo-251/server/plugin/sandadmin/src/Module/Package/DbalPluginRegistry.php#L178-L180) 与 [MemoryPluginRegistry.php](file:///Users/supdger/agent-work/assistant/96-neon-fix-251-i18n-and-270-1224/repo-251/server/plugin/sandadmin/src/Module/Package/MemoryPluginRegistry.php#L173-L175)：`restore()` 冲突异常改用 `PackageText::message('registry_restore_conflict', ...)`（2 处）。
- [PackageExecutor.php](file:///Users/supdger/agent-work/assistant/96-neon-fix-251-i18n-and-270-1224/repo-251/server/plugin/sandadmin/src/Module/Package/PackageExecutor.php#L62-L120)：`enable()` 中 9 处新增报错改用 `PackageText::message(...)`（保留基线内既有 `uninstallLocked()` 文案不变）。
- [PackageJournal.php](file:///Users/supdger/agent-work/assistant/96-neon-fix-251-i18n-and-270-1224/repo-251/server/plugin/sandadmin/src/Module/Package/PackageJournal.php#L345-L459)：跨代卸载校验与账本恢复 4 处提示改用 `PackageText::message(...)`。

### 前台验证结果
1. `php tools/check-error-i18n.php`：`PASS 错误码语言包覆盖完整，硬编码接口文案无新增`
2. `ErrorI18nGateTest`：`OK (18 tests, 34 assertions)`
3. `PackageExecutorTest` + `PackageJournalTest` + `LifecycleSchemaN01Test` + `DbalPluginRegistryTest`：`OK (105 tests, 1887 assertions)`
4. `git diff --check`：通过（无空白/格式问题）

### 提交记录
- 分支：`feat/1x-n01-lifecycle-db-schema-1221`
- Commit：`66c76d7`（`fix(plugin): 译文化插件启用与跨代恢复文案`，已带 DCO `Signed-off-by`，未推送远端）

## PR #270 日志尾
root agent idle; waiting up to 25m0s for 1 background task(s)
正在前台等待 `IsolationSafetyTest` 执行完成（预计几秒内返回结果）。
已在 PR #270 分支 `feat/1x-perf-and-chaos-suite-1221` 完成第 85 批 Sol 复审的最后 2 处 P1 修复，并完成 DCO 提交（`2744875`）。

### 修复内容

1. **首个 HTTP 请求前核验目标地址族、实际监听 socket 与 Master 归属**
   - [WorkerProcess.php](file:///Users/supdger/agent-work/assistant/96-neon-fix-251-i18n-and-270-1224/repo-270/tools/perf/lib/WorkerProcess.php)：
     - 新增 `listeningSockets()`、`parseSsListeners()`、`parseLsofListeners()`、`listenerMatchesTarget()`、`assertTargetSocketOwnership()`，优先通过 `ss -4/-6 -ltnpeH`（无 `ss` 时降级 `lsof -nP -iTCP:<port> -sTCP:LISTEN -F ptn`）读取真实监听 socket，无法读取时 fail-closed 拒绝。
     - 严格按目标地址族（IPv4/IPv6/`localhost`）与 `v6only` 标志匹配监听者；对仅标题匹配未监听目标地址、缺失监听 PID 或双栈不同服务（任一匹配监听 PID 不属于已核验 Master 及其 Worker）一律拒绝。
     - `endpointMatches()` 改用 `hostIdentity()` 规范化 IPv4/IPv6 地址，收紧通配符和 `localhost` 的匹配逻辑。
   - [IsolationGuard.php](file:///Users/supdger/agent-work/assistant/96-neon-fix-251-i18n-and-270-1224/repo-270/tools/perf/lib/IsolationGuard.php#L186-L216)：在 `assertWorkerInstance()` 中（首个 HTTP 请求前）调用 `WorkerProcess::assertTargetSocketOwnership()` 核验实际监听 socket 归属。

2. **直接向已核验 Master PID 发送 reload 信号，消除 PID 文件重读 TOCTOU**
   - [WhitelistCommand.php](file:///Users/supdger/agent-work/assistant/96-neon-fix-251-i18n-and-270-1224/repo-270/tools/perf/lib/WhitelistCommand.php#L46-L78)：在核验 `runtime/webman.pid` 与 Master 指纹一致后，直接向已核验 `$masterPid` 发送 `SIGUSR2`（优雅 reload 信号；无 `posix_kill` 时降级 `kill -USR2 <masterPid>`），不再执行 `php start.php reload -g` 重新读取可能被替换的 PID 文件。

3. **补齐单元测试与夹具升级**
   - [WorkerProcessTest.php](file:///Users/supdger/agent-work/assistant/96-neon-fix-251-i18n-and-270-1224/repo-270/tests/Perf/WorkerProcessTest.php)：新增 `ss`/`lsof` 监听解析、IPv4/IPv6/双栈 `v6only` 归属核验、仅标题匹配未监听与双栈外部服务拒绝单测。
   - [WhitelistCommandTest.php](file:///Users/supdger/agent-work/assistant/96-neon-fix-251-i18n-and-270-1224/repo-270/tests/Perf/WhitelistCommandTest.php)：新增真实子进程测试，验证 `webmanReload()` 直接向已核验 PID 投递 `SIGUSR2` 且不执行 `start.php`。
   - [bootstrap.php](file:///Users/supdger/agent-work/assistant/96-neon-fix-251-i18n-and-270-1224/repo-270/tests/Perf/bootstrap.php)、[IsolationSafetyTest.php](file:///Users/supdger/agent-work/assistant/96-neon-fix-251-i18n-and-270-1224/repo-270/tests/Perf/IsolationSafetyTest.php)、[HttpLoadIntegrationTest.php](file:///Users/supdger/agent-work/assistant/96-neon-fix-251-i18n-and-270-1224/repo-270/tests/Perf/HttpLoadIntegrationTest.php)：将自测夹具升级为由夹具 worker 进程直接监听 `127.0.0.1:8791`，并新增端到端回归测试验证仅伪造标题、未监听目标端口的假 worker 在首个 HTTP 请求前即被拒绝。

### 验证结果

- `php -l` 全部 8 个改动文件：无语法错误。
- `server/vendor/bin/phpunit tests/Perf/WorkerProcessTest.php tests/Perf/WhitelistCommandTest.php`：**OK (14 tests, 42 assertions)**。
- `server/vendor/bin/phpunit tests/Perf/HttpLoadIntegrationTest.php`：**OK (2 tests, 28 assertions)**。
- `server/vendor/bin/phpunit tests/Perf/IsolationSafetyTest.php`：**OK (15 tests, 111 assertions)**。
- 其余 6 个 `tests/Perf` 测试文件：`HttpClientTest`、`LoadRunnerTest`、`PerfMathTest`、`ReportGeneratorTest` 全部通过（60/63 通过；仅 3 项因当前 macOS 环境缺少 Linux `/proc` 及默认 `/bin/bash` 为 3.2 导致 `DbProbeTest::testWorkerClientPortsAreBoundToExactProcessAndRemotePort` 与 `ScriptArgumentsTest` 2 项失败，与本次改动无关）。
- `git diff --check`：通过（退出码 0）。
- 提交记录：`2744875`（`fix(perf): 核验目标监听 socket 归属并直接向已核验 master 发 reload 信号`，含 `Signed-off-by`）。

=== RUN COMPLETE ===
