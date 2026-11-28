【任务】实现插件官方公钥内嵌、kid 与离线吊销并开未合并单（hr1c-pubkey-kid-revoke-1128）

本轮模型只用 swe-2-1-high。不要用 Fable、Fusion、Opus、Ultrafast。不要再用已下线的 swe-2 / swe-2-high / swe-2-flash-medium / swe-2.1-high。不要开总设计，不要开 Fable 或 Carbon。不要另开下级会话。

一、背景与目标

12h-plugin-trust-root-1128 已结束，未合并改动单是 sandadmin #127（https://github.com/supdger/sandadmin/pull/127，开着、未合，分支 feat/plugin-trust-root-1128，head eab418359bbc5095713dfa899c5b2c18b961132d）。信任根文档已定稿，HR1-a / HR1-b 已做；HR1-c 明确未做，也没有冒充完成。12i-safefs-1128 也已结束，未合并单是 #128（https://github.com/supdger/sandadmin/pull/128，开着、未合，分支 feat/safefs-1128）。不要复用 11-19 旧工作树或把 12h / 12i 的中途稿当成已实现 HR1-c。

本任务只做 HR1-c 里这一截，按已定稿的 `server/docs/plugin-signing-keys.md` 实现，不要另起口径：
1. 官方验签公钥随内核发行版本内嵌分发；每把公钥带 `kid` 与指纹；公钥随内核制品一起受签名保护。
2. 签名侧车必须带 `kid`；验签按该 `kid` 选钥；未知 kid、无 kid、不在信任根或部署方白名单内，一律按验签失败处理。允许未吊销的多把受信公钥并存（轮换窗口）。
3. 离线吊销表随内核更新下发，按 `kid` 生效；验签时 kid 命中吊销表即拒绝。
4. 部署方自有签名公钥只能经 CLI 加入本地信任白名单；后台界面不提供新增、修改、删除入口；加入白名单必须记审计（操作人、时间、kid、公钥指纹）。

保持 Ed25519，先验签后解包，编译版禁止安装未签名包，环境变量不能放宽判定，`signature_verified` 不许写假值。本仓仍不得包含生产签名私钥或正式官方公钥，测试密钥不得充当正式信任根。

对 main 开未合并 PR。不要合并、不要发布、不要出生产包。不要把「第一批检查全部通过」写成已成立。不要问老板。

二、续做起点（必须从 #127 分支续做，不要从 main 重做信任根）

- 远端分支：`origin/feat/plugin-trust-root-1128`（#127，head 开工前再核一次，至少应包含 `eab418359bbc5095713dfa899c5b2c18b961132d`）
- 文档口径：该分支里的 `server/docs/plugin-signing-keys.md` 第 4.3 至 4.5 节，以及已标明「后续 HR1-c」的条目
- 证据：`~/agent-work/assistant/12h-plugin-trust-root-1128/RESULT.md` 与 `~/agent-work/assistant/q/results/12h-plugin-trust-root-1128/RESULT.md`

开工前先核对该 SHA 与文档。从该分支开本任务新分支（建议名 `feat/hr1c-pubkey-kid-revoke-1128`），在 #127 已有提交之上追加本范围实现，不要丢弃或重做 12h 已完成部分，也不要把 #127 原样再开一张单。工作区用本任务目录下的独立 worktree，不要改 12h、12i 或其他作业目录里的仓库。不要新 clone 一份从 main 重做。

推送前先查远端：若已有只做本范围（公钥内嵌 + kid + 离线吊销 + 部署方 CLI 白名单审计）且仍开放的未合并 PR，不要重复开单，把现有 PR 完整 URL、state、分支、SHA 与验证结果写进 RESULT 后结束。

三、明确不做

- 不要把 #125、#126、#128 合进本分支，也不要把它们的提交樱桃进来。#125 仍先不合。
- 「隔离目录先验后解」已由 #128 做了，本单不重做、不改 SafeFs、不把 #128 合进来。
- 「拒绝降级」「反向依赖缺失」本单不做，留给后续。
- 「真实安装闭环」要等建库，本单不做、不建库、不启本机隔离测试库、不跑 integration tests。
- 不要修慢档 PostgreSQL 测试，不要动 composer.lock，不要改前端。如果做到一半发现必须改 web，就停下写进 RESULT，前端部分另排，不要自行改 web。
- 不要往任何豁免、白名单或 baseline 里新增条目。（这里的白名单是依赖审计/检查豁免，不是插件验签的部署方信任白名单。）
- 不要借机大范围重构。
- 不要打断或改动仍在跑的 fe-i18next-audit-exception-1128，不要碰 `~/agent-work/assistant/fe-i18next-*/`、`12i-safefs-1128`、`12h-plugin-trust-root-1128` 的工作树。

四、验收（开单前必须本地做完，证据写入 RESULT）

至少覆盖：
- 内嵌官方测试钥可按 kid 验签通过；无 kid、未知 kid、不在信任根/白名单，一律失败。
- 吊销表命中该 kid 时，即使公钥仍内嵌也必须拒绝。
- 轮换窗口：两把未吊销受信公钥均可验签通过；吊销其中一把后，只有未吊销的仍可通过。
- 部署方公钥只能经 CLI 加白名单，并写出操作人、时间、kid、指纹的审计记录；未经此路径不得被当成受信。
- 编译版仍拒绝未签名包；`signature_verified` 不得出现假 true。
- 测试密钥不得被写成正式信任根，仓库不得混入生产私钥或正式官方公钥。

并跑通：unit、phpstan、`tools/pre-merge.sh --fast`、naming 检查。面向用户的文字一律走语言包，1.0 只出 zh-CN，不许写死中文字符串；错误信息也走语言包或错误码。

五、范围与交付

- 普通 push，不强推，不 --force，不 --force-with-lease，不 --no-verify，不 git add -A。
- 对 main 开未合并 PR（因从 #127 分支续做，本单会包含 #127 已有提交，这是预期；在 PR 说明里写清楚）。绝对不要合并、不要发布、不要 `gh pr merge`。本任务只开单不合。
- 开工时写明基线 SHA（#127 分支 head）与新分支名。

RESULT.md 必须写在 ~/agent-work/assistant/hr1c-pubkey-kid-revoke-1128/（队列要回收），并写明：
- PR 完整 URL 与 state（须确认 OPEN 且未合并）
- 分支名、提交完整 SHA、开工基线 SHA
- 实际使用的模型是否为 swe-2-1-high（子代理也必须是）
- 公钥内嵌、kid 选钥、离线吊销、部署方 CLI 白名单与审计分别做了什么；验证命令、退出码和关键输出
- 是否改了前端、是否动了 composer.lock、是否建库、是否把 #125/#126/#128 合进来、是否合并
- 任何卡点。若因必须改 web 而停下，写清已完成部分和未做部分

通用禁止：不建库、不启库，不往任何检查豁免、白名单或 baseline 里新增条目，不强推，不 reset --hard，不 --no-verify，不 git add -A，不用 --admin，不用云端，不用 Cursor，不用 CloudAgent，不用 Fable，不用 Fusion，不用 Opus，不用 Ultrafast，不开下级会话，不读秘密，本地服务只用 19100 到 19199 端口。不要按 2026-11-27 Fable/Carbon 对照去改现在的 1.x 方案或代码。不要开总设计、不要启隔离库。不要跑「恢复Claude编排.sh」。不要碰 `/Users/code/project/sandadmin`、`/Users/code/test/sandadmin`、`Devin中文.app`，不要干扰老板的应用窗口。不要打开 Devin.app 图形界面，不要跑 Contents/MacOS/Devin，不要 `devin desktop`。特别不要碰其他作业目录的工作树，不要占槽复验已有未合并 PR，不要重做已完成的 12h、12i、11b、11c、11d、12y 和 dep-upgrade。不要修慢档 PostgreSQL 测试。不要合并 #125、#126、#127 或 #128。

【本轮模型】
- model.txt 已指定 swe-2-1-high。子代理也必须用 swe-2-1-high。不要再用已下线的 swe-2 / swe-2-high / swe-2-flash-medium / swe-2.1-high。不要因为旧档不可用就停工。

全部做完后最后单独输出一行：
=== RUN COMPLETE ===
