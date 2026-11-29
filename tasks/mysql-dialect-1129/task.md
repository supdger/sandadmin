【任务】MySQL 方言迁移和验收（mysql-dialect-1129）

本轮模型只用 swe-2-1-high。不要用 Fable、Fusion、Opus、Ultrafast。不要再用已下线的 swe-2 / swe-2-high / swe-2-flash-medium / swe-2.1-high。不要开总设计，不要开 Fable 或 Carbon。不要另开下级会话。

一、背景与目标

这是落实已经定过的双库，不是新加范围。10g 里对应的 MySQL 工作原先卡在版本未定，现在版本已定为 8.4。技术总监已裁定现在就开，排进开发队列第一项。

隔离测试库验收已结束：PostgreSQL 既定迁移和账本、以及修复后的集成测试已真实跑通；MySQL 8.4 隔离库能连上，但迁移程序明确只支持 PostgreSQL，迁移一行没应用，0 个真实 MySQL 用例通过。两套库还不能算都跑通。本任务就是补上 MySQL 这一条腿。

当前主线在入队时的尖是 `c4533e700dab85270ee23dc36c2a50476b9f53c8`（已合入 #134、#135，未发布）。开工前再核一次 `origin/main`，以当时最新 main 为祖先检出独立工作树，不要接到旧尖。

建议工作树：`~/agent-work/assistant/mysql-dialect-1129/worktree`。不要复用其他作业目录的仓库，不要改其他作业的工作树。

二、范围（只做这些）

- 让迁移程序和惯用连接写法能用于 MySQL 8.4。
- 为已批准的 0001 到 0007 提供同等的 MySQL 8.4 脚本，不新建表、不改已批准表结构。
- 在现有隔离库 `iso1129mysql`（`127.0.0.1:33306`，实例目录 `~/agent-work/isolated-testdb-1129/mysql/`，一次性角色 `iso1129_mysql_rw`@`127.0.0.1`）上应用迁移。
- 把集成测试、插件装升卸和账本在 MySQL 上跑通。
- 集成测试里写死只认 PostgreSQL 的写法要改成两套库都能跑。
- 修好后开未合并修复单，交给技术总监验收。不合、不发布。

三、硬约束（违反任一则停下写进 RESULT，不要自行放宽）

- 使用现有隔离库，不要另建一套 MySQL 实例来代替它，也不要停、不要清。口令只从 `~/agent-work/isolated-testdb-1129/secrets/` 下已有的权限收紧文件读取，不要把口令写进 RESULT、START、任务文件、仓库或可复制正文。
- 不要改持续集成的工作流文件（那是下一项 hr3-db-2-1-1129 的事）。不要和该项抢同一份工作流文件。
- 不要碰现有业务库和旧任务库。不要占用 5432、25540、25433、3306。不要动本机原有 MySQL 数据目录（包括 `/usr/local/mysql`）。
- 不碰生产。不提交隔离库数据、口令或本机实例配置进仓库。
- 发现既有缺陷：只开未合并的修复单。不要为了让检查变绿而放宽豁免或加 known_failure。

四、明确不做（三项共同）

- 不发布、不出生产包、不合并任何 PR，不要 `gh pr merge`。修好后开未合并修复单（普通 push，对当时最新 main，保持 OPEN 未合并），交给技术总监验收。
- 不要打开 Devin.app 图形界面，不要跑 Contents/MacOS/Devin，不要 `devin desktop`。不要碰 `/Users/code/project/sandadmin`、`/Users/code/test/sandadmin`、`Devin中文.app`，不要干扰老板的应用窗口。
- 不要跑「恢复Claude编排.sh」。不用云端，不用 Cursor，不用 CloudAgent。不要读与本任务无关的秘密。
- 不要为填槽另造计划外任务。不要做下面仍冻结的项：连接复用和就绪检查（还要等 2-1）、要补字段或新表的两项（仍等编号表审批）、卡外部工作包的项、#121、#128 后续、#95/#96/#79、PHP 版本下限门禁、仓库设置授权。
- 不要按 2026-11-27 Fable/Carbon 对照去改现在的 1.x 方案或代码。不要开总设计，不要开 Fable 或 Carbon。
- 不要停、不要清两套隔离库（目录 `~/agent-work/isolated-testdb-1129/`；PostgreSQL `127.0.0.1:25443` 库 `iso1129pg`，MySQL `127.0.0.1:33306` 库 `iso1129mysql`）。它们要保持运行给本项和后续验收用。

五、交付

RESULT.md 必须写在本任务目录（队列要回收），并写明：
- 实际使用的模型是否为 swe-2-1-high（子代理也必须是）
- 开工时核到的 origin/main 完整 SHA（须以当时最新主线为祖先）
- 做了什么、跑了什么、退出码、通过/失败要点
- 若开了修复单：完整 URL、state（须确认 OPEN 且未合并）、分支、完整 SHA、差异范围
- 是否碰了现有业务库或旧任务库，是否清空过非本任务新建的库，是否合入或发布（必须都是否）
- 任何卡点

通用禁止：不强推，不 reset --hard，不 --no-verify，不 git add -A，不用 --admin，不用云端，不用 Cursor，不用 CloudAgent，不用 Fable，不用 Fusion，不用 Opus，不用 Ultrafast，不开下级会话。不要把检查写成全部绿来换合入。

【本轮模型】
- model.txt 已指定 swe-2-1-high。子代理也必须用 swe-2-1-high。不要再用已下线的 swe-2 / swe-2-high / swe-2-flash-medium / swe-2.1-high。不要因为旧档不可用就停工。不要用 Fable、Fusion、Opus、Ultrafast。

全部做完后最后单独输出一行：
=== RUN COMPLETE ===
