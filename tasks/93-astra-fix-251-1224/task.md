你现在在当前工作目录（PR #251 分支 `feat/1x-n01-lifecycle-db-schema-1221`）彻底修复第 91 批 Sol 复审指出的最后 2 处 P1。

## 铁律
- 严禁修改 PostgreSQL 与 MySQL 的 `0015–0040` 共 104 份历史迁移文件（逐字节不变）。
- 保留 `#268` 已清退的 AI 契约，不破坏与 `origin/main` 的无冲突状态。

## 必须修复的 2 处 P1
1. **旧卸载日志不得误删重装后的插件目录或覆盖新代账本**：
   - 定位：`PackageJournal.php:138–147`、`PackageExecutor.php:129–135,460–470`。
   - 修复：在卸载日志中绑定安装代次/操作 ID 与目录指纹；同名重装前先结案/校验待恢复日志；即使提交卸载后清理故障留下旧日志，经真实 CLI 重装后再连续执行两次 `recover`，新目录、版本、manifest、账本状态及执行资格均保持，且旧回滚快照绝不覆盖新代账本。补齐单测。
2. **首装与重装走 `disabled` -> `enabled` 的正式可达入口**：
   - 定位：`DbalPluginRegistry.php:69–93`、`contract/openapi.yaml:159` 及插件安装/启用入口。
   - 修复：正式入口完成首装和重装后落账本为 `disabled`，并提供可达的启用入口（调用 `recordEnable()`）转入 `enabled`（启用失败可重试）；同步刷新 OpenAPI/生成契约产物（保持 `#268` AI 清退结果）。补齐单测。

## 验证
- 跑通可用 PHPUnit（`PackageExecutorTest`、`PackageJournalTest`、`LifecycleSchemaN01Test`）、`php tools/check-db-schema.php`、PHPStan 与 `git diff --check`。提交用 `git commit -s`。
