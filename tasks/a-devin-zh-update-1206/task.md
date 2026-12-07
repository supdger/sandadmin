只用免费 swe-2-1-high，不派子代理、不开会话、不用任何收费模型。

老板 2026-12-06 原话：“/Users/supdger/Downloads/devin-zh这个中文包不适应更新后的版本了吗？没有中文选项了”。

背景：devin-zh 是助理 11-18/19 做的 Devin 桌面 app 中文包（第十三版）：复制一份独立的“Devin中文”app，在界面 JS 里按日语 chunk 的结构加一个只存本机的“简体中文”语言项，另有 repatch 脚本和 watcher 在官方更新后自动补回，匹配不到只打 WARN。

要做：
1. 读 /Users/supdger/Downloads/devin-zh 里的脚本、README 和日志（repatch/watcher 的输出），查清更新后中文项为什么消失：是更新覆盖了补丁、watcher 没触发，还是新版本的语言注册表或日语 chunk 结构变了导致匹配不到。写明当前 Devin.app 版本号和上次打补丁时的版本号。
2. 按新版本修好补丁，重新打到“Devin中文”上（不要改 /Applications/Devin.app 本身，队列在用它里面的 devin 命令）。语言列表里要重新出现“简体中文”，日语不动。
3. 改好的整包另存为本目录 devin-zh-v14.zip，脚本里加版本号检查：结构对不上时打清楚的提示，不静默失败。
4. 能截图就截一张语言设置里有“简体中文”的图放本目录。

RESULT.md 首段三四句大白话：原因、修好没有、老板要做什么（比如退出重开 Devin中文）。不写 token、密码。最后一行输出 `=== RUN COMPLETE ===`。
