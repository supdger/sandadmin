# SandAdmin 后端

此目录是 SandAdmin 的 Webman/Workerman 后端宿主。1.x 内核权威源码在 `src/`，`app/` 是宿主薄壳，`config/`、`public/`、`support/`、`start.php`、`composer.json`、`.env.example` 支撑运行。SandAdmin 衍生自 SaiAdmin 6.x 并独立维护，不是 SaiAdmin 官方发行版。

当前仓库仍处在 0.x 向 1.x 迁移期：`supdger/sand-core` 是 legacy 兼容层，不接收新功能；`supdger/sand-package` 是下线中的旧安装器，能力收进内核 PackageOps。Composer 可能把它们发布到 `plugin/sandadmin/`、`plugin/sandpackage/` 等运行目录，这些目录不是 1.x 内核源码权威，也不是新插件开发位置。

`deploy/systemd/` 保存示例 systemd 单元；`bin/` 保存迁移与任务 CLI；`tests/` 保存宿主验证入口。Composer 安装不创建数据库、不执行迁移、不启停服务。数据库、部署边界、生产配置和升级回退见根目录 [DEPLOYMENT.md](../DEPLOYMENT.md)；支持周期和弃用政策见 [SUPPORT.md](../SUPPORT.md)。

## 运行要求

- PHP >= 8.4；
- PostgreSQL 15+ 或 MySQL 8.4 LTS+；
- Redis 只在会话、缓存或限流选择 Redis 驱动时必需；
- 迁移统一走 `bin/migrate.php` 与 `sand_system_schema_migration` 账本；失败现场由 `sand_system_migration_attempt` 开放意图阻断，人工诊断后用 `reconcile` 结案，绝不自动重放。
- 结构与步骤摘要以 `database/migrations/schema-contract.json`（PostgreSQL）和 `database/migrations/mysql/schema-contract.json`（MySQL）为准；候选必须由干净参考库实际升级并演练 down 后生成，CI 按 PG15/PG17/MySQL8.4 逐字节复核。

Webman 是本项目使用的底层框架；其框架文档可在 [Webman 文档](https://webman.workerman.net/) 获取。框架的来源和授权不能替代 SandAdmin、SaiAdmin 及其他第三方组件的署名要求，完整说明见根目录 [NOTICE](../NOTICE)。

## 插件开发与退役链路

插件开发者不要按 sand-package 旧安装器文档或 `plugin/` 运行目录理解 1.x 契约；先看根仓 `.agents/skills/sandadmin1x-plugin/references/contract.md` 与 `packaging.md`，再核对根 `catalog.json`。1.x 插件使用包内 `server/` 后端源与 `web/` 前端源，由宿主前端构建期收集。

`composer.json` 中 `extra.sandadmin.frontend-path` 指向 `sandadmin-artd`、`support/sand-publish.php` 复制前端源码、zip 内携带或拷贝 `sandadmin-artd/` 目录树，均属于 0.x 迁移期兼容链，已退役为旧约定；不要为新插件或新页面沿用。

## 测试

- 单元测试：`vendor/bin/phpunit --testsuite unit`，不需要数据库。
- 集成测试：`vendor/bin/phpunit --testsuite integration`，从环境变量 `SAND_TEST_DB_URL` 读目标数据库连接串。目标库必须是专用测试库：用例间会清空 `sand_system_*` 相关表并自建夹具账号，不要指向在用的开发库或生产库。
- 合并前完整快档在仓库根执行：`tools/pre-merge.sh --fast`。
