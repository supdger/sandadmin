# SandAdmin 后端

此目录是 SandAdmin 的标准 Webman/Workerman 后端宿主。1.x 内核权威源码在 `plugin/sandadmin/src/`，`app/` 是宿主薄壳，`config/`、`public/`、`support/`、`start.php`、`composer.json`、`.env.example` 支撑运行。SandAdmin 衍生自 SaiAdmin 6.x 并独立维护，不是 SaiAdmin 官方发行版。

0.x 的 `supdger/sand-core` 与 `supdger/sand-package` 载荷已从主仓依赖清退。`plugin/` 预留给尚未发布到 Packagist 的自有后端插件源码，不是 Composer `vendor/`，也不是第三方运行产物副本。

`plugin/sandadmin/deploy/systemd/` 保存示例 systemd 单元；`plugin/sandadmin/bin/` 保存迁移与任务 CLI；`plugin/sandadmin/tests/` 保存宿主验证入口。Composer 安装不创建数据库、不执行迁移、不启停服务。数据库、部署边界、生产配置和升级回退见根目录 [DEPLOYMENT.md](../DEPLOYMENT.md)；支持周期和弃用政策见 [SUPPORT.md](../SUPPORT.md)。

## 运行要求

- PHP >= 8.4；
- PostgreSQL 15+ 或 MySQL 8.4 LTS+；
- Redis 只在会话、缓存或限流选择 Redis 驱动时必需；
- 迁移统一走 `plugin/sandadmin/bin/migrate.php` 与 `sand_system_schema_migration` 账本；失败现场由 `sand_system_migration_attempt` 开放意图阻断，人工诊断后用 `reconcile` 结案，绝不自动重放。
- 结构与步骤摘要以 `plugin/sandadmin/database/migrations/schema-contract.json`（PostgreSQL）和 `plugin/sandadmin/database/migrations/mysql/schema-contract.json`（MySQL）为准；候选必须由干净参考库实际升级并演练 down 后生成，CI 按 PG15/PG17/MySQL8.4 逐字节复核。

Webman 是本项目使用的底层框架；其框架文档可在 [Webman 文档](https://webman.workerman.net/) 获取。框架的来源和授权不能替代 SandAdmin、SaiAdmin 及其他第三方组件的署名要求，完整说明见根目录 [NOTICE](../NOTICE)。

## 插件开发

插件开发者先看根仓 `.agents/skills/sandadmin1x-plugin/references/contract.md` 与 `packaging.md`，再核对根 `catalog.json`。1.x 插件使用包内 `server/` 后端源与 `admin-web/` 前端源，由宿主前端构建期收集；未发包的自有后端插件源码只能放在 `server/plugin/`，不得放进 `vendor/`。


## 数据库连接安全

- 生产与跨主机连接默认 `verify-full`；`localhost`、内网 IP 和容器服务名都按跨主机处理，只有 `dev/local/test` 中字面 `127.0.0.1`/`::1` 可使用本地例外。
- `verify-full` 必须配置可读 CA 绝对路径；客户端证书与私钥必须成对配置，生产私钥不能向组/其他用户开放。PostgreSQL 固定关闭 GSSAPI 加密协商，使用 libpq `sslmode=verify-full`。
- 只支持 `DB_CONNECTION_MODE=direct` 主库直连；事务池、语句池或代理连接模式会在启动门禁拒绝。
- 非生产跨主机明文例外必须同时显式开启 `DB_ALLOW_INSECURE_TRANSPORT` 并填写 `DB_INSECURE_TRANSPORT_REF` 审批/审计引用；生产任何关闭加密声明都会拒绝启动。
- 迁移 CLI 不读取 `.env`：目标优先级为 `--dsn`、`SAND_TEST_DB_URL`（生产跳过）、`DB_URL`、离散 `DB_*` 环境变量。

## 测试

- 单元测试：`vendor/bin/phpunit -c plugin/sandadmin/phpunit.xml.dist --testsuite unit`，不需要数据库。
- 集成测试：`vendor/bin/phpunit -c plugin/sandadmin/phpunit.xml.dist --testsuite integration`，从环境变量 `SAND_TEST_DB_URL` 读目标数据库连接串。目标库必须是专用测试库：用例间会清空 `sand_system_*` 相关表并自建夹具账号，不要指向在用的开发库或生产库。
- 合并前完整快档在仓库根执行：`tools/pre-merge.sh --fast`。
