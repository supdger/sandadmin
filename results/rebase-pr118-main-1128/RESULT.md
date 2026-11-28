# RESULT — rebase-pr118-main-1128

## 结论

已把第 118 号未合并单的分支 `feat/observability-base` 接到开工时的 `origin/main`，冲突已解，已通过普通 push 更新远端分支；未合入、未关闭、未发布、未出生产包、未部署。

- PR：https://github.com/supdger/sandadmin/pull/118
- 查询时 state：`OPEN`
- 查询时 mergedAt：`null`
- 查询时 mergeable：`MERGEABLE`
- 查询时 mergeStateStatus：`UNSTABLE`（GitHub 检查当时仍在跑；不代表慢档全绿）
- 更新后分支头：`d7b38448ae58c8983cef3d9ee55178c613e5087c`
- 更新方式：`git push origin feat/observability-base`（普通 push；未 force push）

## 开工时主线核对

- 开工时 `origin/main`：`ec6bb8798b153ebe09b07641d08dc2551b31db16`
- 已核对 `1cd67b2a478c426346f1ac4bc55e5c5b32435717` 是该 `origin/main` 的祖先：是
- 开工时 PR118 分支头：`3fbee6ff58296f662557ce887fc229d0973976ae`
- 开工时相对 `origin/main`：落后 45 个提交、超前 3 个提交；GitHub 查询为 `OPEN` / `DIRTY`
- 合并后本地相对 `origin/main`：落后 0、超前 4（原 3 个分支提交 + 1 个 merge commit）
- 推送前再次 fetch：`origin/main` 仍为 `ec6bb8798b153ebe09b07641d08dc2551b31db16`，远端分支仍停在 `3fbee6ff58296f662557ce887fc229d0973976ae`，未被别人抢先更新

## 冲突与解法

执行的是 `git merge origin/main`，没有 rebase、没有 reset --hard、没有 force push、没有 `--no-verify`。

发生冲突：是，6 个文件。

1. `server/config/middleware.php`
   - 保留主线新增的 `RuntimeGuardMiddleware` 最外层生命周期守卫；
   - 保留本分支新增的 `RequestContextMiddleware`，放在 `SecurityHeadersMiddleware` 之后、`CorsMiddleware` 之前；
   - 最终顺序：`RuntimeGuard` → `SecurityHeaders` → `RequestContext` → `Cors` → `Csrf`。

2. `server/src/Http/RequestContextStore.php`
   - 保留主线意图：`RequestContext` 改走 `ContextStoreInterface` / `ScopedContextStore` 请求作用域，支持 `clear()` 与 `assertResidueFree()`；
   - 保留本分支意图：`ensure()` 作为 request_id 唯一入口，合法透传 `x-request-id`、否则生成，并绑定 `RequestScope` 供结构化日志注入；
   - 合并后 `set/get` 使用主线的请求作用域 API，`ensure(Request $request)` 只负责读入站头并初始化上下文。

3. `server/src/Http/Middleware/AuthMiddleware.php`
   - 使用 `RequestContextStore::ensure()` 取同一个 request_id；
   - 认证成功后用主线的作用域 API `set(new RequestContext(...))` 写入用户上下文；
   - 不恢复旧的第二套 request id 生成逻辑。

4. `server/src/Http/Middleware/CsrfMiddleware.php`
   - 保留本分支已收口到 `RequestContextStore::ensure()` 的拒绝响应 request_id；
   - 删除主线旧辅助方法带来的重复生成路径。

5. `server/src/Http/Middleware/ErrorMiddleware.php`
   - 保留 `ensure()` 统一入口；
   - `currentRequestId()` 改用主线作用域 API `get()`；
   - 不恢复旧的 `RequestIds/RequestHeaders` 重复注入。

6. `server/tests/Support/HttpStack.php`
   - 保留主线新增的 `RuntimeGuardMiddleware`、`Context::reset/destroy` 请求生命周期模拟；
   - 按本分支收口后的构造签名连接 `ErrorMiddleware` / `AuthMiddleware`，不再单独传 `RequestIds/RequestHeaders`。

为解决两边语义冲突而做的直接适配（不是新功能）：

- `server/tests/Unit/Http/RequestContextStoreTest.php`
- `server/tests/Unit/Http/Middleware/RequestContextMiddlewareTest.php`
- `server/tests/Unit/Http/ControllerRequestIdTest.php`

这些测试改为按主线请求作用域模型 `Context::reset()/destroy()` 模拟请求边界，并把旧 `get($request)` / `set($request, ...)` 调用改为作用域 API。

- `server/docs/observability/trace-context.md` 只修正一行存储描述：`RequestContextStore` 不再挂 `Request::$context`，而是请求作用域 `ContextStoreInterface`。

## 本地检查结果

未启动本机隔离测试库，未建库，未跑需要数据库的慢档/全矩阵。

1. `cd server && vendor/bin/phpunit --testsuite unit`
   - 结果：通过
   - 证据：`OK (900 tests, 7435 assertions)`

2. `cd server && vendor/bin/phpstan analyse --no-progress`
   - 首次结果：未通过环境内存门槛，PHPStan 子进程达到 PHP `memory_limit=128M` 后崩溃（不是代码错误报告）
   - 复跑命令：`vendor/bin/phpstan analyse --no-progress --memory-limit=1G`
   - 复跑结果：通过，`[OK] No errors`

3. `PHP_INI_SCAN_DIR=/tmp/devin-php-ini-pr118 tools/pre-merge.sh --fast`
   - 结果：通过，输出末尾为 `全部门禁通过`
   - 说明：`/tmp/devin-php-ini-pr118` 只放了临时 `memory_limit=1G`，用于避免本机 PHP 默认 128M 导致 PHPStan 崩溃；未改仓库 PHP 配置
   - 快档包含并通过：PHP 语法、模块测试目录、契约一致性、危险函数扫描、输入输出禁令扫描、出站 HTTP 原语扫描、dev-only 引用、TypePHP diff 扫描、strict types、PHPStan、deptrac、命名自查、基线只减不增、前端 install/typecheck/eslint/vitest、PHPUnit unit
   - TypePHP diff 扫描为 `FAIL=0`，但有 `WARN=2`：`RequestContextStore.php:71 bind()`、`TaskExecutor.php:57 bind()`；按现有门禁输出为 WARN，不阻断
   - 前端 vitest：`125` 个 test files passed，`536` passed、`2` skipped；运行中有 Node `localStorage` ExperimentalWarning/jsdom navigation warning，但未失败

4. 额外定点验证（不需要数据库）：`cd server && vendor/bin/phpunit tests/Integration/Http/RequestPipelineTest.php`
   - 结果：通过
   - 证据：`OK (8 tests, 179 assertions)`

5. `composer install --no-interaction`
   - 结果：成功
   - 备注：安装/发布脚本按骨架覆盖了 `server/webman` 与 `server/windows.php`；这两个文件已按 index 恢复原样，未把该副作用带入提交。

## 推送后远端状态

- 远端分支 `feat/observability-base` 已更新到：`d7b38448ae58c8983cef3d9ee55178c613e5087c`
- 该 merge commit 的父提交：
  - `3fbee6ff58296f662557ce887fc229d0973976ae`（原 PR118 分支头）
  - `ec6bb8798b153ebe09b07641d08dc2551b31db16`（开工时 `origin/main`）
- 推送后 PR 查询：
  - `state=OPEN`
  - `mergedAt=null`
  - `headRefOid=d7b38448ae58c8983cef3d9ee55178c613e5087c`
  - `mergeable=MERGEABLE`
  - `mergeStateStatus=UNSTABLE`
- 最后一次查询时 GitHub Actions：dependency-audit、merge-gates 的 phpunit/phpstan/security-regression 已显示 `SUCCESS`（push/PR 两组重复检查各一条）；merge-gates 的 `快档：pre-merge --fast` 仍显示 `IN_PROGRESS`。本结果不把远端检查写成全部通过，也不把主线慢档写成已经全部绿。

## 明确未做事项

- 未合入第 118 号单或任何其他单
- 未关闭第 118 号单
- 未发布、未出生产包、未部署
- 未启动本机隔离测试库、未建库
- 未做 12k、未做第 128 号后续、未另造新项
- 未改 `feat/graceful-drain`、`feat/graceful-drain-1128`、`feat/route-permission-gate`、`feat/outbound-http`
- 未 rebase、未 force push、未 reset --hard、未使用 `--no-verify`
