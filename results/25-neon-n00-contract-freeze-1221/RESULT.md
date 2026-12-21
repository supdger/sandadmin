# Neon N00 全局契约冻结执行结果

- 模型：gemini-4-neon-medium | 退出码：0 | 耗时：652s
- 分支：feat/1x-n00-plugin-lifecycle-contract-freeze-1221（HEAD: 313a23b）
- PR：https://github.com/supdger/sandadmin/pull/249

## Neon 报告

正在运行 `bash tools/pre-merge.sh --fast` 全量快速门禁，完成后将汇总结果并继续提交流程。
已清理 PHPStan 过期缓存并补齐 `node`/`pnpm` 路径，正在重新执行 `bash tools/pre-merge.sh --fast`。
已清除旧工作区残留的 PHPStan 容器缓存，正在重新执行 `bash tools/pre-merge.sh --fast` 做全量门禁复核。
施工包 **N00：1.x 插件全生命周期与核心剥离全局契约冻结** 已完成、本地快速门禁全绿、已清理临时缓存并提交 PR。

### PR 链接
- https://github.com/supdger/sandadmin/pull/249
- 分支：`feat/1x-n00-plugin-lifecycle-contract-freeze-1221`（commit `313a23b`，含 DCO `Signed-off-by`）

### 修改文件列表

**N00 核心契约源文件（3 个）**
- [contract/openapi.yaml](file:///Users/supdger/agent-work/assistant/25-neon-n00-contract-freeze-1221/repo/contract/openapi.yaml)
- [contract/api-conventions.md](file:///Users/supdger/agent-work/assistant/25-neon-n00-contract-freeze-1221/repo/contract/api-conventions.md)
- [server/plugin/sandadmin/contract/kernel-api-surface.json](file:///Users/supdger/agent-work/assistant/25-neon-n00-contract-freeze-1221/repo/server/plugin/sandadmin/contract/kernel-api-surface.json)（新建）

**`php tools/contract-build` 最小机械同步产物（26 个，零手改运行时业务代码）**
- [server/plugin/sandadmin/contract/openapi.yaml](file:///Users/supdger/agent-work/assistant/25-neon-n00-contract-freeze-1221/repo/server/plugin/sandadmin/contract/openapi.yaml)
- [server/plugin/sandadmin/src/Contract/Generated/ErrorCodeRegistry.php](file:///Users/supdger/agent-work/assistant/25-neon-n00-contract-freeze-1221/repo/server/plugin/sandadmin/src/Contract/Generated/ErrorCodeRegistry.php)
- [server/plugin/sandadmin/resource/translations/zh_CN/error.php](file:///Users/supdger/agent-work/assistant/25-neon-n00-contract-freeze-1221/repo/server/plugin/sandadmin/resource/translations/zh_CN/error.php)
- [admin-web/src/api/v1/contract.generated.ts](file:///Users/supdger/agent-work/assistant/25-neon-n00-contract-freeze-1221/repo/admin-web/src/api/v1/contract.generated.ts)
- 其余 22 份 `source_hash` 同步产物（`route.generated.php`、`plugin-routes.generated.json`、`connection-budget.generated.json`、`PermissionRegistry.php`、`McpToolRegistry.php`、`PluginHttpInvoker.php` 及 `tests/Contract/Generated/*ContractTest.php`）

### 8 项冻结契约核对结果

| 序号 | 冻结项 | 核对结果 |
| --- | --- | --- |
| 1 | 生命周期动作、状态与错误码 | 已冻结 7 态持久状态（`installing`/`disabled`/`enabled`/`upgrading`/`uninstalling`/`uninstalled`/`broken` + 历史 `installed` 兼容说明）、6 态派生运行状态、6 态申请单状态（含 `recovering`/`failed`）、完整状态迁移表、L0–L4 锁顺序、幂等键、目标启停接口（`/api/admin/v1/plugins/{plugin_code}/enable`、`disable`）及 27 个新增标准错误码；现有 129 条运行路由（含内置 AI）保持不删不改，留待 `N10/N11` 切换。 |
| 2 | 插件运行清单与发现契约 | 已冻结 `GET /api/admin/v1/plugins/runtime`（位于动态 `{plugin_code}` 之前）与 `PluginRuntimeManifest` / `PluginRuntimeItem` DTO；明确停用事务提交后后端 0 延迟拦截（`403 PLUGIN_DISABLED`），不依赖 5s TTL。 |
| 3 | 网页通道二次验证（sudo）契约 | 已冻结网页通道五项硬条件、`/api/admin/v1/security/sudo/challenges`、`verify` 与一次性 `SudoApprovalToken`；统一网页与 CLI 申请表；明确 D03 卸载保留数据、`purge_data=true` 一律 `422 PLUGIN_PURGE_FORBIDDEN`，1.0 不开放网页删表。 |
| 4 | 插件 `manifest.json` 完整结构契约 | 已冻结 `PluginManifestSpec` 与 `x-plugin-manifest-contract`：沿用 `databases` 并补齐 `database_requirements`（版本下限 + PG 扩展）、`migrations`、`sand_system_plugin_object` 对象所有权红线（禁止插件自报前缀取得删表权）、前端入口、权限/菜单、D02 ZIP `plugin/<app>/` 与 `plugin\...` 命名空间。 |
| 5 | 路由、权限、错误码及扩展点命名规范 | 已在 `x-plugin-naming-rules` 与 `api-conventions.md` 冻结业务插件命名格式、保留字禁止清单（`system`/`host`/`sandadmin`/`core`/`kernel`/`default`/`pgsql`/`mysql` 等）与跨插件冲突规则（含已卸载保留数据插件前缀保护）。 |
| 6 | 运行时版本及不可变 `assembly` 装配代次协议 | 已在 `x-assembly-contract` 与 `AssemblyManifestSpec` 冻结 `server/config/plugin/sandadmin/assembly/`、`assembly.php` 指针、11 类必选成员与 SHA-256 校验、`ContractIntegrityGuard` fail-closed 规则及 reload vs 整实例替换边界。 |
| 7 | 历史迁移接管契约（D01） | 已在 `x-migration-bridge-contract` 与 `MigrationBridgeReceipt` 冻结宿主 `0015–0040` 退役区间、宿主从 `0041` 续编、PG `sand-ai-migration-bridge` 接管顺序、MySQL 历史数据保留与导出策略及 16 条权限映射（`ai:*` → `sand_ai:*`）。 |
| 8 | 公开内核 API 面与开发期 CRUD MCP 剔除契约 | 已新建 `server/plugin/sandadmin/contract/kernel-api-surface.json`，按 `stable_contract` / `controlled_service` / `plugin_owned_capability` / `internal_forbidden` / `host_injected_infra` 分级冻结符号边界、D04 `KernelPaths` 双模红线及开发期 CRUD MCP 生产零残留剔除验收标准。 |

### 门禁实跑结果
- `php tools/contract-build --check`：`PASS 产物与契约源一致`（26 份产物）
- `bash tools/pre-merge.sh --fast`：**全部门禁通过**（exit code `0`）：
  - PHP 语法检查、模块测试目录检查（11/11）、路由权限门禁（129/129）、安全三扫描、测试完整性与静态豁免、数据库目标 fail-closed 回归、dev-only 引用门禁（2001 文件）、双库迁移内容门禁（`issues=0`）、TypePHP diff 扫描（`FAIL=0`）、strict types、基线只减不增：全部 PASS
  - PHPStan level max：`[OK] No errors`
  - deptrac：`0 violations`
  - 前端：`pnpm install --frozen-lockfile`、`tsc --noEmit`、`eslint`、`vitest run`（138 test files）全部 PASS
  - PHPUnit unit 套件：`1943 tests, 11356 assertions` PASS
- 提交后复查：`naming_check.py`（`code`/`notes`/`terms` 针对 `origin/main...HEAD`）与 `contract-build --check` 全部 PASS，已清理 `.phpunit.cache` 临时产物，工作区干净。

=== RUN COMPLETE ===
