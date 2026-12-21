# RESULT

- 仓库：`supdger/sandadmin`
- 分支：`release/1x-sandai-ready-1219`
- 新提交：`dd572e78c20b6479d2e9fd17a90e7c5be603769d`
- 提交主题：`style(setup): resolve TypePHP callable and naming gate checks`
- DCO：已含 `Signed-off-by: supdger <supdger@163.com>`
- 远端核验：`git ls-remote origin refs/heads/release/1x-sandai-ready-1219` 返回同一 SHA。

## 修改范围

仅做 8 处门禁要求的机械修复，未改业务或安全逻辑：

1. `server/plugin/sandadmin/src/Module/Setup/SetupEnvironment.php`：`resolveExistingSecret()` 去掉 `$generator()` / `$validator()` 可变调用，按 `$key` 用显式 `match` 分发到原有生成表达式与原有校验方法。
2. 同文件：`$existingResolvedByDotenv` → `$resolvedEnv`。
3. `admin-web/src/pages/install/InstallPage.tsx`：`tokenRequiredByStatus` → `statusNeedsToken`。
4. 同文件：`tokenRequiredByEnv` → `envNeedsToken`。
5. `server/plugin/sandadmin/tests/Unit/Http/SetupControllerTest.php`：`$statusData` → `$statusBody`。
6. 同文件：`$envData` → `$envBody`。
7. 同文件：`$afterStatusData` → `$afterStatusBody`（未用 `$afterStatus`，因为该名已被同作用域响应变量占用）。

## 门禁结果

`PRE_MERGE_BASE=origin/main tools/pre-merge.sh --fast`：**全部门禁通过，0 FAIL**。

关键输出：

- TypePHP diff 扫描：`FAIL=0 WARN=0 豁免=0`
- 命名自查：0 FAIL（仅剩分支既有 WARN/INFO）
- PHPStan level max：`[OK] No errors`
- deptrac：`Violations 0`
- 前端 `tsc --noEmit`：通过
- 前端 `eslint`：通过
- 前端 Vitest：`138 passed (138)` test files；`597 passed | 2 skipped (599)` tests
- PHPUnit unit：`Tests: 1940, Assertions: 11342`，结果 OK（仅 5 条 PHPUnit Deprecations）
- 最终输出：`全部门禁通过`

说明：本机 PHP CLI 默认 128M 内存不足以容纳该分支相对 `origin/main` 的超大 diff，运行时仅临时通过 `PHP_INI_SCAN_DIR` 将本地 PHP CLI memory_limit 调到 768M；未修改任何门禁脚本、仓库配置或业务代码。

## 清理

临时 `repo` clone、本地 PHP ini 临时目录、pre-merge 日志和 PHPUnit cache 均已删除；任务目录只保留本结果文件及运行器原有文件。
