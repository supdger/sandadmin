【任务】把 PostgreSQL 的数据库集成测试加进持续集成（hr3-db-2-1-1129）

本轮模型只用 swe-2-1-high。不要用 Fable、Fusion、Opus、Ultrafast。不要再用已下线的 swe-2 / swe-2-high / swe-2-flash-medium / swe-2.1-high。不要开总设计，不要开 Fable 或 Carbon。不要另开下级会话。

一、背景与目标

这是 10g 的 2-1。技术总监已裁定现在排进开发队列第二项：只先把 PostgreSQL 的数据库集成测试加进持续集成，稳定跑绿，但不要加成必过检查（加成必过仍等仓库设置授权）。

MySQL 那条腿等 mysql-dialect-1129 合入后再加，这次不要做。不要和第一项抢同一份工作流文件。第一项被明确禁止改持续集成的工作流文件，本项才改工作流，且只加 PostgreSQL 这一条腿。

当前主线在入队时的尖是 `c4533e700dab85270ee23dc36c2a50476b9f53c8`（已合入 #134、#135，未发布）。开工前再核一次 `origin/main`，以当时最新 main 为祖先检出独立工作树，不要接到旧尖。

建议工作树：`~/agent-work/assistant/hr3-db-2-1-1129/worktree`。不要复用其他作业目录的仓库，不要改其他作业的工作树。

二、范围（只做这些）

- 只把 PostgreSQL 的数据库集成测试加进持续集成，并确认能稳定跑绿。
- 不要把这些检查加成必过（仍等仓库设置授权）。
- 不要在本项加入 MySQL 持续集成。
- 修好后开未合并修复单，交给技术总监验收。不合、不发布。

三、硬约束（违反任一则停下写进 RESULT，不要自行放宽）

- 不要和 mysql-dialect-1129 抢同一份工作流文件；本项可以改持续集成工作流，但只加 PostgreSQL 数据库集成测试、且不加成为必过检查。
- 不要碰现有业务库和旧任务库。不要占用 5432、25540、25433、3306。不要动本机原有 MySQL 数据目录。不要停、不要清现有隔离库。
- 若要用库跑验证，只用现有隔离实例：PostgreSQL `127.0.0.1:25443` 库 `iso1129pg`（目录 `~/agent-work/isolated-testdb-1129/postgresql/`）。口令只从 `~/agent-work/isolated-testdb-1129/secrets/` 下已有的权限收紧文件读取，不要把口令写进 RESULT、任务文件、仓库或可复制正文。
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
