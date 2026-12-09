- 已按范围修复高危指标归组与 graceful drain 拒绝接管回归：最终 diff 仅 3 个文件，新增提交 `7dd62a6` 并以普通 fast-forward 推送成功。
- 定向测试、命名检查、合并后门禁仿真与 `tools/pre-merge.sh --fast` 均有通过证据；独立验收裁决为 APPROVE。
- 主要 caveat：`php tools/check-test-integrity.php` 在当前分支原样不可运行，只做了临时取入门禁仿真；仿真产物已删除，未把该脚本纳入本 PR。

## 提交与推送

- 仓库：`supdger/sandadmin`；分支：`feat/perf-observability-resilience-1208`；基线：`56b9ffa0`。
- 新提交：`7dd62a647e0005095f3481d5a8091299b0bb414b`（短号 `7dd62a6`），提交信息：`fix: align high-risk metrics and drain refusal regression`。
- 推送为普通 fast-forward push；推送后远端分支新 HEAD 与本地一致。未 force push，未新建 PR，未合并 PR。
- 最终工作树干净；`server/webman`、`server/windows.php` 无改动。

## 变更内容

最终 diff 仅 3 个文件，合计 211 insertions / 12 deletions：

1. `server/src/Infra/Observability/HttpMetrics.php`
2. `server/tests/Unit/Infra/Observability/HttpMetricsTest.php`
3. 新增 `server/tests/Integration/Infra/Resilience/GracefulDrainRefusalTest.php`

### 高危指标归组

- 将标签 `sensitive_admin` 改为契约要求的 `high-risk`。
- 新增精确匹配 pattern：`#/users/export(?:/|$)#`。
- BusinessCatalog 中四个 `ToolTier::HighRisk` 路由均已归组；既有 auth、mfa、sudo、token、key 等敏感路径归组未倒退。
- 测试断言 POST `/api/admin/v1/users/export` 的 Prometheus 输出包含 `route="high-risk"`，且不包含 `users/export` 原始路径或其他敏感路径细节。

### graceful drain 拒绝接管回归

- 对 `tools/accept-graceful-drain.php` 做静态核对，确认当前拒绝路径不会误停已有服务，因此未修改该工具脚本。
- 新增真实隔离 fixture 回归测试：复制脚本到临时 fixture，使用占位进程伪造精确 WorkerMan master 命令行；fixture stop 探针能真实杀死占位进程并写 marker。
- 测试断言：退出码精确为 1；输出包含“webman pid 文件仍指向活进程，拒绝接管”；stop marker 不存在；占位进程仍存活；`finally` 清理 fixture 与进程。
- 独立验收追加变异实验：若清理逻辑退化为无条件读取 pid 并 stop，测试能抓到 `placeholder_alive=false stop_marker=true`，说明回归测试对该误停风险有效。

## 验证证据

- `server/tests/Unit/Infra/Observability/HttpMetricsTest.php`：`OK (12 tests, 22 assertions)`。
- `server/tests/Integration/Infra/Resilience/GracefulDrainRefusalTest.php`：`OK (1 test, 15 assertions)`。
- 命名检查：直接运行 `python3 tools/naming_check.py code` 裸命令 exit 0 但属于空跑；有效补充命令显式传入 3 个变更文件，exit 0 且无输出。
- `php tools/check-test-integrity.php`：在当前分支原样运行失败，错误为 `Could not open input file`。原因是该文件及 baseline 由 `origin/main` 的 #190 引入，而当前分支尚未包含。遵守“只改 2 处涉及文件及测试”的范围约束，未把该文件引入本 PR。
- 门禁仿真口径：随后临时从 `origin/main` 取出 `tools/check-test-integrity.php` 和 baseline，仅用于合并后门禁仿真，运行后即删除；结果为 `计数 集成违规=35 基线=35`、`PASS 测试完整性与静态豁免只减不增`。这不是“当前分支原样通过”。
- `bash tools/pre-merge.sh --fast`：本机默认 PHP `memory_limit=128M` 下曾因 phpstan 子进程内存崩溃失败；最终使用 `PHP_INI_SCAN_DIR=/tmp/php-scan-eaZJ6x` 仅为执行环境覆盖到 2048M（不改仓库配置）运行原命令，exit 0，末行为 `全部门禁通过`。
- `pre-merge.sh --fast` 摘要：契约一致；路由权限 105/105；危险函数、输入输出、出站、dev-only 扫描通过；TypePHP diff `FAIL=0 WARN=2`（两个 WARN 为既有项：`RequestContextStore.php:77`、`TaskExecutor.php:57`）；PHPStan `No errors`；deptrac `Violations 0`；前端 typecheck / eslint / vitest 通过（536 passed, 2 skipped）；PHPUnit unit 套件 `OK (1387 tests, 9647 assertions)`。

## 注意事项/偏差

- `check-test-integrity.php` 的证据必须按“临时取出脚本与 baseline 的合并后仿真”理解，不能表述为当前分支原样通过。
- `pre-merge.sh --fast` 的最初失败是本机 PHP 内存限制导致的环境问题；最终通过使用了命令执行环境覆盖，没有修改仓库中的 PHP 配置。
- TypePHP 两个 WARN 是既有文件中的既有告警，本次 diff 未引入新增 FAIL。
- 本轮使用档案：`dv-scout`、`dv-implementer-sonnet`、`dv-implementer`、`dv-verifier`；实际模型未逐一记录。

## 验收与范围

- 独立验收（`dv-verifier`）裁决：APPROVE。
- 验收确认点：diff 范围符合约束；无 `sensitive_admin` 残留；无新增 skip、mock 或内存替身；fixture 不会误触真实仓库 runtime；单元全套由验收方独立复跑通过。
- 未做事项：除已列明的提交与普通 fast-forward 推送外，未做额外 git 操作；未修改仓库其他文件，未创建或合并 PR，未部署，未重启或停止任何真实服务。
=== RUN COMPLETE ===