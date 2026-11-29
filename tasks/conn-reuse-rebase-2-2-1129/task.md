# conn-reuse-rebase-2-2-1129 把 #139 接到已含 #138 的当前主线（2-2 收口）

你本身就是执行这项任务的会话，不许再开下级会话。不使用 Cursor。模型必须是 swe-2-1-high。

这是计划内 2-2 的收口，不是另造的计划外新项。不要新开一张重复修复单，只更新现有 https://github.com/supdger/sandadmin/pull/139 。

技术总监 2026-11-29 13:22–13:24 PT 已独立验收：
- https://github.com/supdger/sandadmin/pull/138 已合入。合并提交 `1fde3aac9d2c3921516ba5c0a506e9ed9c0d7364`（13:22 PT）。未发布。
- https://github.com/supdger/sandadmin/pull/139 范围内验收通过，但现在不合。合入 #138 后该单已与新主线冲突（mergeable_state=dirty），冲突文件是 `server/config/database.php` 和 `server/src/Infra/Db/DbalConnection.php`。即便能自动合，也不能按现稿合入：进程连接仍写死 PostgreSQL 连接串和驱动，就绪检查的可写判断也只用了 PostgreSQL 的只读探测；原样合入后，MySQL 会被送到 PostgreSQL 驱动上。

请把 #139 变基到当前主线 `1fde3aac9d2c3921516ba5c0a506e9ed9c0d7364`，作为 2-2 的收口。合入仍由技术总监验收。不要自己合并或发布。

开工前再 fetch 一次。若主线已更新，必须以当时最新 main 为祖先，且必须包含 `1fde3aac9d2c3921516ba5c0a506e9ed9c0d7364`；不要只接到旧尖。CLEAN 不等于已接到新主线。

## 现有单

- URL：https://github.com/supdger/sandadmin/pull/139
- 分支：`fix/conn-reuse-ready-2-2-1129`
- 入队时 head：`2cce5c806b19053a8543aa708027014452f17213`
- 不要新开一张重复单。不要关闭这张单。不要合并。不要发布。

## 变基与改动要求

按技术总监本轮明确要求，把现有分支变基到指定主线（或以其为祖先的更新主线），不要只把 main 合进来却仍保留「写死 PostgreSQL 驱动」的现稿。

1. 接上 #138 的双库配置。
2. PostgreSQL 保持现有进程复用和断线懒重建。
3. MySQL 不得走 PostgreSQL 驱动。
4. MySQL 进程复用能一并补上最好；补不上就让 MySQL 先走 #138 已有的连接建立路径，但 `/health/ready` 必须有 MySQL 等价的可写检查，不能只用 PostgreSQL 的只读探测。
5. `/health/live` 必须继续不依赖数据库或 Redis，不要改成要连库。
6. 变基后在隔离 PostgreSQL 和隔离 MySQL 上都要跑相关测试。
7. 不要改持续集成的工作流文件。MySQL 持续集成档仍等本单变基并由技术总监合入后再加，不要在本项里加。
8. 不要改仓库设置，不要把任何新检查加成必过。
9. 不要做 Redis 限流真实集成，不要为限流表过期行另开清理任务，不要处理「连接默认校对规则 utf8mb4_unicode_ci 与建表脚本 utf8mb4_bin 不一致」这一遗留（总监已定先不占槽）。

推送：只更新现有分支 `fix/conn-reuse-ready-2-2-1129`。因本轮是按总监要求变基，如必须改写该分支历史，只对该分支使用 `git push --force-with-lease`；不要对 main 或任何其他分支强推，不要使用不带 lease 的 `--force`，不要 `--force-with-lease` 到错误的远程分支。不要 `reset --hard` 丢掉未提交的必要改动，不要 `--no-verify`，不要 `git add -A`。

若 fetch 后发现别人已经把第 139 号单接到含 `1fde3aa` 的主线，并且已满足本任务的双库要求，不要重复开单，把现有单 URL、state、分支、SHA 和验证结果写入 RESULT 后结束。

## 工作方式和验收

- 建议工作树：`~/agent-work/assistant/conn-reuse-rebase-2-2-1129/worktree`（本任务新建 clone，不要复用 `conn-reuse-ready-2-2-1129` 或其他作业目录的仓库，不要改其他作业的工作树）。
- 用现有隔离库，不要停、不要清、不要 drop/rebuild：
  - PostgreSQL：`127.0.0.1:25443`，库 `iso1129pg`
  - MySQL：`127.0.0.1:33306`，库 `iso1129mysql`
- 本项需要在两套隔离库上跑测试，因此只准读这两份本项需要的口令（`~/agent-work/isolated-testdb-1129/secrets/` 里对应文件）。chmod 600 的文件不要改。口令不要写进聊天、RESULT 可复制正文、修复单或仓库。不准把无关库的口令读进内存。
- 不要碰现有业务库和旧任务库。不要占用 5432、25540、25433、3306。不要动本机原有 MySQL 数据目录，不要动 `/usr/local/mysql`。
- 本机及隔离环境可能没有可用 Redis。就绪检查在未启用 Redis 时的行为要写清楚并测到；不要假装做过真实 Redis 集成。
- 合入前该单自己的快档必须过。不要把主线慢档或合入后主线检查写成全部绿。推送后保持 PR OPEN 未合并，交技术总监验收。不要自己合并或发布。

## 禁止

- 不要跑「恢复Claude编排.sh」。不用云端，不用 Cursor，不用 CloudAgent。
- 不要为填槽另造计划外任务。不要做下面仍冻结的项：要补字段或新表的两项（仍等编号表审批）、卡外部工作包的项、#121、#128 后续、#95/#96/#79、PHP 版本下限门禁、仓库设置授权。
- 不要按 2026-11-27 或其后的 Fable/Carbon 对照去改现在的 1.x 方案或代码。不要开总设计，不要开 Fable 或 Carbon，不要进收口技术稿目录改稿。
- 不要停、不要清两套隔离库。
- 不要打断其他正在跑的作业。不要手动拉起队列。

## 交付

RESULT.md 必须写在本任务目录（队列要回收），并写明：
- 实际使用的模型是否为 swe-2-1-high（子代理也必须是）
- 开工时和收口时核到的 origin/main 完整 SHA（必须包含 `1fde3aac9d2c3921516ba5c0a506e9ed9c0d7364`，或以其为祖先的更新主线；须确认 behind 为 0）
- 是否变基成功、冲突怎么解的、如何接上 #138 的双库配置
- PostgreSQL 进程复用和断线懒重建是否保持；MySQL 是否未走 PostgreSQL 驱动；MySQL 进程复用是一并补上了，还是先走 #138 已有连接建立路径
- `/health/ready` 的 MySQL 等价可写检查如何验证；`/health/live` 是否仍不连库
- 在隔离 PostgreSQL 和隔离 MySQL 上跑了哪些相关测试、退出码、通过/失败要点
- 该单完整 URL、state（须确认 OPEN 且未合并）、分支、完整 SHA、差异范围；是否改了工作流（必须否）
- 是否碰了现有业务库或旧任务库，是否停/清隔离库，是否合入或发布（必须都是否）
- Redis 未启用时就绪检查如何处理
- 任何卡点

通用禁止：不对 main 或其他无关分支强推；不 reset --hard 丢掉必要改动；不 --no-verify；不 git add -A；不用 --admin；不用云端；不用 Cursor；不用 CloudAgent；不用 Fable；不用 Fusion；不用 Opus；不用 Ultrafast；不开下级会话。不要把检查写成全部绿来换合入。

【本轮模型】
- model.txt 已指定 swe-2-1-high。子代理也必须用 swe-2-1-high。不要再用已下线的 swe-2 / swe-2-high / swe-2-flash-medium / swe-2.1-high。不要因为旧档不可用就停工。不要用 Fable、Fusion、Opus、Ultrafast。

全部做完后最后单独输出一行：
=== RUN COMPLETE ===
