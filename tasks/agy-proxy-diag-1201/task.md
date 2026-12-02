# agy-proxy-diag-1201 只读诊断：后台任务调 Antigravity 命令行为什么被地区限制

你本身就是执行这项任务的会话，不许再开下级会话，不派任何子代理。不使用 Cursor。只用默认免费模型，不用 Claude。这是一项十五分钟以内的只读诊断，不照任何全局规则去读别的规范或做别的事。

## 背景

2026-12-01 上午，助理的队列任务（由 launchd com.assistant.queue 拉起）在这台 Mac 上用 `~/.local/bin/agy` 调 Neon，接口返回 `FAILED_PRECONDITION (code 400): User location is not supported for the API use`，token 为 0。同一天 18:23–18:35，技术总监在这台 Mac 的 `~/agent-work/grokbot/goal-pilot-neon-audit-1201/` 用 `gemini-4-neon-medium` 跑通了。老板想知道差在哪，她打算在代理规则里加条目。

## 约束

- 全程只读。只允许在本任务工作目录写 RESULT.md。不改任何配置文件、代理规则、launchd 配置、shell 配置，不改 `~/.config/`、`~/.codex/`、`~/.claude/`、Antigravity 配置。不碰任何仓库，不提交 git。
- 绝不输出密码、token、Key、订阅链接、代理账号、节点服务器地址。代理相关只写：变量名、是否设置、协议和本机端口（如 `http://127.0.0.1:7890` 可以写；带用户名密码或指向外部服务器的值只写“已设置，值已隐去”）。
- 允许且只允许调用 `agy` 最多 2 次，每次都是一句话的最小请求（例如让它回答“ok”），用 `gemini-4-neon-low`，`--print-timeout` 设 60 秒以内。不许反复重试。
- 需要人工点击、密码、sudo 的一律跳过并写明。

## 要查的事

1. 本会话（由后台队列拉起）的进程环境里，下列变量各自是否设置：`HTTP_PROXY`、`HTTPS_PROXY`、`ALL_PROXY`、`NO_PROXY` 及其小写形式。按上面的隐去规则写。
2. 用户登录 shell 的配置（`~/.zshrc`、`~/.zprofile`、`~/.zshenv`、`~/.bash_profile` 中存在的）里有没有设置这些代理变量：只写文件名、变量名、是否本机端口。
3. 系统层代理状态：`scutil --proxy` 的输出（隐去规则同上）。有没有 TUN 或增强模式类的虚拟网卡在用（`ifconfig` 里 utun 接口和默认路由 `netstat -rn -f inet | head -20`），只写结论，不贴节点信息。
4. `~/Library/LaunchAgents/com.assistant.queue.plist` 里有没有 EnvironmentVariables，里面有没有代理变量（只写变量名和是否本机端口）。
5. `agy` 实际请求的域名：从 `agy --help`、它的日志或配置目录里能读到的接口域名（只读，找不到就写“没找到”，并写查过哪些位置）。不要抓包，不要装工具。
6. 第 1 次调用：在当前环境原样调一次 agy 最小请求，记录成功还是失败、错误原文、token 数。
7. 仅当第 1 次失败、且第 2 或第 3 步找到了本机代理端口时，做第 2 次调用：只在这一条命令前临时加 `HTTPS_PROXY`/`HTTP_PROXY`/`ALL_PROXY` 指向该本机端口（不写入任何文件），记录成功还是失败。
8. `~/agent-work/grokbot/goal-pilot-neon-audit-1201/` 里如果有记录调用方式或环境的文件（如日志、脚本），只读看它当时是怎么调的、带没带代理变量，写结论。

## RESULT.md

第一段两三句大白话结论：后台任务调 Neon 失败是不是因为没走代理；要让它通，需要在代理规则里加哪些域名，或者需要给后台任务补哪个环境变量（只给建议，不执行）。之后按 1 到 8 分节写事实。

最后一行输出：
=== RUN COMPLETE ===
