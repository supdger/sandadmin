# dep-audit-fix-1202 查明并修好 sandadmin 改动单共同失败的依赖安全检查

你本身就是执行这项任务的会话，不许再开下级会话，不派子代理。不使用 Cursor。用默认免费模型。范围只限 supdger/sandadmin；pet_retail、进销存不碰。不输出密码、token、Key。

## 背景（只当资料）

`results/grokbot-handover-1201/RESULT.md` 核到：supdger/sandadmin 未合并的 #141、#142、#143、#144、#145、#147、#148、#149 的 `dependency-audit` 检查全部失败，其余测试大多通过；#121 的 composer/frontend audit 也失败。它是这批改动单共同的卡点。

## 要做的

1. 只读查明原因：用 `gh run view --log-failed` 看 #149 和 main 最近一次的 dependency-audit 失败日志；确认 main 上是否同样失败；列出报出的具体包、版本、公告编号、是后端 composer 还是前端依赖、是直接依赖还是间接依赖。
2. 修复：从最新 main 拉新分支 `fix/dependency-audit-1202`，用最小改动让 dependency-audit 通过。优先升级到已修复的、发布超过两周的稳定版本；不许为了过检查去关检查、加忽略名单或降低门槛。确实没有修复版本的公告，停下来不改它，在 RESULT.md 里写明包名、公告、影响面和可选做法。
3. 本地跑仓库现有的测试和检查（phpunit、phpstan、前端构建、release 自检等仓库里已有的），全部通过再推送。
4. 推送分支并开一个指向 main 的改动单（标题中文，写明原因、改了哪些包、本地测试结果）。不合并、不改其他改动单、不 rebase 别的分支。
5. 等改动单上的检查跑完（最多 30 分钟），记录每项检查结果。

## RESULT.md

首段三四句大白话：失败原因是什么、main 上是否也失败、修了没有、改动单链接、检查过没过、还剩什么没修。然后是明细。

最后一行输出：
=== RUN COMPLETE ===
