最新 commit SHA：`5ea21890075fe344755908a35a20434c7f6e313e`（PR #165 分支 `feat/backend-error-i18n-1206` 当前 head）。4 项终审修复证据：1）硬编码中文扫描器在 `tools/check-error-i18n.php:74` 排除 CLI STDERR 面的 `TaskCli.php`，并在 `tools/check-error-i18n.php:148-260` 用 PHP token/括号栈只跳过真正的 `error_log(...)` 调用参数；误报/漏报回归测试在 `server/tests/Unit/Tools/ErrorI18nGateTest.php:85` 与 `:103`，基线已移除 `server/src/Task/TaskCli.php` 的“配置加载失败”；2）基线只减不增在 `tools/check-error-i18n.php:321` 对非法基线 fail-closed，在 `:370` 对照目标分支基线逐文件/逐文案/逐计数拒绝增长，并在 `:385` + `tools/pre-merge.sh:171-177` 对首次登记场景对照目标分支源码扫描拒绝同提交同时扩大源码与基线；负例测试在 `server/tests/Unit/Tools/ErrorI18nGateTest.php:143`、`:158`、`:168`；3）`tools/check-error-i18n.php` 的 dev-only 符号 unicode 转义块已删除，`tools/error-i18n-baseline.json` 已重建为普通 `server/src/Http/McpController.php` 键，审计元数据范围显式限定在 `tools/check-dev-refs.php:90`、`:126`，真实源码引用仍检测，回归测试在 `server/tests/Unit/Tools/DevReleaseGateTest.php:161`；4）`SessionExpiredException` 与 `UnauthenticatedException` 的首参恢复为 `string $message` 并保留 `$previous`（分别见 `server/src/Domain/Exception/SessionExpiredException.php:14`、`server/src/Domain/Exception/UnauthenticatedException.php:14`），`FileException::invalid()` 恢复自定义提示参数（`server/src/Domain/File/FileException.php:31`）；空提示仍由响应装配层按错误码翻译，自定义提示原样保留，兼容测试在 `server/tests/Unit/Domain/Exception/AuthenticationExceptionCompatibilityTest.php:16`、`server/tests/Unit/Application/Error/ErrorResponderTest.php:68`、`server/tests/Unit/Domain/File/FileActorTest.php:54`、`server/tests/Unit/Application/File/FileHttpTest.php:193`。

## 快档 CI 失败修复

失败根因是上一提交剥离 Semi 补丁后，`IconPicker` 测试在卸载 trigger 后仍执行异步 popup 计算，访问空 DOM。已恢复两个最小依赖补丁：`web/patches/@douyinfe__semi-foundation@2.104.0.patch`（`isElement` null/type guard）与 `web/patches/@douyinfe__semi-ui@2.104.0.patch`（卸载时取消 popup 定时器并阻止卸载后的 `portalInserted`），并同步 `web/pnpm-workspace.yaml`、`web/pnpm-lock.yaml`。`cd web && pnpm test` 通过：125 个测试文件、536 passed、2 skipped。

## 本地验证

- `tools/pre-merge.sh --fast`：通过，末行结果为“全部门禁通过”；其中 PHPUnit unit 为 1350 tests / 9544 assertions（日志 `/tmp/pr165-premerge-final2.log`）。第一次提交后的本地复跑暴露出新增门禁符号超过四词命名上限，已由最新提交修正后才推送。
- `cd server && vendor/bin/phpunit`：退出码 0；1855 tests / 10445 assertions，Skipped 217、Incomplete 104（均为现有数据库/集成条件跳过或未实现标记，无失败）。
- `cd server && vendor/bin/phpstan analyse --memory-limit=1G`：`[OK] No errors`。
- `php tools/check-error-i18n.php`：PASS；`php tools/check-dev-refs.php`：PASS；`--check-scan-shrink` 对 `origin/main` 展开源码实测 PASS。

## 远端 GitHub Actions

PR #165 head 已确认为 `5ea21890075fe344755908a35a20434c7f6e313e`。16/16 个检查全部 SUCCESS：

- `merge-gates` push run `48142361883`：7/7 SUCCESS（快档、phpunit、phpstan、security-regression、postgres pg15、postgres pg17、mysql8.4）。
- `merge-gates` pull_request run `48142376520`：7/7 SUCCESS（同上一组）。
- `dependency-audit` push run `48142361820`：1/1 SUCCESS。
- `dependency-audit` pull_request run `48142376638`：1/1 SUCCESS。

未触碰 `pet_retail`、进销存、已下线旧 `sand-package` 源码，也未改动双库正式迁移目录封存的 `0001-0007` SQL；未 force push、未使用 `--no-verify`、未合并 PR。

=== RUN COMPLETE ===
