你现在在当前工作目录（`supdger/sandadmin` 的 `feat/1x-n01-lifecycle-db-schema-1221` 分支，关联 PR #251）完成第 85 批 Sol 复审指出的最后 2 处 P1 并合入 `origin/main` 解决与 #268 的契约冲突。

## 严格规则
1. 严禁修改 PostgreSQL 与 MySQL 的 `0015–0040` 共 104 份历史迁移文件（必须逐字节不变）。
2. 禁止 force-push，禁止新建 PR，只在本分支上做干净提交（用 `git commit -s` 带 DCO，外层脚本也会兜底提交并推送）。

## 必须完成的 3 件事
1. **合入 `origin/main` 解决与 #268 的冲突**：
   - 执行 `git merge origin/main`，保留 `#268` 已清退的宿主 AI 路由/菜单/权限，并按合并后的 `contract/openapi.yaml` 统一重新生成契约产物（含 `admin-web/src/api/v1/contract.generated.ts`、`route.generated.php`、`PermissionRegistry.php` 等），确保契约一致性门禁全过。
2. **修复 P1-1：旧卸载日志不得误删重装后的插件目录**：
   - 定位：`server/plugin/sandadmin/src/Module/Package/PackageJournal.php:138–150`、`server/plugin/sandadmin/src/Module/Package/PackageExecutor.php:131–135,388–396`。
   - 修复：在卸载日志中绑定安装代次/目录指纹（或唯一操作 ID），并在同名重装前先结案/校验待恢复日志；即使卸载已提交后清理/结案失败留下旧日志，后续同名重装后再执行两次 `recover` 也绝不删除新目录或破坏新账本。补齐单元测试覆盖该场景。
3. **修复 P1-2：首装与重装走 `disabled` -> `enabled` 的可达业务入口**：
   - 定位：`server/plugin/sandadmin/src/Module/Package/DbalPluginRegistry.php:83–111` 及插件包安装/启用命令与服务。
   - 修复：首装与重装落账本为 `disabled`，并提供真实可达的业务启用入口（如 `tools/package-ops enable` 及服务层启用方法调用 `recordEnable()`）走通 `disabled` -> `enabled`，且启用失败后可幂等重试。补齐单元测试覆盖首装、重装启用及失败重试。

## 本地验证
- 若缺少 `server/vendor`，可跳过重装或仅跑可用检查；如有 `vendor/bin/phpunit` 与 `vendor/bin/phpstan`，跑通 `PackageExecutorTest`、`PackageJournalTest`、`LifecycleSchemaN01Test`、`php tools/check-db-schema.php` 和 `git diff --check`。
- 完成后简要汇报改动文件、测试结果与提交 SHA。
