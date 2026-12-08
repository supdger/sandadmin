- 已修复并推送扫描器误放行缺口：commit `63b7ede9afc93ebe893d3f90881e74caf37ae3be` 到 `origin feat/backend-error-i18n-1206`，diff 仅限扫描器与回归测试两处。
- 验证通过：定向 PHPUnit `OK (14 tests, 29 assertions)`；`pre-merge.sh --fast` 在高内存/暖缓存条件下原命令退出码 0，全部门禁通过。
- 独立验收 PASS；冷缓存默认 128M 内存下 phpstan 崩溃为父 commit 同样存在的既有环境缺口，非本次改动引入。

## 详情

### 仓库与提交

- 仓库：`/Users/supdger/agent-work/pub-sandadmin`，分支 `feat/backend-error-i18n-1206`。
- commit `63b7ede9afc93ebe893d3f90881e74caf37ae3be` 已推送到 `origin feat/backend-error-i18n-1206`；push 更新 `5ea2189..63b7ede`。
- 未新建 PR，未改动/推送 main/master。

### 改动内容

diff 仅涉及两个文件：

- `tools/check-error-i18n.php`
- `server/tests/Unit/Tools/ErrorI18nGateTest.php`

实现收窄 `isErrorLogCall()`：只跳过全局 `error_log` 与 `\error_log`；对象调用（含空安全）、静态调用、命名空间限定调用、函数声明、new 调用都不再误放行。

### 验证证据

- `php server/vendor/bin/phpunit server/tests/Unit/Tools/ErrorI18nGateTest.php`：退出码 0，`OK (14 tests, 29 assertions)`。
- `bash tools/pre-merge.sh --fast`：
  - 实现方报告退出码 0。
  - 后续本机复现查明（pre-merge 环境 caveat）：冷缓存 + 本机默认 PHP CLI `memory_limit=128M` 时 phpstan worker 会崩溃；但同一问题在父 commit 也存在，属既有工具链环境缺口，非候选引入。
  - 用不改仓库/系统配置的 `PHP_INI_SCAN_DIR` 临时提高 memory_limit 后，原脚本退出码 0。
  - 暖缓存状态下原命令也真实退出码 0，结尾"全部门禁通过"。

### 独立验收（dv-verifier-swe）裁决 PASS

- token 探针覆盖：`$service->error_log`、`$service?->error_log`、`Service::error_log`、`self::`、`static::`、`Foo\error_log`、`\Foo\error_log`、`Foo\Bar\error_log`、`function error_log(`、`new error_log(`、`new \error_log(`、动态方法与变量函数；全局 `error_log` / `\error_log` / 大小写变体仍跳过。
- `git ls-remote origin feat/backend-error-i18n-1206` 与本地 HEAD 相同。
- diff 未触碰 Semi 补丁、异常签名、基线策略。

### 残余风险/建议

- 本机/CI 若 PHP CLI memory_limit 仍为 128M，冷缓存跑 phpstan 可能失败；这是既有工具链环境缺口，建议另立票据，不属于本切片。
- 理论性病态写法如属性参数 `#[error_log('中文')]` 可能被跳过，但不在本次验收条款阻断范围。

=== RUN COMPLETE ===