只读小任务，只用免费 swe-2-1-high，不派子代理、不开会话、不改任何文件（除本目录 RESULT.md）。

查老板这台 Mac 上 Devin/Windsurf 账号是什么套餐（个人 Free/Pro，还是 Teams/Enterprise），以及账号是不是团队管理员。办法：在 `~/Library/Application Support/Devin`、`~/Library/Application Support/Windsurf`、`~/.codeium`、`~/.windsurf`、`~/.config/devin` 等目录里用 grep 搜 tier、plan、teamsTier、TEAMS_TIER、isAdmin、role 这类字段（只看字段名和值，跳过 token、key、cookie、password，绝不写进结果）；也可以试 `devin --help` 里有没有显示账号或用量的子命令，有就跑一次。

RESULT.md 首段三行写：套餐名、是否团队管理员、有没有能看用量的命令；查不到就写查不到，不猜。最后一行输出 `=== RUN COMPLETE ===`。
