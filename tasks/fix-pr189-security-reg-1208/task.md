在仓库 supdger/sandadmin 上，目标分支 `feat/step2-unified-1208`（PR #189，当前 HEAD `153f7b38`）。

上一提交 `153f7b38` 在 GitHub Actions 跑出 7/8 PASS，唯一失败是 `security-regression` 中的 `bash tools/assert-security-headers.sh`：
`FAIL - 服务未在预期时间内监听 127.0.0.1:19107`

根因指向 `153f7b38` 在 `server/support/bootstrap.php` 第 74 行新增的：
`support\Container::instance()->get(Sandadmin\Infra\Db\Connection\ConnectionRegistry::class)->freezeHostExecutionAssembly();`
在无库/默认配置启动 live webman 时抛出异常导致 worker 拒启。

### 修复要求
1. 本地实跑 `bash tools/assert-security-headers.sh` 复现 worker 启动报错（查看真实异常栈）。
2. 修复该启动崩溃，同时 **严禁削弱 `153f7b38` 刚修好的宿主装配冻结与防换表安全语义**（仍须保证进程内首次冻结后禁止替换插件账本、`PluginExecutionCatalog` 和任务工厂，预绑恶意账本仍 fail-closed）。
3. 实跑验证全部通过：
   - `bash tools/assert-security-headers.sh` 通过；
   - `bash tools/pre-merge.sh --fast` 通过；
   - `ConnectionRegistryTest` 与 PG15 `ConnectionRegistryIntegrationTest` 通过；
   - `python3 tools/naming_check.py code` 通过。
4. 普通 `git push origin feat/step2-unified-1208`（严禁 force push），不新建 PR，不合并 PR。
5. 结果写入 `RESULT.md`，首段写 3 行要点，末行输出 `=== RUN COMPLETE ===`。
