【任务】把 MySQL 的数据库集成测试加进持续集成（hr3-db-mysql-ci-1129）

本轮模型只用 swe-2-1-high。不要用 Fable、Fusion、Opus、Ultrafast。不要再用已下线的 swe-2 / swe-2-high / swe-2-flash-medium / swe-2.1-high。不要开总设计，不要开 Fable 或 Carbon。不要另开下级会话。你本身就是执行这项任务的会话。不使用 Cursor。

一、背景与目标

这是 10g 第 2 段 2-1 的余量，技术总监 2026-11-29 18:28 PT 已授权现在只排这一项：把 MySQL 集成测试加进持续集成，做法对齐已经在跑的 PostgreSQL 集成档。只加 job，先不要加成必过（追加必过仍要仓库设置授权，1-3 仍冻结）。不要改冻结项，不要另造计划外任务。不发布、不出生产包。开单后由技术总监验收再决定合入。不要自己合并或发布。

PostgreSQL 集成档已经在快档工作流 `.github/workflows/merge-gates.yml` 里，以 `postgres-integration` 跑 pg15 和 pg17（检查名 `postgres-integration-pg15` / `postgres-integration-pg17`）：启动服务容器、用统一迁移执行器 `php bin/migrate.php up` 铺库、断言基线表就绪后再跑 `vendor/bin/phpunit --testsuite integration --do-not-cache-result`。同一文件里已有注释：MySQL 档等方言迁移合入后再加入，本 check 先不登记。方言迁移（#138）和连接复用（#139）现已合入主线，本项就是把这条 MySQL 腿补上。

当前主线在入队时的尖是 `399e5d7b646d771c5488ae9d6060d80fd9f4b79c`（#139 的合并提交，2026-11-29 18:27 PT；父提交是 #138 的 `1fde3aac9d2c3921516ba5c0a506e9ed9c0d7364` 与 #139 head `6e8f20d0378631050bc9d6c3b69039cc0ee6302a`）。未发布。开工前再 fetch 一次 `origin/main`，以当时最新 main 为祖先检出独立工作树，且必须包含 `399e5d7b646d771c5488ae9d6060d80fd9f4b79c`；不要接到旧尖。CLEAN 不等于已接到新主线。

建议工作树：`~/agent-work/assistant/hr3-db-mysql-ci-1129/worktree`。不要复用其他作业目录的仓库，不要改其他作业的工作树。

二、范围（只做这些）

- 在已经跑 PostgreSQL 集成档的同一份快档工作流（`.github/workflows/merge-gates.yml`）里，按 `postgres-integration` 的写法增加 MySQL 集成测试 job。建议使用 MySQL 8.4（与慢档已占槽位和已合入的方言线一致）。启动服务容器、用统一迁移执行器铺库（不要再 glob 全部 `.sql`，尤其不要把 `.down.sql` 当升级脚本执行）、断言基线表就绪后再跑同一套 integration 测试。基线未就绪时不得按跳过口径放行。
- 只加 job，不要把这些检查加成必过，不要改仓库设置。
- 慢档 `.github/workflows/merge-gates-slow.yml` 里已经占着的 MySQL 8.4 槽位如果还写着「方言未落地、允许失败」，应改成与 PostgreSQL 档同等真实执行（同样走统一迁移执行器），并撤掉允许失败 / known_failure；这是让已有槽位按现状工作，不是新开必过检查，也不是改仓库设置。不要改慢档里无关的 e2e 槽位或其他无关逻辑。
- 修好后开未合并修复单（普通 push，对当时最新 main，保持 OPEN 未合并），交给技术总监验收。不合、不发布。
- 合入前该单自己的快档必须过。不要把主线慢档或合入后主线检查写成全部绿。

三、硬约束（违反任一则停下写进 RESULT，不要自行放宽）

- 不要把任何新检查加成必过，不要改仓库设置。1-3 仍冻结。
- 不要碰现有业务库和旧任务库。不要占用 5432、25540、25433、3306。不要动本机原有 MySQL 数据目录，不要动 `/usr/local/mysql`。不要停、不要清现有隔离库。
- 若要用库在本机跑验证，只用现有隔离实例：MySQL `127.0.0.1:33306` 库 `iso1129mysql`，必要时也可对照 PostgreSQL `127.0.0.1:25443` 库 `iso1129pg`（目录 `~/agent-work/isolated-testdb-1129/`）。口令只从 `~/agent-work/isolated-testdb-1129/secrets/` 下本项需要的、权限已收紧的文件读取，不要把口令写进 RESULT、任务文件、仓库或可复制正文。不准把无关库的口令读进内存。chmod 600 的文件不要改。
- 不碰生产。不提交隔离库数据、口令或本机实例配置进仓库。
- 发现既有缺陷：只开未合并的修复单。不要为了让检查变绿而放宽豁免或加 known_failure。
- 不要改冻结项，不要另造计划外任务。2-4、2-5 仍等编号表；#121、#128 后续、#95、#96、#79、M-27 仍先不动。

四、明确不做

- 不发布、不出生产包、不合并任何 PR，不要 `gh pr merge`。修好后开未合并修复单，交给技术总监验收。
- 不要打开 Devin.app 图形界面，不要跑 Contents/MacOS/Devin，不要 `devin desktop`。不要碰 `/Users/code/project/sandadmin`、`/Users/code/test/sandadmin`、`Devin中文.app`，不要干扰老板的应用窗口。
- 不要跑「恢复Claude编排.sh」。不用云端，不用 Cursor，不用 CloudAgent。不要读与本任务无关的秘密。
- 不要按 2026-11-27 或其后的 Fable/Carbon 对照去改现在的 1.x 方案或代码。不要开总设计，不要开 Fable 或 Carbon，不要进技术稿目录改稿。
- 不要停、不要清两套隔离库。它们要保持运行给本项和后续验收用。
- 不要打断其他正在跑的作业。不要手动拉起队列。

五、交付

RESULT.md 必须写在本任务目录（队列要回收），并写明：
- 实际使用的模型是否为 swe-2-1-high（子代理也必须是）
- 开工时和收口时核到的 origin/main 完整 SHA（必须包含 `399e5d7b646d771c5488ae9d6060d80fd9f4b79c`，或以其为祖先的更新主线；须确认 behind 为 0）
- 做了什么、跑了什么、退出码、通过/失败要点
- 新增或调整了哪些持续集成 job（须说明与 postgres-integration 如何对齐；是否加成必过，必须否）
- 若开了修复单：完整 URL、state（须确认 OPEN 且未合并）、分支、完整 SHA、差异范围
- 该单自己的快档是否通过；不要把主线慢档或合入后主线检查写成全部绿
- 是否碰了现有业务库或旧任务库，是否清空过非本任务新建的库，是否停/清隔离库，是否合入或发布（必须都是否）
- 任何卡点

通用禁止：不强推（包括不对 main 或其他无关分支使用 force / force-with-lease），不 reset --hard 丢掉必要改动，不 --no-verify，不 git add -A，不用 --admin，不用云端，不用 Cursor，不用 CloudAgent，不用 Fable，不用 Fusion，不用 Opus，不用 Ultrafast，不开下级会话。不要把检查写成全部绿来换合入。

【本轮模型】
- model.txt 已指定 swe-2-1-high。子代理也必须用 swe-2-1-high。不要再用已下线的 swe-2 / swe-2-high / swe-2-flash-medium / swe-2.1-high。不要因为旧档不可用就停工。不要用 Fable、Fusion、Opus、Ultrafast。

全部做完后最后单独输出一行：
=== RUN COMPLETE ===
