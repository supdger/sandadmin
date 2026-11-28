【任务】12y 按 11-19 定案同步仓内技能文档的双因素与 MySQL 口径，只开未合并 PR，不要合并、不要发布

本任务是 12y-sync-docs-2fa-mysql-1119 的重跑。上次因模型要 Pro 升级，连续失败，没有 RESULT，也没有分支、没有 PR。不要复用那次失败现场，不要按旧任务里的「审计后合并」执行。本轮模型只用 swe-2-1-high。不要用 Fable、Fusion、Opus、Ultrafast。不要再用已下线的 swe-2 / swe-2-high / swe-2-flash-medium / swe-2.1-high。

一、目标（只改这两处口径，开未合并 PR 即可，不必再问老板，也不要合并）

把仓库里技能文档的双因素和 MySQL 口径改成 11-19 定案。助理已改过总表，仓内技能文档仍要改。权威口径见本机 `~/agent-work/grokbot/交接-框架介绍与定案-1119.md`（队列任务目录里也有同名副本，以这句为准）：

3. MySQL 最低版本：8.4 LTS（MySQL 8.0 已于 2026-04 停止官方支持）。PostgreSQL 保持 15 以上。此条取代总表里“MySQL 8.0+”的旧口径。
4. 双因素范围：后台管理员账号必须开，用手机验证器（TOTP）加恢复码，不用短信；普通后台账号默认关，管理员可按角色强制开；改超管、改权限、卸载插件、全量导出等高危操作一律再验证（与 11-17 定稿的 R-1 一致）。

翻译成必须改到的表述：
- 后台管理员必须开 TOTP，并备好恢复码；普通用户（普通后台账号）默认关；高危操作再验证。管理员可按角色强制普通账号开。平台后台第二因子不用短信。
- 数据库口径改为 MySQL 8.4 LTS。不要改 PostgreSQL 15 以上的口径。

二、改哪些文件

从最新 main 开新分支（建议名 `docs/skill-totp-mysql-1128`），开工时写明基线 SHA。只改 `.agents/skills/` 下仍写着旧口径的技能文档，不要改业务代码，不要建库、不要启库，不要动 1.x 方案正文（顶层架构设计、鉴权稿、框架介绍等；除非技能文档本身就在那些文件里，且只改这两处口径）。

开工前先在 `.agents/skills/` 里检索旧口径并据此改，已知至少这些位置仍是旧写法，不要漏：
- `.agents/skills/sandadmin1x-backend/references/database.md`：仍写服务端数据库为 PostgreSQL 15+ 和 MySQL 8.0+，并写「下限仍是 8.0+」。
- `.agents/skills/sandadmin1x-backend/references/security-auth.md`：TOTP 双因素开关默认「关」，打开后才设全站或按角色强制绑定，未写明后台管理员必须开。
- `.agents/skills/sandadmin1x-frontend/references/permission-ui.md`：仍写「双因素后台开关默认关，开关打开后由管理员设全站要求绑定或按角色要求绑定」。
- `.agents/skills/COVERAGE.md`：冲突表仍把拍板处理 E-21（8.0+ 下限、8.4 只推荐）写成现行口径。
- 若 `.agents/skills/` 里还有其它技能文档仍写 MySQL 8.0+ 下限，或仍把平台双因素写成「全局默认关 / 短信作为后台第二因子」，一并按 11-19 改。不要借机改其它主题。

skill-sync 约束（必须遵守，否则门禁会红）：
- `tools/skill-sync.sh` 会把 `sandadmin1x-backend`、`sandadmin1x-frontend`、`sandadmin1x-plugin`、`sandadmin1x-ai-loop` 四个目录与本机上游 `~/.shared-skills/` 做逐文件 sha256 比对，不一致即失败。
- 若改了这四个目录里的文件，必须先改上游 `~/.shared-skills/` 对应文件，再让仓库副本与上游完全一致（可手工对齐，或在确认只涉及这两处口径后对这四个目录做同步），然后跑 `tools/skill-sync.sh`（不要加豁免、不要改同步脚本）。
- `COVERAGE.md`、`LEGACY-ABSORBED.md`、`sandadmin1x-design-standard/` 不在这四个比对目录里，只改仓内即可。
- 不要用 `--pull` 把无关的本地改动冲掉，也不要改业务代码。

三、检查与开 PR

- 推送前先查远端：若已有对应未合并 PR，并且已经按上述 11-19 口径改完，不要重复开单，把现有 PR 完整 URL、state、分支、SHA、改了哪些文档写进 RESULT 后结束。
- 只改上述口径，不改其它内容。跑 `tools/skill-sync.sh`、命名检查（涉及文档则 `naming_check.py notes`）、`tools/pre-merge.sh --fast`。普通 push，不强推，不 --force，不 --force-with-lease，不 --no-verify，不 git add -A。
- 对 main 开未合并 PR。绝对不要合并、不要发布、不要 `gh pr merge`。不要问老板。

四、RESULT 必须写明

- PR 完整 URL 与 state（须确认 OPEN 且未合并）
- 分支名、提交完整 SHA、开工基线 SHA
- 实际使用的模型是否为 `swe-2-1-high`（子代理也必须是）
- 改了哪些文档；是否只改了这两处口径
- skill-sync 是否通过；若改了四个同步目录，上游 `~/.shared-skills/` 是否已对齐
- 任何卡点

通用禁止：不建库、不启库，不往任何豁免、白名单或 baseline 里新增条目，不强推，不 reset --hard，不 --no-verify，不 git add -A，不用 --admin，不用云端，不用 Cursor，不用 CloudAgent，不用 Fable，不用 Fusion，不用 Opus，不用 Ultrafast，不开下级会话，不读秘密。不要按 2026-11-27 Fable/Carbon 对照去改现在的 1.x 方案或代码。不要开总设计、不要启隔离库。不要跑「恢复Claude编排.sh」。不要碰 `/Users/code/project/sandadmin`、`/Users/code/test/sandadmin`、`Devin中文.app`，不要干扰老板的应用窗口。不要打开 Devin.app 图形界面，不要跑 Contents/MacOS/Devin，不要 `devin desktop`。仓库工作区放在队列工作区或 `~/agent-work/` 下的独立工作树（例如本任务目录下新建 worktree），不要占用正在跑的 12c。特别不要碰 `~/agent-work/assistant/12c-sensitive-string-1128/` 及其 worktree，不要改它的分支，不要在该工作树里 push 或 commit。不要自行开 11d，不要占槽复验已有未合并 PR（#81、#113–#122、#95、#96 等）。

【本轮模型】
- model.txt 已指定 swe-2-1-high。子代理也必须用 swe-2-1-high。不要再用已下线的 swe-2 / swe-2-high / swe-2-flash-medium / swe-2.1-high。不要因为旧档不可用就停工。

任务目录是 ~/agent-work/assistant/12y-skill-docs-totp-mysql-1128/，RESULT.md 必须写在这里（队列要回收）。

全部做完后最后单独输出一行：
=== RUN COMPLETE ===
