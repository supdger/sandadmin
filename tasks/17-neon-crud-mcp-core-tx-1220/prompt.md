你是负责实现 SandAdmin 1.x「项目感知型 CRUD MCP」最核心底座的资深架构师，在当前 `supdger/sandadmin` 仓库的独立分支 `feat/crud-mcp-core`（基于 `origin/release/1x-sandai-ready-1219`）上完成编码、测试、提交（带 DCO）并推送开 PR。

## 严格文件边界（零冲突铁律）
**只允许新建或修改以下路径，严禁触碰其他任何业务代码、契约、迁移、CI 或其他包目录**：
- `tools/crud-mcp/schema/*.schema.json`（冻结五工具 `inspect_project` / `plan_crud` / `apply_crud` / `verify_crud` / `rollback_crud` 的 JSON Schema）
- `tools/crud-mcp/src/Contract/**`（冻结公共接口与不可变 DTO：`ProjectProbeInterface`、`CrudPlannerInterface`、`CandidateBuilderInterface`、`TransactionInterface`、`VerifierInterface`、`ProjectProfile`、`CandidatePlan`、`CandidateTree`、`RunManifest`、`RollbackResult`、`VerificationReport`、统一错误码）
- `tools/crud-mcp/src/Security/**`（可信仓库根、`realpath` 规范化、逐文件白名单、禁止路径 `vendor/`/`.env`/`tools/`/已发布迁移、防绝对路径/`../`/symlink/hardlink/大小写碰撞逃逸）
- `tools/crud-mcp/src/Workspace/**`（Git 工作区基线采集、read_set/write_set 摘要核验、独占文件写锁与并发检测）
- `tools/crud-mcp/src/Tx/**`（隔离候选树、受控调用 `tools/contract-build` 并收集全量差异、拒绝未知写入/插件变更/已发布迁移变更/未授权删除、持久化 `run_manifest` + SHA256 + before/after 快照、单文件原子替换、部分失败补偿与崩溃恢复、幂等重复 apply、安全 `rollback_crud` 严禁 `discard_edits` 且检测到人工修改即整体拒绝破坏性回滚）
- `tools/crud-mcp/bin/fs-guard.py`（跨平台路径与链接安全守卫辅助脚本）
- `tools/crud-mcp/phpunit.xml.dist`、`tools/crud-mcp/phpstan.neon.dist`、`tools/crud-mcp/tests/bootstrap.php`
- `tools/crud-mcp/tests/Security/**`、`tools/crud-mcp/tests/Workspace/**`、`tools/crud-mcp/tests/Tx/**`、`tools/crud-mcp/tests/fixtures/transaction/**`

## 核心工程要求
1. 所有 PHP 文件 `declare(strict_types=1);`，满足仓库 TypePHP 静态检查（无变量函数调用/无动态可变调用）与命名规范（变量名不超过 3 词、无空泛 `Data`/`Info` 后缀）。
2. 复用 `server/vendor/autoload.php` 已有依赖，**禁止新增 composer 依赖或修改 `composer.json`**。
3. 严禁修改任何真实业务文件、`contract/openapi.yaml`、`database/migrations/`、`AGENTS.md` 或 `.agents/`。
4. 编写完整、扎实的表驱动 PHPUnit 测试，覆盖：
   - 绝对路径、`../`、symlink 逃逸、硬链接、大小写碰撞、禁止路径（`vendor/`、`.env`、已发布迁移）；
   - 并发写锁（两个并发执行者只有一个获得写权）；
   - 重复 `apply` 幂等（不增加重复文件/迁移）；
   - 写入中途异常注入与强制中断后的安全恢复（或明确标 `recovery_required`）；
   - 人工修改任一目标文件后，`rollback_crud` 必须整体拒绝且 0 字节覆盖/删除；
   - 重复 `rollback` 零写入；已提交状态拒绝自动源码回滚。
5. 运行 `tools/crud-mcp` 独立 PHPUnit 与 PHPStan（level max）全部通过，并跑 `tools/typephp_check.php` 和 `tools/naming_check.py` 确认 0 FAIL。
6. 使用 `git commit -s` 带 DCO 提交到 `feat/crud-mcp-core` 并 `git push -u origin feat/crud-mcp-core`，用 `gh pr create --base release/1x-sandai-ready-1219` 开 PR（标题 `feat(crud-mcp): add frozen contracts and atomic transaction/security engine`）。
7. 最后输出简明中文报告（含 PR 链接、commit SHA、文件清单与全部测试命令及结果）。
