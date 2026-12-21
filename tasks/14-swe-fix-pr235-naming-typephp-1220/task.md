# 精准机械修复：消除 PR #235 的 2 处 TypePHP 可变调用与 6 处命名检查 FAIL

## 铁律
1. 仅使用当前免费模型，**严禁任何子代理调用收费模型**。
2. **严禁改变任何业务或安全逻辑**（Neon 刚推的提交 `02e511068ffa13f57f6e50385d38c4cb46104b76` 的全部行为与测试语义必须 100% 保持原样）。
3. 结束后清理临时 clone 目录，不留任何垃圾文件。

## 执行步骤
1. 在当前任务目录临时 `gh repo clone supdger/sandadmin repo`，切出 `origin/release/1x-sandai-ready-1219`（`git checkout -B release/1x-sandai-ready-1219 origin/release/1x-sandai-ready-1219`）。
2. 修复 CI `pre-merge --fast` 报出的以下 8 处纯写法/命名门禁问题：
   - **TypePHP 禁用可变调用（2 处）**：
     - `server/plugin/sandadmin/src/Module/Setup/SetupEnvironment.php:267`（`$generator()`）和 `:270`（`$validator()`）：去掉可变 callable 调用，改为直接静态/显式方法分发（例如按 `$key` 或明确分支直接调用对应生成/校验方法，不改变任何逻辑）。
   - **命名自查（6 处）**：
     - `admin-web/src/pages/install/InstallPage.tsx:259`：`tokenRequiredByStatus` 改为 3 词以内（如 `statusNeedsToken`）
     - `admin-web/src/pages/install/InstallPage.tsx:263`：`tokenRequiredByEnv` 改为 3 词以内（如 `envNeedsToken`）
     - `server/plugin/sandadmin/src/Module/Setup/SetupEnvironment.php:141`：`$existingResolvedByDotenv` 改为 3 词以内（如 `$resolvedEnv`）
     - `server/plugin/sandadmin/tests/Unit/Http/SetupControllerTest.php:309`：`$statusData` 去掉空泛后缀 `Data`（如 `$statusBody`）
     - `server/plugin/sandadmin/tests/Unit/Http/SetupControllerTest.php:317`：`$envData` 去掉空泛后缀 `Data`（如 `$envBody`）
     - `server/plugin/sandadmin/tests/Unit/Http/SetupControllerTest.php:330`：`$afterStatusData` 去掉空泛后缀 `Data`（如 `$afterStatus`）
3. 在 `repo` 根目录运行 `PRE_MERGE_BASE=origin/main tools/pre-merge.sh --fast`，确认 **全部门禁（含 `typephp_check`、`naming_check`、PHPUnit、PHPStan、前端 typecheck/lint/test）0 FAIL**。
4. 用 `git commit -s -m "style(setup): resolve TypePHP callable and naming gate checks"` 带 DCO 提交并推送至 `origin release/1x-sandai-ready-1219`。
5. 删除临时 `repo` 目录，写出简明 `RESULT.md`（包含新 commit SHA 与 `pre-merge --fast` 结果），末尾单独一行输出：
=== RUN COMPLETE ===
