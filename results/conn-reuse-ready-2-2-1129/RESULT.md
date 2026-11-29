# RESULT — conn-reuse-ready-2-2-1129

## 结论

已完成 10g 第 2 段 2-2（3I-5b / HR7-a）：进程内 PostgreSQL 连接复用、断线懒重建、请求/任务收尾残留事务断言，以及 `/health/ready`。修复单已开，保持 OPEN 未合并，交技术总监验收。

## 模型记录

- 任务要求模型：`swe-2-1-high`。
- 本轮会话系统运行标识为 SWE-2.1 High；`model.txt` 也是 `swe-2-1-high`。本地 `~/.local/share/devin/cli/sessions.db` 中，前两次同任务会话记录为 `swe-2-1-high`；本次续跑会话 `hail-enquiry` 的 `model` 字段为空，message metadata 未查到 `generation_model`，所以没有更强的本地机器记录可引用。
- 本轮未派任何子代理；不存在本轮子代理模型偏离。

## 主线与分支

- 开工前再次 fetch 后核到的 `origin/main` 完整 SHA：`9f9312c0071e3a874f6343b14c20d0b70d7d4b8e`。
- `HEAD` 以该主线尖为直接祖先：`merge-base = 9f9312c0071e3a874f6343b14c20d0b70d7d4b8e`。
- 分支：`fix/conn-reuse-ready-2-2-1129`
- 分支尖完整 SHA：`2cce5c806b19053a8543aa708027014452f17213`
- 修复单：<https://github.com/supdger/sandadmin/pull/139>
  - state：`OPEN`
  - mergedAt：`null`
  - mergeStateStatus：`CLEAN`（GitHub 检查结果口径，不代表已合并）
- 差异范围：`48 files changed, 1647 insertions(+), 73 deletions(-)`。
- 提交序列：
  - `0e3320e0413ce04eeb92ea2896b355901b1e2e49` Add process database reuse and readiness probe
  - `6cac928e9d7c5c5148d96943357a3c0f978ff909` Assert residual ORM transactions at request end
  - `02d7ce4b692b2854c03460bcf7a3bc5f3f15b775` Tighten pooled transaction cleanup naming
  - `22b8e8610e9d6c3da1d5f1f29c6d1711725442b4` fix: close transaction residue cleanup gaps
  - `fd41fa3001edc9ce32d42eb76722236409e0ddff` fix: reject read-only databases in readiness
  - `2cce5c806b19053a8543aa708027014452f17213` test: clarify doctrine residue test name

## 做了什么

- 新增 `ProcessDatabase`：webman 每个进程复用同一物理 PostgreSQL 连接；DBAL 与直接 PDO 接缝共享同一连接；连接只在 worker 内首次使用时建立，不由父进程 fork 继承。
- 连接探活与断线懒重建：每个请求/任务执行单元第一次取连接时探活；连接类故障后下一次执行单元重建，不假装失败中的事务还能继续。
- 请求收尾断言：`RuntimeGuardMiddleware` 在 finally 链里检查进程 PDO/DBAL、ThinkORM、Illuminate 连接残留事务；发现残留先尽力回滚，再让当前执行单元失败。
- 任务 worker 每轮按执行单元重置探活标记并在收尾断言；文件、任务、通知/公告/生命周期、限流等宿主用库入口改走统一进程连接入口。
- 新增 `GET /health/ready`：检查数据库可写性、宿主迁移目录与账本版本一致性、以及本部署已启用的 Redis；三项取 AND。`/health/live` 没有改成依赖数据库或 Redis。
- 契约、生成路由、生成注册表、前端契约类型、路由权限门禁与相关测试同步更新。

## 本地验证与退出码

隔离 PostgreSQL：`127.0.0.1:25443`，库 `iso1129pg`。口令只从本项需要的 `postgresql_iso1129_pg_rw.password` 读取；本文不记录口令。

1. `php bin/migrate.php status`：退出码 0；host 0001–0007 均为 `up applied`。
2. `vendor/bin/phpunit --testsuite integration --filter 'ProcessDatabasePgTest|ReadinessCheckerPgTest' --do-not-cache-result`：退出码 0；`OK (11 tests, 106 assertions)`。
3. `vendor/bin/phpunit --testsuite integration --do-not-cache-result`：退出码 0；`OK (232 tests, 1304 assertions)`。
4. `php -d memory_limit=512M vendor/bin/phpstan analyse --no-progress`：退出码 0；`[OK] No errors`。
5. 第一次直接跑 `bash tools/pre-merge.sh --fast`：退出码 1；唯一失败点是本机 PHP CLI 默认 `memory_limit=128M` 导致 PHPStan parallel worker 崩溃，不是代码报告。
6. 用任务目录外置 `PHP_INI_SCAN_DIR`（只写 `memory_limit=512M`，未改仓库门禁脚本）重跑 `bash tools/pre-merge.sh --fast`：退出码 0；末尾 `全部门禁通过`。其中包括 PHP 语法、模块测试目录、契约一致性、路由权限门禁、危险函数/输入输出/出站原语扫描、dev-only、TypePHP diff、strict types、PHPStan、deptrac、命名自查、基线只减不增、前端 install/tsc/eslint/vitest、PHPUnit unit `OK (1045 tests, 8003 assertions)`。
7. 真起 webman（`127.0.0.1:18999`，1 个 web worker）验证后已停止：
   - `GET /health/live` → HTTP 200，body `{"status":"ok","message":"服务存活"}`。
   - `GET /health/ready` → HTTP 200，body 中 `database.status=ok`、`redis.status=disabled`、`migration.status=ok`、`applied=7`、`pending=0`、`current=0007`、`expected=0007`。
   - 终止本次 webman 验证进程自己持有的 PostgreSQL backend 后再次请求 `/health/ready` → HTTP 200；backend pid 从 `31220` 变为 `31308`，确认断线后懒重建。没有终止其他任务或 unrelated 连接。
8. 防泄漏扫描：用本项需要的 PostgreSQL 口令精确比对 `git diff origin/main...HEAD`；结果 `scan=pass no-needed-pg-password-in-diff`。`git ls-files` 中 `.env`、`.key`、`.pem` 计数为 0。未读取无关库口令。

## CI / 快档

PR #139 上两套触发（push 与 pull_request）的相关检查均通过：

- `快档：pre-merge --fast（本地同一套门禁）`：pass（2m45s 与 3m5s）
- `dependency-audit`：pass
- `phpstan`：pass
- `phpunit`：pass
- `postgres-integration-pg15`：pass
- `postgres-integration-pg17`：pass
- `security-regression`：pass

未把主线慢档或合入后主线检查写成全部绿；这里只记录本 PR 当前可见检查。

## Redis 未启用时的行为

本机及隔离环境没有可用 Redis 集成条件，本项没有假装做过真实 Redis 集成。实现按真实配置判断：只有 cache/think-cache/session/rate_limit 任一环节选择 Redis 驱动时，`/health/ready` 才执行 Redis ping；未启用 Redis 时返回 `checks.redis.status = disabled`，不参与 ready 否决。本次隔离验证中的响应即为 `disabled`。

## 边界确认

- 是否碰现有业务库或旧任务库：否。只使用任务指定的隔离 PostgreSQL `127.0.0.1:25443` / `iso1129pg`。
- 是否清空、drop 或 rebuild 非本任务新建的库：否。
- 是否停、清两套隔离库：否。
- 是否占用 5432、25540、25433、3306：否；webman 验证用 `127.0.0.1:18999`，已停止。
- 是否合入：否。
- 是否发布或出生产包：否。
- 是否做 HR6-b / M-13 优雅停机、摘流发版序列、stop_timeout、onWorkerStop 排空：否。
- 是否做 MySQL 方言迁移或抢另一项工作流文件/隔离库：否。
- 是否补 Redis 限流真实集成、限流过期行清理、仓库设置或新必过检查：否。

## 卡点 / 注意事项

- 本机 PHP CLI 默认 `memory_limit=128M` 会让 PHPStan parallel worker 崩溃；未改仓库门禁脚本。本地用任务目录外置 `PHP_INI_SCAN_DIR` 提到 512M 后快档全过；CI 的同一快档也全过。
- Vitest 输出有 jsdom/localStorage/canvas 警告，但 125 个测试文件通过；这不是本项新增失败。
- 当前实现按任务限定只落 PostgreSQL 写法；MySQL 方言仍属另一项，未触碰。
