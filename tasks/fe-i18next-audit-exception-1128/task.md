【任务】在已有编辑器补丁上加窄审计例外并开未合并单（fe-i18next-audit-exception-1128）

本轮模型只用 swe-2-1-high。不要用 Fable、Fusion、Opus、Ultrafast。不要再用已下线的 swe-2 / swe-2-high / swe-2-flash-medium / swe-2.1-high。不要开总设计，不要开 Fable 或 Carbon。不要另开下级会话。

一、背景与目标

上一槽 fe-i18next-embedded-1128 已官方结束。技术总监已核过 RESULT.md、VERIFICATION_REPORT.md，以及本地候选 398fe8f35ee21e3aa10e1f101788033b5a9285b4（10 个文件，工作树干净、未推送）：运行路径独立验收认定为通过；审计仍按版本号报红，是检查工具看不到补丁，不是还没修好。

总监决定：
1. 不是按「已知未修风险」接受，而是批准一条收得很窄的审计例外，只覆盖 GHSA-6jcc-5g8w-32mx（CVE-2026-63402）。
2. 不要把 398fe8f 原样推上去开单。

本任务只做这一件事：在现有本地候选上续做，加上面这条例外，让必过检查里 sandadmin-artd 的 `pnpm audit --prod` 在只忽略这一条后退出 0；本地证过后再开未合并改动单、不合。不要重派已结束的 fe-i18next-embedded-1128，也不要打断或改动仍在跑的 12i-safefs-1128。不要合并、不要发布、不要出生产包。不要把「第一批检查全部通过」写成已成立。不要把 #125 合进本分支，也不要把 #125 的锁定清单塞进这一单。

二、续做起点（必须用现有本地候选，不要从 main 重做补丁）

- 工作副本：`/Users/supdger/agent-work/assistant/fe-i18next-embedded-1128/repo`
- 分支：`fix/fe-i18next-embedded-1128`
- HEAD：`398fe8f35ee21e3aa10e1f101788033b5a9285b4`
- 父提交（续做起点）：`b1ff1d753f494f84f270bb536d898a9b27ba94f1`
- 基线：`f1e7c5c8bca4229e00e696d828ead2ab80d49520`
- 证据：同一作业目录下的 RESULT.md、VERIFICATION_REPORT.md、VERIFY_PROBE_RESULTS.txt

开工前先核对这些 SHA、工作树干净、补丁文件还在。建议从该提交再开本任务分支（例如 `fix/fe-i18next-audit-exception-1128`），在补丁之上追加例外，不要丢弃已有补丁，也不要把 398fe8f 单独推上去开单。不要新 clone 一份从 main 重做。不要改 12i 或其他作业目录里的仓库。

三、例外必须满足的条件（按顺序做，不得自行改口径）

1. 只覆盖 GHSA-6jcc-5g8w-32mx（CVE-2026-63402）。不得忽略 web 里既有的 dompurify 低危，不得借机放宽 composer 审计，不得整步跳过依赖审计。不要在这次把 web 端 `pnpm audit` 扩进必过检查。不要动 `composer.lock`，不改业务功能。

2. 例外本身必须写明原因：官方 26.3.4 对 deepExtend 的修正已打进运行路径内嵌副本，公开加语言资源接口（`@wangeditor/editor.i18nAddResources`）的独立探针已证明不再复现。

3. 例外本身必须写明重审条件：编辑器被替换，或补丁 / patch_hash 丢失时，这条必须撤掉。

4. 必过检查里要对齐的，是 sandadmin-artd 的 `pnpm audit --prod`：在只忽略上述这一条后必须退出 0。选用的办法必须是按通告号精确忽略；先在本地证明这一点。若所用办法会把其他通告一并盖住，立即停下写入 RESULT 上报，不要开单、不要推送。

5. 远端 dependency-audit 在 #125 合入前仍可能卡在 composer，这是预期。不要为此改 composer 审计步骤，不要把 #125 的锁定清单塞进这一单。

6. 本地证过后再推送本任务分支、开未合并改动单、不合。推送前先查远端：若已有只做这条例外的未合并单，不要重复开单，把现有单的完整 URL、state、分支、SHA 和本地验证结果写入 RESULT 后结束。

四、本地验证（开单前必须做完，证据写入 RESULT）

- 确认运行路径补丁与 patch_hash 仍在，不要回退补丁。
- sandadmin-artd：带上「只忽略这一条」后，`pnpm audit --prod` 退出 0；同时证明该办法不会盖住其他通告（例如去掉这一条忽略后仍会因本通告失败，或等价的单条忽略证明）。
- web：`pnpm audit --prod` 仍会按版本号报本通告，且既有 dompurify 低危必须仍在结果里（不要忽略它们）。web 审计这次不要扩进必过检查。
- 涉及前端则跑必要的既有前端测试和 `tools/pre-merge.sh --fast`。不要为了过门禁去改与本任务无关的失败项。

五、范围（严格收口）

- 不要改业务功能，不要动 composer.lock，不要修慢档 PostgreSQL 测试，不要启本机隔离测试库。
- 不要重派 fe-i18next-embedded-1128，不要打断 12i-safefs-1128。
- 不要把 #125 合进本分支或把 #125 锁定清单塞进这一单。#125 仍先不合。
- 不要把「第一批检查全部通过」写成已成立。

六、交付

RESULT.md 写清：基线与续做 SHA、例外写在何处、原因和重审条件是否已写进例外本身、artd `pnpm audit --prod` 退出码、如何证明只忽略了这一条、web 审计仍含 dompurify 低危的证据、未合并改动单的完整 URL（若因办法会盖住其他通告而停下，则写明原因且不要开单）、以及未合入、未把第一批检查写成全部通过。

最后一行输出：
=== RUN COMPLETE ===
