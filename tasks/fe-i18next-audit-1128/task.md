【任务】补前端 i18next 安全审计并开未合并 PR（fe-i18next-audit-1128）

本轮模型只用 swe-2-1-high。不要用 Fable、Fusion、Opus、Ultrafast。不要再用已下线的 swe-2 / swe-2-high / swe-2-flash-medium / swe-2.1-high。不要开总设计，不要开 Fable 或 Carbon。

一、背景与目标

后端两处锁定依赖升级已完成，未合并改动单是 sandadmin #125（https://github.com/supdger/sandadmin/pull/125，开着、未合），只改了 server/composer.lock；后端 composer audit --locked 已是 0 条。不要改、不要 rebase、不要把 #125 合进本分支。

第一批检查还不能算全部通过：dependency-audit 仍红，是因为 sandadmin-artd 的 `pnpm audit --prod`（GHSA-6jcc-5g8w-32mx / CVE-2026-63402，中危）。总监已核过：锁定的是 i18next@20.6.1，经 @wangeditor/editor@5.1.23 传入（@wangeditor/core 声明 ^20.4.0，编辑器 2022-11 后未再发版）。web/ 直接依赖已是 i18next 26.5.12（已高于补丁线），但锁定里仍嵌套一份 20.6.1，两边都要查、该修的一起修。官方补丁只发在 26.3.4+，没有 20.x 回移。

本任务只做这一件事：按下面「任务做法」处理这处前端审计问题，对 main 开未合并 PR。不要合并、不要发布、不要出生产包。不要把「第一批检查全部通过」写成已成立。

二、任务做法（按顺序，不要自行改做法）

1. 先确认有没有仍在维护、已改用 i18next >=26.3.4 的 wangeditor 版本；没有就不要为了过门禁去升不兼容的大版本。把查找证据写进 RESULT。

2. 优先：把官方 26.3.4 对 deepExtend 的那处修正（用 Object.prototype.hasOwnProperty.call 代替 in）回移植到锁定的 i18next@20.6.1（pnpm patchedDependencies 或等价最小补丁），sandadmin-artd 和 web 同一处理。然后跑 `pnpm audit --prod`。若审计仍按版本号报红，不要擅自加忽略/白名单，把证据写进报告并停下等总监定，不要自行改用其他做法去冲绿。

3. 禁止先用 overrides 把 wangeditor 的 i18next 强拉到 26.x。若第 2 步审计仍认版本号过不了，只把「强升 26.x 后编辑器相关测试/最小冒烟是否仍过」写进报告作为备选，先不要直接写进改动单。

4. 验证：两边都跑 `pnpm audit --prod`；跑既有前端测试（含 web vitest）。不要改业务功能，不要动 #125 的 composer.lock。涉及前端则跑必要的 `tools/pre-merge.sh --fast`（不要为了过门禁去改与本任务无关的失败项）。

关于快档两头不一致：这不是本槽主任务，也不是 #125 引入的回归。同 SHA 1d6d424b 的 pull_request 实例失败（https://github.com/supdger/sandadmin/actions/runs/46141427260），原因是 web/src/routes/guards.test.tsx「强制改密时跳到强制改密页」找不到文案「强制改密页」（535 过 / 1 失败）；同 SHA 的 push 实例是绿的（https://github.com/supdger/sandadmin/actions/runs/46141399171，536 过）。若补丁做完还有空，可以把这一条测稳，但不要扩大范围，不要为了合而忽略红灯。

三、范围（严格收口）

- 从最新 main 开新分支（建议名 `fix/fe-i18next-audit-1128`），开工时写明基线 SHA。当前 main 应已包含 #81 的合入提交 `f1e7c5c8`。不要把未合并的 #125 合进本分支。
- 推送前先查远端：若已有只修这处前端 i18next 审计的未合并 PR，不要重复开单，把现有 PR 完整 URL、state、分支、SHA、做法与 `pnpm audit --prod` 结果写进 RESULT 后结束。
- 不要借机大范围升级其他依赖，不要改业务功能，不要改后端 composer.lock，不要修慢档 PostgreSQL 测试。
- 不要往任何豁免、白名单或 baseline 里新增条目来让审计变绿。
- 普通 push，不强推，不 --force，不 --force-with-lease，不 --no-verify，不 git add -A。
- 对 main 开未合并 PR。绝对不要合并、不要发布、不要 `gh pr merge`。不要问老板。

四、RESULT 必须写明

- PR 完整 URL 与 state（须确认 OPEN 且未合并）；若按第 2 步要求停下未开单，写明原因和证据，不要假装已完成
- 分支名、提交完整 SHA、开工基线 SHA
- 实际使用的模型是否为 `swe-2-1-high`（子代理也必须是）
- 是否找到仍在维护、已改用 i18next >=26.3.4 的 wangeditor 版本，证据是什么
- 回移植补了什么、补丁落在哪、sandadmin-artd 与 web 是否同一处理
- 两边 `pnpm audit --prod` 的结果（若仍按版本号报红，逐条写出，不得擅自加忽略/白名单，不得假装全绿）
- 前端测试（含 web vitest）结果
- 是否改了业务功能、是否动了 composer.lock、是否建库、是否合并
- 若做了「强制改密页」测稳，写明做了什么；没做也写明
- 任何卡点，以及是否需要总监裁定

通用禁止：不建库、不启库，不往任何豁免、白名单或 baseline 里新增条目，不强推，不 reset --hard，不 --no-verify，不 git add -A，不用 --admin，不用云端，不用 Cursor，不用 CloudAgent，不用 Fable，不用 Fusion，不用 Opus，不用 Ultrafast，不开下级会话，不读秘密。不要按 2026-11-27 Fable/Carbon 对照去改现在的 1.x 方案或代码。不要开总设计、不要启隔离库。不要跑「恢复Claude编排.sh」。不要碰 `/Users/code/project/sandadmin`、`/Users/code/test/sandadmin`、`Devin中文.app`，不要干扰老板的应用窗口。不要打开 Devin.app 图形界面，不要跑 Contents/MacOS/Devin，不要 `devin desktop`。仓库工作区放在队列工作区或 `~/agent-work/` 下的独立工作树（例如本任务目录下新建 worktree），不要占用正在跑的 11b。特别不要碰 `~/agent-work/assistant/11b-threat-model-1128/` 及其 worktree，不要改它的分支，不要在该工作树里 push 或 commit。不要自行开 12h/12i，不要占槽复验已有未合并 PR（#113–#125、#95、#96 等），不要重做已完成的 11c（#122）、12y（#123）、11d（#124）和 dep-upgrade（#125）。不要修慢档 PostgreSQL 测试。不要合并 #125。

【本轮模型】
- model.txt 已指定 swe-2-1-high。子代理也必须用 swe-2-1-high。不要再用已下线的 swe-2 / swe-2-high / swe-2-flash-medium / swe-2.1-high。不要因为旧档不可用就停工。

任务目录是 ~/agent-work/assistant/fe-i18next-audit-1128/，RESULT.md 必须写在这里（队列要回收）。

全部做完后最后单独输出一行：
=== RUN COMPLETE ===
