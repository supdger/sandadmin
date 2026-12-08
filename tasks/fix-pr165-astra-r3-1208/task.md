# 修复 PR #165 最后 1 处小缺口（扫描器同名业务方法误放行）

目标仓库：`supdger/sandadmin`，目标分支：`feat/backend-error-i18n-1206`（PR #165）。
上一轮 Astra 6.2 终审已核销其余全部项目（含 Semi 2.104.0 最小补丁、基线只减不增、开发符号豁免、公开异常签名与 Domain 分层），**仅剩 1 处小缺口**：

## 唯一必改项

在 `tools/check-error-i18n.php`（约第 148 行 `isErrorLogCall()`）：
- 当前仅凭名称或后缀判定 `error_log(...)` 调用并跳过全部参数，导致以下 3 类非全局内置 `error_log` 的业务调用被误放行、漏报其中的中文接口文案：
  1. 对象方法调用：`$service->error_log("接口错误");`（含 `?->error_log(...)`）
  2. 静态方法调用：`Service::error_log("接口错误");`
  3. 命名空间限定调用：`Foo\error_log("接口错误");`（或 `\Foo\error_log(...)`）
- 收窄 `isErrorLogCall()`：只跳过 PHP 全局内置函数 `error_log(...)` 或 `\error_log(...)`（注意：还要排除 `function error_log(...)` 声明、`new error_log(...)` 以及前一个有效 token 是 `T_OBJECT_OPERATOR`、`T_NULLSAFE_OBJECT_OPERATOR`、`T_DOUBLE_COLON`、`T_FUNCTION`、`T_NEW` 的情况；对于 `T_NAME_FULLY_QUALIFIED` 仅放行 `\error_log`，对于 `T_NAME_QUALIFIED` 如 `Foo\error_log` 一律不放行）。
- 在 `server/tests/Unit/Tools/ErrorI18nGateTest.php` 补齐回归测试，明确证明：
  1. 全局 `error_log("中文日志")` 和 `\error_log("中文日志")` 仍被跳过；
  2. `$service->error_log("接口错误")`、`Service::error_log("接口错误")`、`Foo\error_log("接口错误")` 三类同名业务调用**必须检出中文接口文案并报错**。

## 纪律与交付

1. 不要改动 Semi 补丁、异常签名、基线策略或其他已核销内容。
2. 改完后在本机跑通 `php server/vendor/bin/phpunit server/tests/Unit/Tools/ErrorI18nGateTest.php`、`bash tools/pre-merge.sh --fast` 并确认全部通过。
3. 提交并推送到 `origin feat/backend-error-i18n-1206`（不新建 PR、不改 `main`）。
4. 结果写入 `RESULT.md` 首段 3 行要点，末行输出 `=== RUN COMPLETE ===`。
