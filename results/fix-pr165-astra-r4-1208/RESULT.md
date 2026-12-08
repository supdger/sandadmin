- 修复 PR #165 扫描器 3 个 PHP 8.4 边界用例（r4）：`use function` 别名导入遮蔽、同文件同名函数声明遮蔽、`function &error_log` 引用返回声明；遮蔽时仅显式 `\error_log(...)` 豁免，改动限 `tools/check-error-i18n.php` 与 `server/tests/Unit/Tools/ErrorI18nGateTest.php`。
- `php server/vendor/bin/phpunit server/tests/Unit/Tools/ErrorI18nGateTest.php` OK（18 tests, 34 assertions）；`bash tools/pre-merge.sh --fast` 全部门禁通过（1356 tests, 9553 assertions）；`tools/naming_check.py code` 无 FAIL。
- 本地提交 `a970c64` 已普通推送至远端 `feat/backend-error-i18n-1206`（快进 `63b7ede..a970c64`），远端分支确认指向 `a970c64f8b9b56f5e397ab281cb6e20bc2030219`。

## 证据

- 独立验收：APPROVE。
- `git push origin feat/backend-error-i18n-1206` → `63b7ede..a970c64 feat/backend-error-i18n-1206 -> feat/backend-error-i18n-1206`，exit 0，无 force push。
- `git ls-remote origin refs/heads/feat/backend-error-i18n-1206` → `a970c64f8b9b56f5e397ab281cb6e20bc2030219`。
- 回归覆盖：别名导入调用、同文件声明调用、引用返回声明参数默认值均检出中文；`\error_log` 与未遮蔽 `error_log` 仍正常跳过。
- 非阻塞风险：类方法同名 `function error_log` 按保守方向也计为遮蔽（只可能多报不漏报，真实仓库门禁通过证明扫描面无此冲突）。

=== RUN COMPLETE ===