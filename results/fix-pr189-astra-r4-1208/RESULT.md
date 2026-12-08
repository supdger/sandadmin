已修复 PR #189 剩余 2 项缺口并推送 `feat/step2-unified-1208`：`65d3c37 fix(step2): 绑定插件主体并收紧 TOAST 阈值验证`。
`BizKernel::fromRegistry()` 已幂等复用同一进程宿主插件账本；HTTP/任务/文件入口不再接受外部自报插件主体，改按宿主注册绑定反查，未注册主体 fail-closed。
TOAST 集成断言已改为实测 `non_toast_bytes + 1` 阈值，证明不计 TOAST 不超限、计入 TOAST 后超限且 `--probe` 返回 `BYTE_LIMIT_EXCEEDED`。

## 变更要点

- `ConnectionRegistry::resolvePluginScope()` 支持已绑定后的安全幂等复用；显式传入不同插件账本对象仍抛出“禁止替换”。
- 新增 `PluginExecutionCatalog`：HTTP 绑定由契约构建产物 `plugin-routes.generated.json` 的 `bindings` 提供；任务绑定由宿主任务处理器工厂声明；文件用途绑定由宿主登记目录声明。未命中绑定直接拒绝。
- 新增全局 `PluginExecutionMiddleware`：契约插件生产 HTTP 路由按 method+path+handler 精确核对后进入 `BizKernel` 受控插件执行上下文；同路径换绑 handler 明确拒绝，契约外路由不受影响。
- `PluginTaskHandler` 删除自报 `pluginCode()`；`TaskExecutor` 只按宿主任务类型绑定签发插件身份。
- `FileRuntime` 改为按宿主登记的文件用途键反查插件主体。
- 契约构建器现在把插件 operation 的 method/path/handler/plugin 主体绑定写入 `plugin-routes.generated.json`。
- 当前仓内尚无生产契约插件路由、插件任务或插件文件用途；对应绑定为空时全部 fail-closed，不允许调用方伪造主体进入。

## 验证证据

- `bash tools/pre-merge.sh --fast`：全部门禁通过（含 contract-build --check、TypePHP diff 扫描、PHPStan max、前端 540 tests、PHPUnit unit 1592 tests）。
- `cd server && vendor/bin/phpstan analyse --no-progress --memory-limit=1G`：OK, no errors。
- `cd server && vendor/bin/phpunit --testsuite unit`：1592 tests / 9906 assertions，OK（仅既有 5 条 PHPUnit deprecation 提示）。
- PG 15 隔离库（本机 docker `sandadmin-pr189-pg15`）：
  - `ConnectionRegistryIntegrationTest`：4 tests / 128 assertions，OK；覆盖 HTTP、任务、文件三入口、角色隔离、观测计数、日志脱敏及伪造 HTTP/file 主体拒绝。
  - `OnlineChangeProbeTest`：3 tests / 66 assertions，OK；TOAST 用例实测 `toast_bytes > 0`、目录统计总字节等于 PG 总关系容量、`non_toast_bytes < limit` 且 `total_bytes > limit`。
- `python3 tools/naming_check.py code ...`：本次改动相关 src/tests 文件均通过，无输出。
- 未触碰 `pet_retail`、进销存、旧 `sand-package` 或封存 `0001-0007` SQL。

## 独立验收

- `dv-verifier-swe` 复核结论：通过，可以提交；其实跑结果同上，并纠正首轮汇报中连接注册表集成测试数量（4/128 而非 7/194）。
- 记录项（非本切片阻断）：legacy 插件路由不在契约绑定面内；任务入口未绑定 guard 尚无直接单测。

## Git

- Commit：`65d3c37 fix(step2): 绑定插件主体并收紧 TOAST 阈值验证`
- Push：已普通推送 `origin feat/step2-unified-1208`（`2c459a0..65d3c37`），未新建 PR、未合并 PR、未 force push。

=== RUN COMPLETE ===
