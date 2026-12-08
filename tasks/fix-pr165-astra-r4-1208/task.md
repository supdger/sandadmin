# 修复 PR #165 扫描器最后 3 个 PHP 8.4 边界用例（r4）

目标仓库：`supdger/sandadmin`，目标分支：`feat/backend-error-i18n-1206`（PR #165，当前 HEAD `63b7ede9`）。
上一轮 Astra 6.2 r3 终审确认其余全部项已核销，仅剩 `tools/check-error-i18n.php`（L148-L183）对 `error_log` 的 3 个 PHP 8.4 极端边界仍可能漏报中文接口文案：
1. 函数别名导入：`use function strval as error_log;` 后调用 `return error_log('接口错误');` 会被误跳过。
2. 同命名空间自定义同名函数：当前文件（或同一命名空间声明块内）定义了 `function error_log(...)` 时，后续非限定调用 `error_log('接口错误')` 会被误跳过。
3. 引用返回函数声明：`function &error_log($m = '接口错误')` 因 `T_FUNCTION` 与 `error_log` 之间夹着 `&` 而被误判定为 `error_log(...)` 调用导致参数默认值漏报。

## 必改方案（一次彻底封死）
1. 在 `tools/check-error-i18n.php` 解析当前文件 token 时：
   - 识别 `function &error_log(...)`（允许 `T_FUNCTION` 与函数名之间存在 `&` / `T_AMPERSAND_FOLLOWED_BY_VAR_OR_VARARG` / `T_AMPERSAND_NOT_FOLLOWED_BY_VAR_OR_VARARG`）一律视为函数声明而非调用。
   - 收集当前文件内是否存在 `use function ... as error_log`（大小写不敏感）或 `use function ...\error_log`（无 `as` 别名时导入的非全局同名函数）以及当前文件是否声明了 `function [&] error_log`。若存在任一遮蔽/别名，则该文件中**非限定调用 `error_log(...)` 一律不得跳过**（只有显式全局 `\error_log(...)` 才跳过）。
2. 在 `server/tests/Unit/Tools/ErrorI18nGateTest.php` 补齐 3 个回归用例，证明：
   - `use function strval as error_log; return error_log('接口错误');` 必须检出中文报错；
   - 同文件/命名空间定义 `function error_log(string $m): string { return $m; } return error_log('接口错误');` 必须检出中文报错；
   - `function &error_log($m = '接口错误')` 必须检出中文报错；
   - 同时显式全局 `\error_log('中文日志')` 与未遮蔽时的 `error_log('中文日志')` 仍正常跳过。
3. 不改动 Semi 补丁、异常签名、基线策略或其他已核销内容。
4. 跑通 `php server/vendor/bin/phpunit server/tests/Unit/Tools/ErrorI18nGateTest.php` 和 `bash tools/pre-merge.sh --fast`，提交并推送到 `origin feat/backend-error-i18n-1206`，结果写入 `RESULT.md` 首段 3 行要点，末行输出 `=== RUN COMPLETE ===`。
