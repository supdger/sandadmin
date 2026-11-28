【任务】修 DeptsPage.test.tsx 的 Semi Tooltip 偶发红，只开未合并 PR，不要合并、不要发布

背景：上次（12w-fix-deptspage-flaky-1119）因本地 Opus 报 Upgrade to Pro 失败，没有 RESULT。本次模型只用 swe-2-1-high，不用 Fable、不用 Fusion、不用 Opus。不要再按「审计后合并」执行；原要求里的合并步骤一律取消，只开 PR、不合。

一、修（从最新 main 开分支 fix/deptspage-tooltip-flaky，写基线 SHA）：
1. 这是前端任务：必须先用本机官方 Semi MCP（@douyinfe/semi-mcp，工具前缀 semi）查 Semi 2.104.0 Tooltip 的写法和异步显示机制，RESULT 列出每次 MCP 调用（工具名、查询）。没有 MCP 调用记录，验收会被打回。
2. 找到 web 下 DeptsPage.test.tsx 里 Tooltip 异步竞态的根因，修测试本身（正确等待或控制计时器等），不许加重试、不许 skip/跳过用例、不许放宽断言。
3. 连跑该测试至少 50 次全绿，再跑 pnpm 类型检查、lint、单测和 smoke，普通 push，开未合并 PR。绝对不要合并、不要发布、不要 gh pr merge。
二、自检：只改了测试、无重试和跳过、根因说明成立。RESULT 第一行写结论和当时 head。不必做合并审计。
通用禁止：不建库、不启库、不改 CI 和门禁脚本、不加豁免或白名单、不强推、不 reset --hard、不 --no-verify、不 git add -A、不用 --admin、不用云端、不用 Cursor、不开下级会话、不读秘密。不要按 11-27 对照去改现在的 1.x 方案或代码。不要开总设计。不要碰 /Users/code/project/sandadmin 和 /Users/code/test/sandadmin。仓库工作区放在 ~/agent-work/grokbot/12w-deptspage-tooltip-1128/ 下新目录。

任务目录是 ~/agent-work/assistant/12w-deptspage-tooltip-1128/，RESULT.md 必须写在这里（队列要回收）。

全部做完后最后单独输出一行：
=== RUN COMPLETE ===
