# SandAdmin 1.x Webman 双库压测与稳定性演练

本文记录 `tests/Benchmark/` 与 `scripts/bench/` 的可复跑口径、2026-12-21 云端容器实测基线，以及当前发现的稳定性瓶颈。数值只代表本文写明的机器和配置，不作为生产容量承诺。

## 覆盖范围

双库压测覆盖四个场景：

1. 鉴权后高频列表分页读：用户、角色、仪表盘活动记录（当前契约没有独立“日志列表”接口，活动记录是现有审计/日志型读面）。
2. 真实数据库写入 CRUD：角色创建、详情查询、更新、删除闭环；写请求带幂等键。
3. 并发登录与令牌校验：最多 5 路并发真实登录，随后高频调用 `/auth/me`。登录链保留真实验证码和限流，不放松安全开关。
4. 常驻内存水位：压测期间每 0.5 秒采一次 Webman worker RSS，输出前后差值、峰值和末段增量。

稳定性演练覆盖：

- 首次安装并发抢锁：只允许 1 个安装成功，其余请求必须被 409/403/503 fail-closed 拦截，管理员只能落库 1 个。
- Webman 平滑 reload：持续并发读期间执行 `php start.php reload -g`，目标是错误率为 0。
- 数据库断连重连：切断同库其他客户端连接后，后续鉴权请求必须自动恢复。

## 复跑命令

前置条件：仓库专用 checkout、PHP 8.4+、Docker、curl，`server/vendor` 已安装。

```bash
cd server && composer install && cd ..

# PostgreSQL 15/17 + MySQL 8.4 正式轮：每场景 10 秒，读并发 12。
PG_VERSIONS='15 17' RUN_MYSQL=1 \
  scripts/bench/run-dual-db.sh --output=/tmp/sandbench-full

# 快速自检：每场景 3 秒。
PG_VERSIONS=17 RUN_MYSQL=0 \
  scripts/bench/run-dual-db.sh --quick --output=/tmp/sandbench-pg17-quick

# 稳定性与故障演练。
scripts/bench/chaos-check.sh --db=pgsql --output=/tmp/sandchaos-pg
scripts/bench/chaos-check.sh --db=mysql --output=/tmp/sandchaos-mysql
```

脚本会启动一次性 Docker 数据库容器，结束时自动删除容器、停止 Webman，并清理安装锁、安装令牌和 `.env`。默认输出放在 `server/runtime/`（已被 git 忽略）；上面命令显式放到 `/tmp`。**不要在存有真实 `server/.env` 的开发 checkout 上直接跑**；脚本发现已有 `.env` 会拒绝执行，除非显式设置 `SAND_BENCH_ALLOW_STATE_RESET=1`。

可调环境变量：

| 变量 | 默认值 | 作用 |
| --- | --- | --- |
| `PG_VERSIONS` | `17` | 要跑的 PostgreSQL 版本列表 |
| `RUN_MYSQL` | `1` | 是否跑 MySQL 8.4 |
| `PG_IMAGE` | `mirror.gcr.io/library/postgres` | PostgreSQL 镜像前缀 |
| `MYSQL_IMAGE` | `mirror.gcr.io/library/mysql:8.4` | MySQL 镜像 |
| `SANDADMIN_WEB_WORKERS` | `2` | Webman web worker 数 |
| `CHAOS_INSTALL_CONCURRENCY` | `6` | 安装并发请求数 |
| `CHAOS_RELOAD_DURATION` | `5` | reload 持续压测秒数 |
| `CHAOS_RELOAD_CONCURRENCY` | `6` | reload 并发读 worker 数 |

每个压测目标输出 `result.json` 与 `report.md`；演练输出 `install-race.json`、`reload.json`、`reconnect.json` 与 `report.md`。

## 本次实测环境

- 时间：2026-12-21 08:29–08:31 UTC（压测）；08:17–08:39 UTC（演练）
- 云端容器：8 vCPU、32 GiB 内存、Linux 6.8.0-1060-aws
- PHP 8.4.29 NTS；Docker server 29.10.0
- Webman 监听 `127.0.0.1:8791`，2 个 web worker，loopback 直连，无反向代理
- 数据库均为临时 Docker 容器，跑完即删
- 压测时长：每场景 10 秒；读并发 12、写并发 6、登录并发 5

## 双库压测实测基线

### PostgreSQL 15

| 场景 | 请求数 | QPS | P50 ms | P95 ms | P99 ms | 错误率 |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| list_reads | 7323 | 728.79 | 15.761 | 22.098 | 28.029 | 0 |
| crud_roles | 4584 | 457.26 | 12.034 | 19.826 | 29.753 | 0 |
| login_token | 5809 | 580.54 | 7.507 | 12.266 | 19.830 | 0 |

### PostgreSQL 17

| 场景 | 请求数 | QPS | P50 ms | P95 ms | P99 ms | 错误率 |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| list_reads | 6837 | 680.57 | 15.563 | 27.090 | 61.559 | 0 |
| crud_roles | 3840 | 382.28 | 12.086 | 32.581 | 52.087 | 0 |
| login_token | 5872 | 586.02 | 7.553 | 12.013 | 18.225 | 0 |

### MySQL 8.4

| 场景 | 请求数 | QPS | P50 ms | P95 ms | P99 ms | 错误率 |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| list_reads | 4020 | 400.06 | 28.868 | 46.712 | 58.487 | 0 |
| crud_roles | 3696 | 368.20 | 14.157 | 33.374 | 47.204 | 0 |
| login_token | 6328 | 632.33 | 7.259 | 9.264 | 10.748 | 0 |

### 内存水位

| 数据库 | 压测前 RSS | 压测后 RSS | 前后增量 | 单 worker 最大增量 | 采样峰值 | 末 10 点增量 |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| PostgreSQL 15 | 88.24 MiB | 121.09 MiB | 32.84 MiB | 20.78 MiB | 245.02 MiB | 0 MiB |
| PostgreSQL 17 | 92.46 MiB | 121.19 MiB | 28.73 MiB | 16.98 MiB | 188.85 MiB | 0 MiB |
| MySQL 8.4 | 89.73 MiB | 118.04 MiB | 28.31 MiB | 16.73 MiB | 245.75 MiB | 0 MiB |

解读：三组都在登录/验证码首次触发时出现明显一次性 RSS 峰值，随后回落；末 10 个采样点增量为 0，短窗口内没有看到持续无界增长。峰值偏高说明验证码/GD 与首次懒加载路径值得继续做更长 soak 测试，不能把本结果当成“无内存泄漏”的最终证明。

### 编号策略证据

三库检查均通过：角色 ID 有界自增且唯一；登录验证码 ID 在登录消费前取证，形态为 64 位雪花值且唯一。示例最大值：

| 数据库 | 角色最大 ID | 验证码最大 ID | 会话表证据 |
| --- | ---: | ---: | --- |
| PostgreSQL 15 | 1 | 128413354392814080 | 6 行、6 个唯一 ID |
| PostgreSQL 17 | 1 | 128413530201260544 | 6 行、6 个唯一 ID |
| MySQL 8.4 | 1 | 128413763178070528 | 6 行、6 个唯一 ID |

## 稳定性演练实测

| 演练 | PostgreSQL 17 | MySQL 8.4 |
| --- | --- | --- |
| 首次安装并发抢锁 | PASS：1 成功、5 安全拦截、管理员 1 个、迁移账本 40 行 | PASS：1 成功、5 安全拦截、管理员 1 个、迁移账本 40 行 |
| 平滑 reload | **FAIL**：2739 次连续读中 2 次 `Empty reply from server`，错误率 0.073% | **FAIL**：1130 次连续读中 2 次 `Empty reply from server`，错误率 0.177% |
| 数据库断连重连 | PASS：切断 3 条连接后连续 3 次 `/auth/me` 均 200 | PASS：切断 3 条连接后连续 3 次 `/auth/me` 均 200 |

安装拦截响应会因时序不同表现为 `409 SETUP_IN_PROGRESS`、`403 SETUP_TOKEN_INVALID` 或 `503 DEPENDENCY_UNAVAILABLE`；三者都代表未进入安装写路径，数据库证据确认没有重复管理员或重复安装。

## 当前瓶颈：平滑 reload 不是真正的零中断

两库演练都稳定出现 2 个 `Empty reply from server`，对应 2 个 web worker 轮流 reload。已确认的事实：

- `reload -g` 命令本身退出码为 0，reload 后 `/health/ready` 为 200；
- 失败不是 SQL 错误，而是连接被服务端提前关闭，客户端没有收到 HTTP 响应；
- 错误发生在持续并发请求的 reload 窗口内。

推断（尚未在内核改动中验证）：当前 worker drain 以“是否已进入 middleware 请求计数”和连接空闲状态判断可否收尾；已经被 accept、但还没来得及进入 middleware 计数的连接，在 reload 瞬间可能被当成空闲连接关闭。 middleware 返回响应对象后也还没真正完成 socket 写入，计数已先下降。这个窗口会造成上述空响应。

本压测 PR 按任务边界不改 `server/` 内核代码；`scripts/bench/chaos-check.sh` 会继续把该场景判 FAIL，直到内核修复后真实达到零错误。

## 结果边界与后续建议

- 这是 loopback、小数据集、短时长基线，适合回归对比，不适合直接外推生产容量。
- 登录并发被安全限流约束：脚本保留真实限流，最多 5 路并发登录；令牌校验阶段才做高频读。
- 后续应增加 10 分钟以上 soak、独立审计日志列表契约接口、以及生产反向代理形态下的对照轮。
- 临时数据库容器、`.env`、安装锁和压测进程由脚本自动清理；输出目录需要按需在 `/tmp` 或 `server/runtime/` 删除。
